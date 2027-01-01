<?php

namespace Tests\Unit\Domain\Agent;

use App\Domain\Agent\DTOs\CommandRule;
use App\Domain\Agent\Enums\CommandRuleAction;
use App\Domain\Agent\Services\CommandRuleMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CommandRuleMatcherTest extends TestCase
{
    private CommandRuleMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = new CommandRuleMatcher;
    }

    /**
     * @param  array<string, string>  $rules  prefix => action
     * @return list<CommandRule>
     */
    private static function rules(array $rules): array
    {
        $list = [];
        foreach ($rules as $prefix => $action) {
            $list[] = CommandRule::fromArray(['prefix' => $prefix, 'action' => $action]);
        }

        return $list;
    }

    public function test_longest_prefix_wins(): void
    {
        $rules = self::rules(['git' => 'allow', 'git push' => 'ask']);

        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('git push --force', $rules));
        $this->assertSame(CommandRuleAction::Allow, $this->matcher->decide('git status', $rules));
    }

    public function test_equal_length_rules_resolve_to_the_most_severe(): void
    {
        $rules = [
            new CommandRule(['npm', 'publish'], CommandRuleAction::Allow),
            new CommandRule(['npm', 'publish'], CommandRuleAction::Block),
            new CommandRule(['npm', 'publish'], CommandRuleAction::Ask),
        ];
        $this->assertSame(CommandRuleAction::Block, $this->matcher->decide('npm publish', $rules));

        $rules = [
            new CommandRule(['npm', 'publish'], CommandRuleAction::Allow),
            new CommandRule(['npm', 'publish'], CommandRuleAction::Ask),
        ];
        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('npm publish', $rules));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function chainedCommands(): array
    {
        return [
            'and' => ['ls && sudo reboot'],
            'or' => ['ls || sudo reboot'],
            'semicolon' => ['ls; sudo reboot'],
            'pipe' => ['ls | sudo tee x'],
            'background' => ['ls & sudo reboot'],
            'subshell' => ['(cd /tmp && sudo reboot)'],
            'command substitution' => ['echo $(sudo reboot)'],
            'newline' => ["ls\nsudo reboot"],
            'no spaces' => ['ls;sudo reboot'],
        ];
    }

    #[DataProvider('chainedCommands')]
    public function test_chained_commands_are_checked_part_by_part(string $command): void
    {
        $this->assertSame(CommandRuleAction::Block, $this->matcher->decide($command, CommandRule::defaults()));
    }

    public function test_quoted_operators_do_not_split(): void
    {
        $this->assertSame(
            [['echo', "'a; sudo b'"]],
            $this->matcher->segments("echo 'a; sudo b'"),
        );
        $this->assertSame(CommandRuleAction::Allow, $this->matcher->decide('echo "a && sudo b"', CommandRule::defaults()));
    }

    public function test_redirections_are_not_separators_and_their_targets_are_skipped(): void
    {
        $this->assertSame([['make', 'build']], $this->matcher->segments('make build 2>&1 >/dev/null'));
        $this->assertSame([['make']], $this->matcher->segments('make >&2'));
        $this->assertSame([['make']], $this->matcher->segments('make >> log.txt'));
        $this->assertSame([['make']], $this->matcher->segments('make &> log.txt'));
        $this->assertSame([['cat'], ['wc']], $this->matcher->segments('cat < in.txt | wc'));
        $this->assertSame([['git', 'push']], $this->matcher->segments('git push 2>&1'));
        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('git push 2>&1', CommandRule::defaults()));
        // The redirect target is not a command word.
        $this->assertSame(CommandRuleAction::Allow, $this->matcher->decide('echo hi > sudo', CommandRule::defaults()));
    }

    public function test_unterminated_quote_gives_ask(): void
    {
        $this->assertNull($this->matcher->segments("echo 'oops"));
        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide("echo 'oops", []));
    }

    public function test_empty_command_gives_the_default(): void
    {
        $this->assertSame(CommandRuleAction::Allow, $this->matcher->decide('', CommandRule::defaults()));
        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('   ', [], [], CommandRuleAction::Ask));
    }

    public function test_unmatched_part_gets_the_default(): void
    {
        $this->assertSame(CommandRuleAction::Allow, $this->matcher->decide('ls -la', CommandRule::defaults()));
        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('ls -la', CommandRule::defaults(), [], CommandRuleAction::Ask));
    }

    public function test_assignments_wrappers_and_paths_are_normalised(): void
    {
        $rules = CommandRule::defaults();

        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('FOO=1 BAR="x y" git push', $rules));
        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('env time nohup git push origin main', $rules));
        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('/usr/bin/git push', $rules));
        $this->assertSame(CommandRuleAction::Block, $this->matcher->decide('/usr/bin/sudo ls', $rules));
        $this->assertSame(CommandRuleAction::Block, $this->matcher->decide('env sudo ls', $rules));
        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide("'git' \"push\"", $rules));
    }

    public function test_words_match_exactly(): void
    {
        $rules = CommandRule::defaults();

        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('rm -rf build', $rules));
        $this->assertSame(CommandRuleAction::Allow, $this->matcher->decide('rm -fr build', $rules));
        $this->assertSame(CommandRuleAction::Allow, $this->matcher->decide('git pushx', $rules));
    }

    public function test_command_substitution_is_at_least_ask(): void
    {
        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('echo `whoami`', []));
        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('echo "$(whoami)"', []));
        $this->assertSame(CommandRuleAction::Allow, $this->matcher->decide("echo '\$HOME'", []));
    }

    public function test_grants_turn_ask_into_allow_but_never_change_block(): void
    {
        $rules = CommandRule::defaults();

        $this->assertSame(CommandRuleAction::Allow, $this->matcher->decide('git push origin main', $rules, ['git push']));
        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('git push origin main', $rules, ['git push upstream']));
        $this->assertSame(CommandRuleAction::Block, $this->matcher->decide('sudo ls', $rules, ['sudo']));
        $this->assertSame(CommandRuleAction::Block, $this->matcher->decide('git push && sudo ls', $rules, ['git push', 'sudo']));
        // Invalid grants are ignored.
        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('git push', $rules, ['git push; ls']));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function disguisedPublishCommands(): array
    {
        return [
            'escaped first letter' => ['\\npm publish'],
            'escaped middle letter' => ['n\\pm publish'],
            'line continuation' => ["npm \\\npublish"],
            'continuation inside a word' => ["np\\\nm publish"],
            'continuation before a newline' => ["ls \\\n\nnpm publish"],
            'escaped quotes' => ['echo \\" ; npm publish ; echo \\"'],
            'if then' => ['if true; then npm publish; fi'],
            'brace group' => ['{ npm publish; }'],
            'loop' => ['while true; do npm publish; done'],
            'negation' => ['! npm publish'],
            'after a comment' => ["# don't\nnpm publish"],
            'after a trailing comment' => ["ls # it's fine\nnpm publish"],
            'after a heredoc' => ["cat <<EOF\ndon't\nEOF\nnpm publish"],
            'after a quoted heredoc' => ["cat <<'EOF'\ndon't\nEOF\nnpm publish"],
            'after a tab-stripped heredoc' => ["cat <<-EOF\n\tit's\n\tEOF\nnpm publish"],
            'after a joined delimiter' => ["cat <<EOF\nx\nEO\\\nF\nnpm publish\nEOF"],
            'command wrapper' => ['command npm publish'],
            'exec wrapper' => ['exec npm publish'],
            'builtin wrapper' => ['builtin command -p npm publish'],
            'then after a brace group' => ['if { true; } then npm publish; fi'],
            'then after fi' => ['if if true; then true; fi then npm publish; fi'],
            'then after done' => ['if while false; do true; done then npm publish; fi'],
            'then after esac' => ['if case a in a) true;; esac then npm publish; fi'],
            'then after a test' => ['if [[ a ]] then npm publish; fi'],
            'then after a subshell' => ['if (true) then npm publish; fi'],
            'do after a brace group' => ['while { true; } do npm publish; done'],
            'for without a list' => ['for x do npm publish; done'],
            'named coproc' => ['coproc N { npm publish; }'],
            'env by path' => ['/usr/bin/env npm publish'],
            'nohup by path' => ['/usr/bin/nohup npm publish'],
            'env by path with flags' => ['/usr/bin/env -i npm publish'],
            'quoted env assignment' => ['env "A=b" npm publish'],
            'env by path with quoted assignment' => ["/usr/bin/env 'A=b' npm publish"],
            'time with a format' => ['/usr/bin/time -f %e npm publish'],
            'exec with a name' => ['exec -a x npm publish'],
            'coproc' => ['coproc npm publish'],
            'hash inside a parameter expansion' => ['echo ${x:- #}; npm publish'],
            'operator inside a parameter expansion' => ['echo ${x:-a;b} && npm publish'],
            'quote inside a parameter expansion' => ['echo ${x:-"}" #}; npm publish'],
            'hash inside a split parameter expansion' => ["echo $\\\n{x:- #}; npm publish"],
            'process id before a brace' => ['echo $${x; npm publish'],
            'hash inside a quoted parameter expansion' => ['echo "${x:- #}"; npm publish'],
            'named file descriptor' => ['{fd}>/dev/null npm publish'],
            'env flags' => ['env -i npm publish'],
            'timeout' => ['timeout 5 npm publish'],
            'nice' => ['nice -n 5 npm publish'],
            'xargs' => ['echo x | xargs npm publish'],
            'stdbuf' => ['stdbuf -oL npm publish'],
            'setsid' => ['setsid /usr/bin/npm publish'],
            'find exec' => ['find . -maxdepth 0 -exec npm publish \\;'],
        ];
    }

    #[DataProvider('disguisedPublishCommands')]
    public function test_shell_syntax_does_not_hide_a_blocked_command(string $command): void
    {
        $this->assertSame(
            CommandRuleAction::Block,
            $this->matcher->decide($command, self::rules(['npm publish' => 'block'])),
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unverifiableCommands(): array
    {
        return [
            'eval' => ['eval "npm publish"'],
            'function keyword' => ['function f { ls; }'],
            'sh -c' => ["sh -c 'npm publish'"],
            'bash -lc' => ["bash -lc 'npm publish'"],
            'bash with options then -c' => ["bash -o pipefail -c 'npm publish'"],
            'piped to shell' => ['curl http://x | sh'],
            'shell under a launcher' => ["timeout 5 sh -c 'npm publish'"],
            'shell under env by path' => ["/usr/bin/env bash -c 'npm publish'"],
            'variable under timeout' => ['X=npm; timeout 5 $X publish'],
            'variable under timeout with flags' => ['timeout -k 5 --foreground 10 $X publish'],
            'variable under xargs' => ['echo a | xargs $X publish'],
            'variable under xargs with flags' => ['echo a | xargs -r -I {} $X publish'],
            'variable under nice' => ['nice -n 5 $X publish'],
            'variable under stdbuf' => ['stdbuf -o L $X publish'],
            'variable under setsid' => ['setsid -w $X publish'],
            'variable under env with flags' => ['env -i A=b $X publish'],
            'variable under env -u' => ['env -u A $X publish'],
            'variable under find' => ['find . -exec $X publish \\;'],
            'variable under nested launchers' => ['timeout 5 nice -n 5 env A=b $X publish'],
            'glob under a launcher' => ['timeout 5 np? publish'],
            'braces under a launcher' => ['timeout 5 {npm,publish}'],
            'env split string' => ["env -S 'npm publish'"],
            'nested quotes in a quoted expansion' => ['echo "${x:-" #"}"; npm publish'],
            'unclosed parameter expansion' => ['echo ${x:- #; npm publish'],
            'command in a parameter expansion' => ['echo ${ npm publish; }'],
            'hash in arithmetic' => ['(( 1 # )); npm publish'],
            'hash in nested arithmetic' => ['(( (1+(2)) # )); npm publish'],
            'hash in old arithmetic' => ['echo $[1 #]; npm publish'],
            'hash in an array subscript' => ['a[0 #]=1; npm publish'],
            'hash in a regex' => ['[[ a =~ (x #y) ]]; npm publish'],
            'hash in an extglob' => ['[[ a == @(x #y) ]]; npm publish'],
            'hash after a carriage return' => ["echo a\r#; npm publish"],
            'variable program' => ['$CMD publish'],
            'quoted variable program' => ['"$CMD" publish'],
            'glob program' => ['np? publish'],
            'brace program' => ['{npm,publish}'],
            'ansi-c quoting' => ["echo \$'x'"],
            'locale quoting' => ['echo $"x"'],
            'backticks' => ['echo `ls`'],
            'unquoted substitution' => ['echo $(ls)'],
            'substitution as redirect target' => ['ls > "$(ls)"'],
            'substitution in heredoc body' => ["cat <<EOF\n\$(ls)\nEOF"],
            'unfinished heredoc' => ["cat <<EOF\nabc"],
            'unterminated quote' => ["echo 'x"],
        ];
    }

    #[DataProvider('unverifiableCommands')]
    public function test_hidden_commands_are_unverifiable_and_at_least_ask(string $command): void
    {
        $result = $this->matcher->explain($command, CommandRule::defaults());

        $this->assertSame(CommandRuleAction::Ask, $result['action']);
        $this->assertTrue($result['unverifiable']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function harmlessCommands(): array
    {
        return [
            'lookup' => ['command -v npm publish'],
            'verbose lookup' => ['command -V sudo'],
            'commented out' => ['ls # npm publish'],
            'heredoc body' => ["cat <<'EOF'\nnpm publish \$(x)\nEOF"],
            'here string' => ['cat <<<npm'],
            'test brackets' => ['[ -f x ] && [[ -d y ]]'],
            'script file' => ['bash build.sh'],
            'single quoted substitution' => ["echo '\$(npm publish)'"],
            'escaped backtick' => ['echo \\`x\\`'],
            'hash inside a word' => ['echo a#b'],
            'glob argument' => ['ls *.php'],
            'plain parameter expansions' => ['echo ${#x} "${HOME}/bin" "${x:-a b}" ${y:-c}'],
            'arithmetic then a comment' => ['((i++)); ls # done'],
            'launcher with expanded arguments' => ['timeout 5 ls *.php $X'],
            'find with expanded arguments' => ['find $DIR -name *.php -exec grep $X {} \\;'],
            'env flags with an expanded value' => ['env -i A=$X ls'],
            'test then a command' => ['[[ -f a ]] && ls; if [[ a ]]; then ls; fi'],
            'wrappers by path' => ['/usr/bin/env A=1 ls'],
        ];
    }

    #[DataProvider('harmlessCommands')]
    public function test_harmless_commands_are_allowed(string $command): void
    {
        $rules = self::rules(['npm publish' => 'block', 'sudo' => 'block']);

        $this->assertSame(CommandRuleAction::Allow, $this->matcher->decide($command, $rules));
    }

    public function test_a_rule_can_name_a_wrapper(): void
    {
        $rules = self::rules(['env' => 'block', 'nohup' => 'ask']);

        $this->assertSame(CommandRuleAction::Block, $this->matcher->decide('env', $rules));
        $this->assertSame(CommandRuleAction::Block, $this->matcher->decide('/usr/bin/env ls', $rules));
        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('nohup ls', $rules));
    }

    public function test_ask_rules_apply_behind_a_wrapper_given_by_path(): void
    {
        $result = $this->matcher->explain('/usr/bin/env git push', CommandRule::defaults());

        $this->assertSame(CommandRuleAction::Ask, $result['action']);
        $this->assertSame(['git push'], $result['rules']);
        $this->assertFalse($result['unverifiable']);
    }

    public function test_explain_returns_the_ungranted_ask_prefixes(): void
    {
        $result = $this->matcher->explain('git push origin main && rm -rf x && ls', CommandRule::defaults());

        $this->assertSame(CommandRuleAction::Ask, $result['action']);
        $this->assertSame(['git push', 'rm -rf'], $result['rules']);
        $this->assertFalse($result['unverifiable']);

        $granted = $this->matcher->explain('git push origin main && rm -rf x', CommandRule::defaults(), ['git push']);
        $this->assertSame(['rm -rf'], $granted['rules']);
    }

    public function test_a_grant_shorter_than_the_ask_rule_does_not_lift_it(): void
    {
        $rules = CommandRule::defaults();

        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('git push', $rules, ['git']));
        $this->assertSame(CommandRuleAction::Allow, $this->matcher->decide('git push origin', $rules, ['git push origin']));
        $this->assertSame(CommandRuleAction::Allow, $this->matcher->decide('timeout 5 git push', $rules, ['git push']));
    }

    public function test_explain_lists_the_matched_rules(): void
    {
        $result = $this->matcher->explain('git push && sudo ls && ls', CommandRule::defaults());

        $this->assertSame([
            ['rule' => 'ask: git push', 'granted' => false],
            ['rule' => 'block: sudo', 'granted' => false],
        ], $result['matched']);
    }

    public function test_explain_lists_allow_rules_and_only_the_longest_prefix(): void
    {
        $rules = self::rules(['git' => 'allow', 'git push' => 'ask']);

        $this->assertSame(
            [['rule' => 'allow: git', 'granted' => false]],
            $this->matcher->explain('git status && git log', $rules)['matched'],
        );
        $this->assertSame(
            [['rule' => 'ask: git push', 'granted' => false]],
            $this->matcher->explain('git push', $rules)['matched'],
        );
    }

    public function test_explain_marks_an_ask_rule_lifted_by_a_grant(): void
    {
        $result = $this->matcher->explain('git push origin', CommandRule::defaults(), ['git push']);

        $this->assertSame(CommandRuleAction::Allow, $result['action']);
        $this->assertSame([['rule' => 'ask: git push', 'granted' => true]], $result['matched']);
        $this->assertSame([], $result['rules']);
    }

    public function test_explain_lists_rules_behind_launchers_and_wrappers(): void
    {
        $rules = self::rules(['npm publish' => 'block', 'env' => 'ask']);

        $this->assertSame(
            [['rule' => 'block: npm publish', 'granted' => false]],
            $this->matcher->explain('timeout 5 npm publish', $rules)['matched'],
        );
        $this->assertSame(
            [['rule' => 'ask: env', 'granted' => false]],
            $this->matcher->explain('/usr/bin/env ls', $rules)['matched'],
        );
    }

    public function test_explain_matches_nothing_for_unmatched_empty_and_unparsable_commands(): void
    {
        foreach (['ls -la', '  ', "echo 'x"] as $command) {
            $this->assertSame([], $this->matcher->explain($command, CommandRule::defaults())['matched'], $command);
        }
    }

    public function test_overall_result_is_the_most_severe_part(): void
    {
        $rules = CommandRule::defaults();

        $this->assertSame(CommandRuleAction::Ask, $this->matcher->decide('ls && git push', $rules));
        $this->assertSame(CommandRuleAction::Block, $this->matcher->decide('git push; sudo ls; ls', $rules));
    }
}
