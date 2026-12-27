<?php

namespace App\Domain\Agent\Services;

use App\Domain\Agent\DTOs\CommandRule;
use App\Domain\Agent\Enums\CommandRuleAction;
use App\Infrastructure\AI\Gateways\LocalAgentOutputParser;
use InvalidArgumentException;

/**
 * Decides Allow/Ask/Block for a shell command against per-agent CommandRules.
 * A chained command (;, &&, ||, |, &, ( ), newline) is checked one part at a
 * time; per part the longest matching word prefix wins (ties: most severe);
 * the whole command gets the most severe part's result. A command whose text
 * hides what it runs (substitution, eval, sh -c, ...) is "unverifiable" and
 * gets at least Ask. It reads command text only and is not a sandbox. Pure: no
 * database or container use (the Claude Code hook script loads it without
 * Laravel).
 */
final class CommandRuleMatcher
{
    /** Shell keywords dropped before matching, when unquoted. */
    private const KEYWORDS = ['then', 'do', 'else', 'elif', 'if', 'while', 'until', '!', '{'];

    /** Wrappers dropped before matching (sudo is kept so it can be ruled on). */
    private const WRAPPERS = ['env', 'time', 'nohup', 'command', 'exec', 'builtin'];

    /** Programs that run a command given in their arguments. */
    private const LAUNCHERS = ['timeout', 'nice', 'xargs', 'stdbuf', 'setsid', 'find'];

    private const SHELLS = ['sh', 'bash', 'dash', 'zsh'];

    /** A launcher with more words than this is not checked word by word. */
    private const MAX_LAUNCHER_WORDS = 200;

    /**
     * Splits a command into its parts, each a list of raw (still quoted)
     * words. Redirections and their targets, comments and heredoc bodies are
     * left out. Returns null when the command cannot be parsed.
     *
     * @return list<list<string>>|null
     */
    public function segments(string $command): ?array
    {
        return $this->scan($command)['parts'] ?? null;
    }

    /**
     * @param  list<CommandRule>  $rules
     * @param  list<string>  $grants  word prefixes that turn a rule's Ask into Allow
     */
    public function decide(
        string $command,
        array $rules,
        array $grants = [],
        CommandRuleAction $default = CommandRuleAction::Allow,
    ): CommandRuleAction {
        return $this->explain($command, $rules, $grants, $default)['action'];
    }

