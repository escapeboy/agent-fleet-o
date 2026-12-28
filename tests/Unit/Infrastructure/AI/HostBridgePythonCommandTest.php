<?php

namespace Tests\Unit\Infrastructure\AI;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class HostBridgePythonCommandTest extends TestCase
{
    /** Loads the bridge without starting the server and prints build_command() results. */
    private const SCRIPT = <<<'PYTHON'
        import json, runpy, sys
        bridge = runpy.run_path(sys.argv[1])
        cases = json.loads(sys.argv[2])
        print(json.dumps([bridge["build_command"](*case) for case in cases]))
        PYTHON;

    public function test_claude_code_command_uses_the_selected_model(): void
    {
        [$command] = $this->buildCommands([['claude-code', '/usr/bin/claude', 'claude-opus-4-6']]);

        $this->assertStringEndsWith(' --model claude-opus-4-6', $command);
    }

    public function test_claude_code_command_has_no_model_flag_for_default_values(): void
    {
        $commands = $this->buildCommands(array_map(
            fn (mixed $model): array => ['claude-code', '/usr/bin/claude', $model],
            [null, '', '  ', 'auto', 'claude-code', ['claude-opus-4-6']],
        ));

        foreach ($commands as $command) {
            $this->assertStringNotContainsString('--model', $command);
        }
    }

    public function test_model_and_paths_are_shell_quoted(): void
    {
        [$claude, $cursor] = $this->buildCommands([
            ['claude-code', '/opt/my tools/claude', 'a{b}; touch x'],
            ['cursor', '/usr/bin/agent', 'auto', '/tmp/prompt file'],
        ]);

        $this->assertStringStartsWith("'/opt/my tools/claude' ", $claude);
        $this->assertStringEndsWith(" --model 'a{b}; touch x'", $claude);
        $this->assertStringContainsString("\$(cat '/tmp/prompt file')", $cursor);
        $this->assertStringNotContainsString('--model', $cursor);
    }

    public function test_codex_skips_only_an_empty_model(): void
    {
        [$auto, $empty] = $this->buildCommands([
            ['codex', '/usr/bin/codex', 'auto'],
            ['codex', '/usr/bin/codex', ''],
        ]);

        $this->assertStringEndsWith(' --model auto', $auto);
        $this->assertStringNotContainsString('--model', $empty);
    }

    /**
     * @param  list<array<int, mixed>>  $cases
     * @return list<string>
     */
    private function buildCommands(array $cases): array
    {
        $python = (new ExecutableFinder)->find('python3');

        if ($python === null) {
            $this->markTestSkipped('python3 is not available.');
        }

        $process = new Process(
            [$python, '-c', self::SCRIPT, base_path('docker/host-bridge.py'), (string) json_encode($cases)],
            env: ['PYTHONDONTWRITEBYTECODE' => '1'],
        );
        $process->mustRun();

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }
}
