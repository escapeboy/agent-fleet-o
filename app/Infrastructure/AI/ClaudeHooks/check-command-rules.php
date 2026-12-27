<?php

/*
 * Claude Code PreToolUse hook for per-agent shell command rules. Runs without
 * Laravel. Built and called by ClaudeCodeCommandRuleHook.
 *
 * argv[1]: base64 JSON {rules: [{words, action}], grants: [prefix]}
 * argv[2]: optional file that receives the refused Ask rule prefixes
 * stdin:   the hook JSON of the tool call
 *
 * Allowed: prints one fixed word and exits 0. It never emits an "allow"
 * decision, so the permission list and its deny rules still apply.
 * Refused: writes a reason to stderr and exits 2.
 */

use App\Domain\Agent\DTOs\CommandRule;
use App\Domain\Agent\Enums\CommandRuleAction;
use App\Domain\Agent\Services\CommandRuleMatcher;

$maxCommandBytes = 32768;
$maxSeconds = 8;

$refuse = static function (string $reason): never {
    fwrite(STDERR, $reason."\n");
    exit(2);
};

set_time_limit($maxSeconds);
if (function_exists('pcntl_alarm')) {
    pcntl_alarm($maxSeconds);
}

try {
    $app = dirname(__DIR__, 3);
    require $app.'/Domain/Agent/Enums/CommandRuleAction.php';
    require $app.'/Domain/Agent/DTOs/CommandRule.php';
    require $app.'/Infrastructure/AI/Gateways/LocalAgentOutputParser.php';
    require $app.'/Domain/Agent/Services/CommandRuleMatcher.php';

    $payload = json_decode((string) base64_decode($argv[1] ?? '', true), true, flags: JSON_THROW_ON_ERROR);
    $rules = array_map(
        static fn (array $rule): CommandRule => new CommandRule($rule['words'], CommandRuleAction::from($rule['action'])),
        $payload['rules'],
    );

    $input = json_decode((string) stream_get_contents(STDIN, 1_048_576), true);
    $command = $input['tool_input']['command'] ?? null;
    if (! is_string($command)) {
        $refuse('FleetQ command rules: no command to check, so it is refused.');
    }
    if (strlen($command) > $maxCommandBytes) {
        $refuse('FleetQ command rules: the command is too long to check. Run shorter commands.');
    }

    $result = (new CommandRuleMatcher)->explain($command, $rules, $payload['grants']);
} catch (Throwable) {
    $refuse('FleetQ command rules: the check could not run, so the command is refused.');
}

if ($result['action'] === CommandRuleAction::Allow) {
    echo 'fleetq-command-allowed';
    exit(0);
}

if ($result['action'] === CommandRuleAction::Block) {
    $refuse("Blocked by this agent's shell command rules. Do not retry it or work around it.");
}

if ($result['unverifiable']) {
    $refuse('Refused: part of this command is hidden from the command rules (substitution, eval, sh -c or similar). Run the command directly, without the hidden part.');
}

// Only the rule prefixes are logged, never the command. A failed write does
// not change the refusal.
if (($argv[2] ?? '') !== '') {
    umask(0077);
    @file_put_contents($argv[2], implode("\n", $result['rules'])."\n", FILE_APPEND | LOCK_EX);
}

$refuse('Needs approval (command rule: '.implode(', ', $result['rules']).'). A person can approve it for a later run; do not work around it.');
