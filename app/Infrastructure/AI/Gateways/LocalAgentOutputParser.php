<?php

namespace App\Infrastructure\AI\Gateways;

use App\Infrastructure\AI\DTOs\AiUsageDTO;

final class LocalAgentOutputParser
{
    /**
     * Parse output from the local agent CLI.
     *
     * @return array{content: string, structured: array|null}
     */
    public static function parseOutput(string $agentKey, string $rawOutput): array
    {
        $rawOutput = trim($rawOutput);

        if (empty($rawOutput)) {
            return ['content' => '', 'structured' => null];
        }

        // Try JSON parse first (single JSON object)
        $json = json_decode($rawOutput, true);

        if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
            return self::extractFromJson($agentKey, $json);
        }

        // JSONL: parse all lines and extract content from the event stream.
        // Supports both Codex (`exec --json`) and Claude Code (`--output-format stream-json`).
        $lines = explode("\n", $rawOutput);
        $agentMessages = [];
        $allEvents = [];
        $usageEvent = null;
        $resultEvent = null;

        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line)) {
                continue;
            }

            $decoded = json_decode($line, true);
            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                continue;
            }

            $allEvents[] = $decoded;
            $eventType = $decoded['type'] ?? '';

            // Codex: collect agent_message text from item.completed events
            if ($eventType === 'item.completed'
                && ($decoded['item']['type'] ?? '') === 'agent_message'
                && isset($decoded['item']['text'])) {
                $agentMessages[] = $decoded['item']['text'];
            }

            // Claude Code stream-json: extract text from assistant messages
            if ($eventType === 'assistant' && isset($decoded['message']['content'])) {
                foreach ($decoded['message']['content'] as $block) {
                    if (($block['type'] ?? '') === 'text' && ! empty($block['text'])) {
                        $agentMessages[] = $block['text'];
                    }
                }
            }

            // Claude Code stream-json: result event with final content
            if ($eventType === 'result' && isset($decoded['result'])) {
                $resultEvent = $decoded;
            }

            // Codex: capture usage from turn.completed
            if ($eventType === 'turn.completed') {
                $usageEvent = $decoded;
            }
        }

        // If we found a result event (Claude Code stream-json), prefer it
        if ($resultEvent) {
            $resultContent = is_string($resultEvent['result'])
                ? $resultEvent['result']
                : json_encode($resultEvent['result']);

            return [
                'content' => $resultContent,
                'structured' => $resultEvent,
            ];
        }

        // If we found agent messages in the event stream, use them
        if (! empty($agentMessages)) {
            $content = implode("\n\n", $agentMessages);

            return [
                'content' => $content,
                'structured' => [
                    'type' => 'result',
                    'result' => $content,
                    'usage' => $usageEvent['usage'] ?? null,
                ],
            ];
        }

        // Fallback: use the last valid JSON event (for Claude Code or other formats)
        $lastEvent = end($allEvents) ?: null;

        if ($lastEvent) {
            return self::extractFromJson($agentKey, $lastEvent);
        }

        // Raw text fallback
        return ['content' => $rawOutput, 'structured' => null];
    }

    /**
     * Detect a Claude Code result that reports an error: the last `result`
     * event has is_error true or an error_* subtype. A reached usage limit is
     * flagged as rate limited (a rejected rate_limit_event, or the result text
     * says the limit was reached), with the reset epoch when it is known.
     * A result saying "There's an issue with the selected model" (straight or
     * curly apostrophe; only the stable part of the text is matched) is
     * flagged as model_unavailable, unless it is rate limited.
     * Returns null when there is no result event or the result succeeded.
     *
     * @return array{subtype: string, message: string, rate_limited: bool, resets_at: ?int, rate_limit_type: ?string, model_unavailable: bool}|null
     */
    public static function detectError(string $rawOutput): ?array
    {
        $rawOutput = trim($rawOutput);
        if ($rawOutput === '') {
            return null;
        }

        $json = json_decode($rawOutput, true);
        $events = is_array($json) ? [$json] : [];

        if ($events === []) {
            foreach (explode("\n", $rawOutput) as $line) {
                $decoded = json_decode(trim($line), true);
                if (is_array($decoded)) {
                    $events[] = $decoded;
                }
            }
        }

        $result = null;
        $rateLimitEvent = null;
        foreach ($events as $event) {
            $type = $event['type'] ?? null;
            if ($type === 'result') {
                $result = $event;
            } elseif ($type === 'rate_limit_event') {
                $rateLimitEvent = $event;
            }
        }

        if ($result === null) {
            return null;
        }

        $subtype = is_string($result['subtype'] ?? null) ? $result['subtype'] : '';
        if (($result['is_error'] ?? null) !== true && ! str_starts_with($subtype, 'error')) {
            return null;
        }

        $text = is_string($result['result'] ?? null) ? $result['result'] : '';
        $info = is_array($rateLimitEvent['rate_limit_info'] ?? null) ? $rateLimitEvent['rate_limit_info'] : [];

        $rateLimited = ($info['status'] ?? null) === 'rejected'
            || preg_match('/usage limit reached|hit your limit/i', $text) === 1;

        $resetsAt = null;
        $limitType = null;
        if ($rateLimited) {
            if (is_int($info['resetsAt'] ?? null)) {
                $resetsAt = $info['resetsAt'];
            } elseif (preg_match('/\|(\d{10})\b/', $text, $m) === 1) {
                $resetsAt = (int) $m[1];
            }
            $limitType = is_string($info['rateLimitType'] ?? null) ? $info['rateLimitType'] : null;
        }

        $modelUnavailable = ! $rateLimited
            && preg_match('/issue with the selected model/i', $text) === 1;

        return [
            'subtype' => $subtype !== '' ? $subtype : 'error',
            'message' => $text !== '' ? $text : ($subtype !== '' ? $subtype : 'error'),
            'rate_limited' => $rateLimited,
            'resets_at' => $resetsAt,
            'rate_limit_type' => $limitType,
            'model_unavailable' => $modelUnavailable,
        ];
    }

    /**
     * The last Claude Code rate_limit_event per limit window (rateLimitType,
     * e.g. five_hour or seven_day), in the order the windows first appear.
     * status falls back to 'unknown'; resets_at and utilization are null
     * when missing or not numeric.
     *
     * @return list<array{rate_limit_type: string, status: string, resets_at: ?int, utilization: ?float}>
     */
    public static function rateLimitInfo(string $rawOutput): array
    {
        $rawOutput = trim($rawOutput);
        if ($rawOutput === '') {
            return [];
        }

        $json = json_decode($rawOutput, true);
        $events = is_array($json) ? [$json] : [];

        if ($events === []) {
            foreach (explode("\n", $rawOutput) as $line) {
                $decoded = json_decode(trim($line), true);
                if (is_array($decoded)) {
                    $events[] = $decoded;
                }
            }
        }

        $windows = [];
        foreach ($events as $event) {
            if (($event['type'] ?? null) !== 'rate_limit_event' || ! is_array($event['rate_limit_info'] ?? null)) {
                continue;
            }

            $info = $event['rate_limit_info'];
            $type = $info['rateLimitType'] ?? null;
            if (! is_string($type) || $type === '') {
                continue;
            }

            $utilization = $info['utilization'] ?? null;

            $windows[$type] = [
                'rate_limit_type' => $type,
                'status' => is_string($info['status'] ?? null) ? $info['status'] : 'unknown',
                'resets_at' => is_int($info['resetsAt'] ?? null) ? $info['resetsAt'] : null,
                'utilization' => is_int($utilization) || is_float($utilization) ? (float) $utilization : null,
            ];
        }

        return array_values($windows);
    }

    /**
     * The Claude Code session id from a parsed result (the JSON result object
     * or the stream-json result event), or null when it is missing or does not
     * look like a session id.
     *
     * @param  array<mixed>|null  $structured
     */
    public static function sessionId(?array $structured): ?string
    {
        $sessionId = $structured['session_id'] ?? null;

        if (! is_string($sessionId) || $sessionId === '' || strlen($sessionId) > 100) {
            return null;
        }

        return preg_match('/^[A-Za-z0-9._-]+$/', $sessionId) === 1 ? $sessionId : null;
    }

    public const MAX_PERMISSION_DENIALS = 20;

    /**
     * The tool calls Claude Code denied in dontAsk mode, read from
     * `permission_denials` of a parsed result (the JSON result object or the
     * stream-json result event). Entries without a string tool_name are
     * skipped; a missing or non-array tool_input becomes []. At most
     * MAX_PERMISSION_DENIALS entries are returned.
     *
     * @param  array<mixed>|null  $structured
     * @return list<array{tool_name: string, tool_input: array<mixed>}>
     */
    public static function permissionDenials(?array $structured): array
    {
        $raw = $structured['permission_denials'] ?? null;
        if (! is_array($raw)) {
            return [];
        }

        $denials = [];
        foreach ($raw as $entry) {
            if (count($denials) >= self::MAX_PERMISSION_DENIALS) {
                break;
            }
            if (! is_array($entry)) {
                continue;
            }
            $name = $entry['tool_name'] ?? null;
            if (! is_string($name) || $name === '') {
                continue;
            }
            $input = $entry['tool_input'] ?? null;
            $denials[] = ['tool_name' => $name, 'tool_input' => is_array($input) ? $input : []];
        }

        return $denials;
    }

    /**
     * Extract content from a parsed JSON result.
     *
     * @return array{content: string, structured: array|null}
     */
    public static function extractFromJson(string $agentKey, array $json): array
    {
        // Claude Code JSON output: { "result": "...", "cost_usd": 0.01, ... }
        // Or it may be an array of message objects
        if (isset($json['result'])) {
            return [
                'content' => is_string($json['result']) ? $json['result'] : json_encode($json['result']),
                'structured' => $json,
            ];
        }

        // Gemini CLI JSON output: { "response": { "text": "..." } } or { "text": "..." }
        if (isset($json['response']['text'])) {
            return [
                'content' => $json['response']['text'],
                'structured' => $json,
            ];
        }
        if (isset($json['text']) && is_string($json['text'])) {
            return [
                'content' => $json['text'],
                'structured' => $json,
            ];
        }

        // Amp --stream-json: { "type": "assistant", "content": "..." }
        // or final message with content field
        if (isset($json['content'])) {
            return [
                'content' => is_string($json['content']) ? $json['content'] : json_encode($json['content']),
                'structured' => $json,
            ];
        }

        // OpenCode JSON output: { "output": "..." } or { "message": "..." }
        if (isset($json['output']) && is_string($json['output'])) {
            return [
                'content' => $json['output'],
                'structured' => $json,
            ];
        }
        if (isset($json['message']) && is_string($json['message'])) {
            return [
                'content' => $json['message'],
                'structured' => $json,
            ];
        }

        // If it's an array of messages, get the last assistant message
        if (isset($json[0]) && is_array($json[0])) {
            $assistantMessages = array_filter($json, fn ($m) => ($m['role'] ?? '') === 'assistant');
            $last = end($assistantMessages);

            if ($last && isset($last['content'])) {
                $content = is_array($last['content'])
                    ? collect($last['content'])->where('type', 'text')->pluck('text')->implode("\n")
                    : $last['content'];

                return ['content' => $content, 'structured' => $json];
            }
        }

        // Generic fallback: stringify the whole thing
        return [
            'content' => json_encode($json, JSON_PRETTY_PRINT),
            'structured' => $json,
        ];
    }

    /**
     * Extract human-readable text from a Claude Code stream-json or Codex JSONL event.
     *
     * Returns the text content if the event contains displayable output, null otherwise.
     */
    public static function extractTextFromStreamEvent(string $eventLine): ?string
    {
        $event = json_decode($eventLine, true);

        if (! is_array($event)) {
            return null;
        }

        $type = $event['type'] ?? '';

        // Claude Code 2.1+ wraps streaming events in a stream_event envelope.
        // Unwrap to get the inner event for content_block_delta extraction.
        if ($type === 'stream_event' && isset($event['event'])) {
            $inner = $event['event'];
            $innerType = $inner['type'] ?? '';

            if ($innerType === 'content_block_delta') {
                $delta = $inner['delta'] ?? [];
                if (($delta['type'] ?? '') === 'text_delta' && ! empty($delta['text'])) {
                    return $delta['text'];
                }
            }

            return null;
        }

        // Claude Code stream-json: assistant message with text content blocks
        if ($type === 'assistant') {
            $content = $event['message']['content'] ?? [];
            $texts = [];

            foreach ($content as $block) {
                if (($block['type'] ?? '') === 'text' && ! empty($block['text'])) {
                    $texts[] = $block['text'];
                }
            }

            return ! empty($texts) ? implode("\n", $texts) : null;
        }

        // Claude Code stream-json (pre-2.1): content_block_delta with incremental text
        if ($type === 'content_block_delta') {
            $delta = $event['delta'] ?? [];
            if (($delta['type'] ?? '') === 'text_delta' && ! empty($delta['text'])) {
                return $delta['text'];
            }
        }

        // Codex: agent_message text from item.completed events
        if ($type === 'item.completed'
            && ($event['item']['type'] ?? '') === 'agent_message'
            && isset($event['item']['text'])) {
            return $event['item']['text'];
        }

        // Amp --stream-json: text content events
        if ($type === 'text' && ! empty($event['content'])) {
            return $event['content'];
        }

        // Gemini CLI stream-json: incremental text deltas
        if ($type === 'text_delta' && ! empty($event['text'])) {
            return $event['text'];
        }

        // Result events are handled by the done event — don't broadcast them as chunks
        return null;
    }

    public const MAX_BUILTIN_TOOL_CALLS = 500;

    /**
     * Names of the built-in (non-`mcp__`) tools the Claude Code CLI called, read
     * from the `tool_use` blocks of `assistant` events in a stream-json
     * transcript, in transcript order, one entry per call. Malformed lines are
     * skipped.
     *
     * For each `Bash` call it also returns the program name only (see
     * bashProgram()); arguments and the rest of the command are never kept.
     * Both lists are capped at MAX_BUILTIN_TOOL_CALLS independently.
     *
     * @return array{names: list<string>, truncated: bool, bash_programs: list<string>, bash_truncated: bool}
     */
    public static function builtinToolCalls(string $streamJson): array
    {
        $names = [];
        $programs = [];
        $truncated = false;
        $bashTruncated = false;

        foreach (preg_split('/\r\n|\n|\r/', $streamJson) ?: [] as $line) {
            $event = json_decode(trim($line), true);
            if (! is_array($event) || ($event['type'] ?? null) !== 'assistant') {
                continue;
            }
            $content = $event['message']['content'] ?? null;
            if (! is_array($content)) {
                continue;
            }
            foreach ($content as $block) {
                if (! is_array($block) || ($block['type'] ?? null) !== 'tool_use') {
                    continue;
                }
                $name = $block['name'] ?? null;
                if (! is_string($name) || $name === '' || str_starts_with($name, 'mcp__')) {
                    continue;
                }
                if (count($names) >= self::MAX_BUILTIN_TOOL_CALLS) {
                    $truncated = true;
                } else {
                    $names[] = $name;
                }
                if ($name === 'Bash') {
                    if (count($programs) >= self::MAX_BUILTIN_TOOL_CALLS) {
                        $bashTruncated = true;
                    } else {
                        $input = $block['input'] ?? null;
                        $command = is_array($input) ? ($input['command'] ?? null) : null;
                        $programs[] = self::bashProgram($command);
                    }
                }
            }
        }

        return [
            'names' => $names,
            'truncated' => $truncated,
            'bash_programs' => $programs,
            'bash_truncated' => $bashTruncated,
        ];
    }

    /**
     * The program a Bash command runs: its first command word, after leading
     * assignments (`NAME=`, `NAME+=`, `NAME[..]=`) and sudo/env/time/nohup,
     * reduced to a basename. The word is VALIDATED, never filtered: anything
     * that is not a plain program name (or looks like a secret) becomes `?`,
     * so no part of an argument, URL or token can end up stored. A wrapper
     * followed by a flag also gives `?`.
     */
    public static function bashProgram(mixed $command): string
    {
        if (! is_string($command)) {
            return '?';
        }

        $pos = 0;
        $len = strlen($command);
        $afterWrapper = false;

        while (true) {
            $word = self::nextShellWord($command, $pos, $len);
            if ($word === null) {
                return '?';
            }
            [$raw, $text] = $word;
            if ($raw === '') {
                return '?';
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\[[^\]]*\])?\+?=/', $raw) === 1) {
                continue;
            }
            if ($afterWrapper && str_starts_with($raw, '-')) {
                return '?';
            }
            if (in_array($text, ['sudo', 'env', 'time', 'nohup'], true)) {
                $afterWrapper = true;

                continue;
            }
            if (preg_match('/\s/', $text) === 1) {
                return '?';
            }
            $base = ($slash = strrpos($text, '/')) === false ? $text : substr($text, $slash + 1);

            return self::looksLikeProgramName($base) ? $base : '?';
        }
    }

    private static function looksLikeProgramName(string $name): bool
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9._+-]{0,31}$/', $name) !== 1) {
            return false;
        }
        if (preg_match('/^(sk-|sk_|rk_|ghp|gho|ghs|ghu|github_pat|glpat|xox|akia|eyj|aiza)/i', $name) === 1 || preg_match('/\d{8}/', $name) === 1) {
            return false;
        }
        preg_match_all('/[A-Za-z0-9]+/', $name, $runs);
        foreach ($runs[0] as $run) {
            if (strlen($run) > 20 && preg_match('/[A-Za-z]/', $run) === 1 && preg_match('/\d/', $run) === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reads one shell word starting at $pos (advanced past it). Returns
     * [raw, unquoted] or null on an unterminated quote. A word ends at
     * whitespace or ; | & < > ( ) outside quotes; an empty raw word means the
     * command starts with such an operator or is exhausted.
     * Backslashes work as in a shell: outside quotes the next character is
     * literal, inside double quotes only $ ` " \ and newline are escaped, and
     * backslash-newline is a line continuation, left out of both strings.
     * An unquoted ${...} is one unit: spaces, operators and # inside it do not
     * end the word, and an unclosed one gives null.
     * CommandRule and CommandRuleMatcher reuse it to split shell commands.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function nextShellWord(string $s, int &$pos, int $len): ?array
    {
        while ($pos < $len) {
            if (ctype_space($s[$pos])) {
                $pos++;
            } elseif (substr($s, $pos, 2) === "\\\n") {
                $pos += 2;
            } else {
                break;
            }
        }

        $raw = '';
        $text = '';
        $quote = null;
        $braces = 0; // open unquoted ${
        $dollar = false; // the previous character is an unquoted, unpaired $

        while ($pos < $len) {
            $c = $s[$pos];
            if ($c === '\\' && $quote !== "'" && $pos + 1 < $len) {
                $next = $s[$pos + 1];
                $pos += 2;
                if ($next === "\n") {
                    continue;
                }
                $dollar = false;
                $raw .= $c.$next;
                $text .= $quote === null || str_contains('$`"\\', $next) ? $next : $c.$next;

                continue;
            }
            if ($quote !== null) {
                $raw .= $c;
                $pos++;
                if ($c === $quote) {
                    $quote = null;
                } else {
                    $text .= $c;
                }

                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
                $dollar = false;
                $raw .= $c;
                $pos++;

                continue;
            }
            if ($braces === 0 && (ctype_space($c) || str_contains(';|&<>()', $c))) {
                break;
            }
            if ($c === '{' && $dollar) {
                $braces++;
            } elseif ($c === '}' && $braces > 0) {
                $braces--;
            }
            $dollar = $c === '$' && ! $dollar; // $$ is the process id
            $raw .= $c;
            $text .= $c;
            $pos++;
        }

        return $quote !== null || $braces > 0 ? null : [$raw, $text];
    }

    /**
     * Token usage of a local agent run. For Claude Code (claude-code and
     * claude-code-vps) the counts come from the `usage` block of the claude -p
     * result (JSON result object or stream-json result event): input_tokens is
     * the uncached input, cache_read_input_tokens and
     * cache_creation_input_tokens go to their own fields. When the block is
     * missing or malformed, or for any other agent, the 4-characters-per-token
     * estimate is used.
     *
     * total_cost_usd is deliberately ignored: claude -p runs on the CLI's own
     * credentials, so it is a list price, not a charge (see ClaudeCliDriver).
     * costCredits is always 0.
     *
     * @param  array<mixed>|null  $structured
     */
    public static function usage(string $agentKey, ?array $structured, string $prompt, string $content): AiUsageDTO
    {
        $usage = $structured['usage'] ?? null;

        if (in_array($agentKey, ['claude-code', 'claude-code-vps'], true)
            && is_array($usage)
            && self::isTokenCount($usage['input_tokens'] ?? null)
            && self::isTokenCount($usage['output_tokens'] ?? null)) {
            $cacheRead = $usage['cache_read_input_tokens'] ?? null;
            $cacheWrite = $usage['cache_creation_input_tokens'] ?? null;

            return new AiUsageDTO(
                promptTokens: $usage['input_tokens'],
                completionTokens: $usage['output_tokens'],
                costCredits: 0,
                cachedInputTokens: self::isTokenCount($cacheRead) ? $cacheRead : 0,
                cacheWriteInputTokens: self::isTokenCount($cacheWrite) ? $cacheWrite : 0,
            );
        }

        return new AiUsageDTO(
            promptTokens: self::estimateTokens($prompt),
            completionTokens: self::estimateTokens($content),
            costCredits: 0,
        );
    }

    /**
     * @phpstan-assert-if-true int<0, max> $value
     */
    private static function isTokenCount(mixed $value): bool
    {
        return is_int($value) && $value >= 0;
    }

    /**
     * Rough token estimate (4 chars per token).
     */
    public static function estimateTokens(string $text): int
    {
        return (int) ceil(strlen($text) / 4);
    }
}