    /**
     * Like decide(), with the prefixes of the Ask rules that matched and no
     * grant lifted, and whether part of the command could not be checked.
     *
     * @param  list<CommandRule>  $rules
     * @param  list<string>  $grants
     * @return array{action: CommandRuleAction, rules: list<string>, unverifiable: bool}
     */
    public function explain(
        string $command,
        array $rules,
        array $grants = [],
        CommandRuleAction $default = CommandRuleAction::Allow,
    ): array {
        if (trim($command) === '') {
            return ['action' => $default, 'rules' => [], 'unverifiable' => false];
        }

        $scan = $this->scan($command);
        if ($scan === null) {
            return ['action' => CommandRuleAction::Ask, 'rules' => [], 'unverifiable' => true];
        }

        $grantWords = [];
        foreach ($grants as $grant) {
            try {
                $grantWords[] = CommandRule::words($grant);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        $result = $scan['parts'] === [] ? $default : CommandRuleAction::Allow;
        $asked = [];
        $unverifiable = $scan['hidden'];

        foreach ($scan['parts'] as $rawWords) {
            $part = $this->normalise($rawWords);
            $unverifiable = $unverifiable
                || ($part['program'] !== null && self::expands($part['program']))
                || self::isOpaque($part['words']);

            $checks = [$this->evaluate($part['words'], $rules, $grantWords, $default)];

            if ($part['launchFrom'] !== null) {
                if (count($rawWords) > self::MAX_LAUNCHER_WORDS) {
                    $unverifiable = true;
                } else {
                    for ($i = $part['launchFrom']; $i < count($rawWords); $i++) {
                        $words = $this->normalise(array_slice($rawWords, $i))['words'];
                        $unverifiable = $unverifiable || self::isOpaque($words);
                        $check = $this->evaluate($words, $rules, $grantWords, $default);
                        // Only a matching rule counts: an argument is not a command.
                        if ($check['matched']) {
                            $checks[] = $check;
                        }
                    }
                }
            }

            foreach ($checks as $check) {
                $result = $result->atLeast($check['action']);
                if ($check['ask'] !== null) {
                    $asked[] = $check['ask'];
                }
            }
        }

        if ($unverifiable) {
            $result = $result->atLeast(CommandRuleAction::Ask);
        }

        return ['action' => $result, 'rules' => array_values(array_unique($asked)), 'unverifiable' => $unverifiable];
    }

    /**
     * @return array{parts: list<list<string>>, hidden: bool}|null
     */
    private function scan(string $command): ?array
    {
        $parts = [];
        $current = [];
        $heredocs = [];
        $hidden = false;
        $arithmetic = false;
        $pos = 0;
        $len = strlen($command);

        while (true) {
            while ($pos < $len) {
                if (substr($command, $pos, 2) === "\\\n") {
                    $pos += 2;

                    continue;
                }
                if (! ctype_space($command[$pos])) {
                    break;
                }
                if ($command[$pos++] === "\n") {
                    self::endPart($parts, $current);
                    if (! self::skipHeredocs($command, $pos, $heredocs, $hidden)) {
                        return null;
                    }
                }
            }
            if ($pos >= $len) {
                break;
            }

            if ($command[$pos] === '#') {
                $end = strpos($command, "\n", $pos);
                $pos = $end === false ? $len : $end;

                continue;
            }

            $word = LocalAgentOutputParser::nextShellWord($command, $pos, $len);
            if ($word === null) {
                return null;
            }
            [$raw] = $word;

            if ($raw !== '') {
                // A file descriptor number glued to a redirection (2>&1, 1>file).
                if ($pos < $len && ($command[$pos] === '<' || $command[$pos] === '>') && ctype_digit($raw)) {
                    continue;
                }
                $current[] = $raw;
                $hidden = $hidden || self::substitutes($raw, ($command[$pos] ?? '') === '(');

                continue;
            }

            if ($pos >= $len) {
                break;
            }
            $c = $command[$pos];
            $isRedirect = $c === '<' || $c === '>'
                || ($c === '&' && $pos + 1 < $len && $command[$pos + 1] === '>');

            if (! $isRedirect) {
                // ; && || | & ( ) end the current part.
                if (substr($command, $pos, 2) === '((') {
                    $arithmetic = true;
                } elseif (substr($command, $pos, 2) === '))') {
                    $arithmetic = false;
                }
                $pos++;
                self::endPart($parts, $current);

                continue;
            }

            // Redirection: consume the operator (<, >, >>, <<, &>, >&, >|, <>)
            // and skip its target word.
            if ($c === '&') {
                $pos++;
            }
            $operator = '';
            while ($pos < $len && ($command[$pos] === '<' || $command[$pos] === '>')) {
                $operator .= $command[$pos++];
            }
            $isHeredoc = $operator === '<<';
            // (( a << b )) is a shift, not a heredoc: do not guess.
            if ($isHeredoc && $arithmetic) {
                return null;
            }
            $stripTabs = $isHeredoc && ($command[$pos] ?? '') === '-';
            if ($stripTabs || ($pos < $len && ($command[$pos] === '&' || $command[$pos] === '|'))) {
                $pos++;
            }
            while ($pos < $len && $command[$pos] !== "\n" && ctype_space($command[$pos])) {
                $pos++;
            }
            $target = ['', ''];
            if ($pos < $len && $command[$pos] !== "\n") {
                $target = LocalAgentOutputParser::nextShellWord($command, $pos, $len);
                if ($target === null) {
                    return null;
                }
                $hidden = $hidden || self::substitutes($target[0], ($command[$pos] ?? '') === '(');
            }
            if ($isHeredoc) {
                if ($target[0] === '') {
                    return null;
                }
                $heredocs[] = ['delimiter' => $target[1], 'stripTabs' => $stripTabs, 'quoted' => $target[0] !== $target[1]];
            }
        }
        self::endPart($parts, $current);

        // A heredoc whose body never started is unfinished.
        return $heredocs === [] ? ['parts' => $parts, 'hidden' => $hidden] : null;
    }

    /**
     * Moves $pos past the bodies of the pending heredocs. False when one has
     * no closing delimiter. A substitution in the body of an unquoted
     * delimiter runs, so it sets $hidden.
     *
     * @param  list<array{delimiter: string, stripTabs: bool, quoted: bool}>  $heredocs
     */
    private static function skipHeredocs(string $command, int &$pos, array &$heredocs, bool &$hidden): bool
    {
        $len = strlen($command);
        $readLine = function () use ($command, &$pos, $len): string {
            $end = strpos($command, "\n", $pos);
            $line = substr($command, $pos, ($end === false ? $len : $end) - $pos);
            $pos = $end === false ? $len : $end + 1;

            return $line;
        };

        foreach ($heredocs as $heredoc) {
            while (true) {
                if ($pos >= $len) {
                    return false;
                }
                $line = $readLine();
                // The shell joins continued lines before it looks for the delimiter.
                while (! $heredoc['quoted'] && $pos < $len && (strlen($line) - strlen(rtrim($line, '\\'))) % 2 === 1) {
                    $line = substr($line, 0, -1).$readLine();
                }
                if (($heredoc['stripTabs'] ? ltrim($line, "\t") : $line) === $heredoc['delimiter']) {
                    break;
                }
                if (! $heredoc['quoted'] && (str_contains($line, '`') || str_contains($line, '$('))) {
                    $hidden = true;
                }
            }
        }
        $heredocs = [];

        return true;
    }

    /**
     * Whether a raw word holds a command substitution or $'...' / $"..."
     * quoting outside single quotes.
     */
    private static function substitutes(string $raw, bool $followedByParen): bool
    {
        $quote = null;
        for ($i = 0, $len = strlen($raw); $i < $len; $i++) {
            $c = $raw[$i];
            if ($quote === "'") {
                $quote = $c === "'" ? null : $quote;
            } elseif ($c === '\\') {
                $i++;
            } elseif ($c === '`') {
                return true;
            } elseif ($c === '$') {
                $next = $raw[$i + 1] ?? ($followedByParen ? '(' : '');
                if ($next === '(' || ($quote === null && ($next === "'" || $next === '"'))) {
                    return true;
                }
            } elseif ($c === '"') {
                $quote = $quote === null ? '"' : null;
            } elseif ($c === "'" && $quote === null) {
                $quote = "'";
            }
        }

        return false;
    }

    /**
     * Whether the shell would rewrite a raw program word: a variable, a glob
     * or a brace expansion.
     */
    private static function expands(string $raw): bool
    {
        $quote = null;
        $unquoted = '';
        for ($i = 0, $len = strlen($raw); $i < $len; $i++) {
            $c = $raw[$i];
            if ($quote === "'") {
                $quote = $c === "'" ? null : $quote;
            } elseif ($c === '\\') {
                $i++;
            } elseif ($c === '$') {
                return true;
            } elseif ($c === '"') {
                $quote = $quote === null ? '"' : null;
            } elseif ($quote === null) {
                if ($c === "'") {
                    $quote = "'";
                } else {
                    $unquoted .= $c;
                }
            }
        }

        return preg_match('/[*?]|\[.*\]|\{.*(,|\.\.).*\}/', $unquoted) === 1
            // "[" and "[[" are the test commands, not globs.
            && ! in_array($unquoted, ['[', '[['], true);
    }

    /**
     * Whether a command runs text the matcher cannot read.
     *
     * @param  list<string>  $words
     */
    private static function isOpaque(array $words): bool
    {
        $program = $words[0] ?? '';
        if ($program === 'eval' || $program === 'function') {
            return true;
        }
        if (! in_array($program, self::SHELLS, true)) {
            return false;
        }

        for ($i = 1; $i < count($words); $i++) {
            $word = $words[$i];
            if ($word === '--') {
                return ! isset($words[$i + 1]);
            }
            if (! str_starts_with($word, '-') && ! str_starts_with($word, '+')) {
                return false; // a script file
            }
            if (preg_match('/^[-+][A-Za-z]*[cs]/', $word) === 1) {
                return true;
            }
            if (in_array($word, ['--rcfile', '--init-file'], true) || preg_match('/^[-+][A-Za-z]*[oO]$/', $word) === 1) {
                $i++;
            }
        }

        return true;
    }

    /**
     * @param  list<list<string>>  $parts
     * @param  list<string>  $current
     */
    private static function endPart(array &$parts, array &$current): void
    {
        if ($current !== []) {
            $parts[] = $current;
        }
        $current = [];
    }

    /**
     * @param  list<string>  $words
     * @param  list<CommandRule>  $rules
     * @param  list<list<string>>  $grantWords
     * @return array{action: CommandRuleAction, ask: string|null, matched: bool}
     */
    private function evaluate(array $words, array $rules, array $grantWords, CommandRuleAction $default): array
    {
        $decision = $default;
        $best = [];
        foreach ($rules as $rule) {
            if (! self::isPrefix($rule->words, $words)) {
                continue;
            }
            if (count($rule->words) > count($best)) {
                $best = $rule->words;
                $decision = $rule->action;
            } elseif (count($rule->words) === count($best)) {
                $decision = $decision->atLeast($rule->action);
            }
        }

        if ($decision === CommandRuleAction::Ask) {
            foreach ($grantWords as $grant) {
                // A grant narrower than the rule is required: "git" does not lift "git push".
                if (count($grant) >= count($best) && self::isPrefix($grant, $words)) {
                    $decision = CommandRuleAction::Allow;
                    break;
                }
            }
        }

        return [
            'action' => $decision,
            'ask' => $decision === CommandRuleAction::Ask && $best !== []
                ? (new CommandRule($best, CommandRuleAction::Ask))->prefix()
                : null,
            'matched' => $best !== [],
        ];
    }

    /**
     * Unquoted words with leading keywords, NAME=value assignments and
     * wrappers dropped and the program reduced to its basename. `program` is
     * the raw program word; `launchFrom` is the index of the first raw word
     * that a launcher may run as a command.
     *
     * @param  list<string>  $rawWords
     * @return array{words: list<string>, program: string|null, launchFrom: int|null}
     */
    private function normalise(array $rawWords): array
    {
        $texts = array_map(static function (string $raw): string {
            $pos = 0;

            return LocalAgentOutputParser::nextShellWord($raw, $pos, strlen($raw))[1] ?? $raw;
        }, $rawWords);

        $words = [];
        $program = null;
        $launchFrom = null;
        $wrapper = null;

        for ($i = 0; $i < count($rawWords); $i++) {
            $raw = $rawWords[$i];
            $text = $texts[$i];

            if ($program !== null) {
                $words[] = $text;

                continue;
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\[[^\]]*\])?\+?=/', $raw) === 1
                || in_array($raw, self::KEYWORDS, true)) {
                continue;
            }
            if ($wrapper !== null && str_starts_with($text, '-')) {
                if ($wrapper === 'env') {
                    $launchFrom ??= $i;
                } elseif ($wrapper === 'exec' && str_ends_with($text, 'a')) {
                    $i++;
                }

                continue;
            }
            if (in_array($text, self::WRAPPERS, true) && ! ($text === 'command' && self::isLookup($texts, $i))) {
                $wrapper = $text;

                continue;
            }

            $program = $raw;
            $slash = strrpos($text, '/');
            if ($slash !== false && $slash < strlen($text) - 1) {
                $text = substr($text, $slash + 1);
            }
            $words[] = $text;
            if (in_array($text, self::LAUNCHERS, true)) {
                $launchFrom ??= $i + 1;
            }
        }

        return ['words' => $words, 'program' => $program, 'launchFrom' => $launchFrom];
    }

    /**
     * Whether the `command` at $at only looks a program up (-v or -V).
     *
     * @param  array<int, string>  $texts
     */
    private static function isLookup(array $texts, int $at): bool
    {
        for ($i = $at + 1; isset($texts[$i]) && str_starts_with($texts[$i], '-'); $i++) {
            if (preg_match('/^-[A-Za-z]*[vV]/', $texts[$i]) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $prefix
     * @param  list<string>  $words
     */
    private static function isPrefix(array $prefix, array $words): bool
    {
        if ($prefix === [] || count($prefix) > count($words)) {
            return false;
        }

        return array_slice($words, 0, count($prefix)) === $prefix;
    }
}
