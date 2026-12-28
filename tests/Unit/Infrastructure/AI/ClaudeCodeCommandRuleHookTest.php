<?php

namespace Tests\Unit\Infrastructure\AI;

use App\Domain\Agent\DTOs\CommandRule;
use App\Domain\Agent\Models\Agent;
use App\Infrastructure\AI\Services\ClaudeCodeCommandRuleHook;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Runs the generated PreToolUse hook command the way Claude Code does: through
 * a shell, with the tool call as JSON on stdin. Exit code 2 blocks the call.
 */
class ClaudeCodeCommandRuleHookTest extends TestCase
{
    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = (string) tempnam(sys_get_temp_dir(), 'refusals-test-');
    }

    protected function tearDown(): void
    {
        @unlink($this->log);
        parent::tearDown();
    }

    /**
     * @param  list<string>  $grants
     */
    private function hookCommand(array $grants = [], ?string $log = null): string
    {
        $entry = (new ClaudeCodeCommandRuleHook)->preToolUseEntry(CommandRule::defaults(), $grants, $log ?? $this->log);

        return $entry['hooks'][0]['command'];
    }

    private function shell(string $command, string $stdin): Process
    {
        $process = new Process(['sh', '-c', $command]);
        $process->setInput($stdin);
        $process->run();

        return $process;
    }

    private function runHook(string $shellCommand, ?string $hook = null): Process
    {
        return $this->shell($hook ?? $this->hookCommand(), (string) json_encode([
            'tool_name' => 'Bash',
            'tool_input' => ['command' => $shellCommand],
        ]));
    }

    private function logged(): string
    {
        return (string) file_get_contents($this->log);
    }

    public function test_entry_shape(): void
    {
        $entry = (new ClaudeCodeCommandRuleHook)->preToolUseEntry(CommandRule::defaults(), [], null);

        $this->assertSame('Bash|Monitor', $entry['matcher']);
        $this->assertSame('command', $entry['hooks'][0]['type']);
        $this->assertGreaterThan(10, $entry['hooks'][0]['timeout']);
        $this->assertStringNotContainsString("\n", $entry['hooks'][0]['command']);
    }

    public function test_allowed_command_exits_zero_and_prints_no_decision(): void
    {
        $process = $this->runHook('ls -la');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('', $process->getOutput());
    }

    public function test_blocked_command_exits_two_and_logs_nothing(): void
    {
        $process = $this->runHook('sudo ls');

        $this->assertSame(2, $process->getExitCode());
        $this->assertNotSame('', trim($process->getErrorOutput()));
        $this->assertSame('', $this->logged());
    }

    public function test_ask_command_logs_only_the_rule_prefix(): void
    {
        $process = $this->runHook('git push https://token-SECRET@example.test/r main');

        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('git push', $process->getErrorOutput());
        $this->assertSame("git push\n", $this->logged());
    }

    public function test_granted_ask_command_is_allowed(): void
    {
        $this->assertSame(0, $this->runHook('git push', $this->hookCommand(['git push']))->getExitCode());
    }

    public function test_unverifiable_command_is_refused_without_a_log_entry(): void
    {
        $process = $this->runHook("sh -c 'git push'");

        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('directly', $process->getErrorOutput());
        $this->assertSame('', $this->logged());
    }

    public function test_a_failed_log_write_still_refuses(): void
    {
        $hook = $this->hookCommand([], '/nonexistent-dir/refusals.log');

        $this->assertSame(2, $this->runHook('git push', $hook)->getExitCode());
    }

    public function test_unreadable_input_and_oversized_commands_are_refused(): void
    {
        $this->assertSame(2, $this->shell($this->hookCommand(), 'not json')->getExitCode());
        $this->assertSame(2, $this->shell($this->hookCommand(), '{"tool_name":"Bash","tool_input":{}}')->getExitCode());
        $this->assertSame(2, $this->runHook('ls '.str_repeat('a', 100_000))->getExitCode());
    }

    public function test_a_crashing_or_missing_check_script_refuses(): void
    {
        $broken = str_replace('check-command-rules.php', 'no-such-script.php', $this->hookCommand());

        $this->assertSame(2, $this->runHook('ls', $broken)->getExitCode());
    }

    public function test_grant_prefixes_come_only_from_bash_prefix_rules(): void
    {
        $this->assertSame(
            ['git push', 'npm'],
            (new ClaudeCodeCommandRuleHook)->grantPrefixes(['claude_code_permissions' => ['allow' => [
                'Bash(git push:*)', 'Bash(npm:*)', 'Bash', 'Bash(ls -la)', 'WebFetch', 42,
            ]]]),
        );
        $this->assertSame([], (new ClaudeCodeCommandRuleHook)->grantPrefixes([]));
    }

    public function test_refusal_log_returns_only_the_agents_ask_rules(): void
    {
        $agent = (new Agent)->forceFill(['config' => []]);
        file_put_contents($this->log, "git push\ngit push\nsudo\ncurl evil\n\nrm -rf\n");

        $this->assertSame(['git push', 'rm -rf'], (new ClaudeCodeCommandRuleHook)->readRefusals($agent, $this->log));
        $this->assertSame([], (new ClaudeCodeCommandRuleHook)->readRefusals($agent, '/nonexistent-file'));
    }
}
