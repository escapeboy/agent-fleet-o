<?php

namespace Tests\Unit\Infrastructure\AI;

use Tests\TestCase;

class HostBridgeCommandsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        require_once base_path('docker/host-bridge-commands.php');
    }

    public function test_claude_code_command_uses_the_selected_model(): void
    {
        $command = build_command('claude-code', '/usr/bin/claude', model: 'claude-opus-4-6');

        $this->assertStringContainsString(' --model '.escapeshellarg('claude-opus-4-6'), (string) $command);
    }

    public function test_claude_code_command_has_no_model_flag_for_default_values(): void
    {
        foreach ([null, '', '  ', 'auto', 'claude-code'] as $model) {
            $command = build_command('claude-code', '/usr/bin/claude', model: $model);

            $this->assertStringNotContainsString('--model', (string) $command);
        }
    }

    public function test_claude_code_model_value_is_shell_escaped(): void
    {
        $model = "x'; touch /tmp/pwned; '";

        $command = build_command('claude-code', '/usr/bin/claude', model: $model);

        $this->assertStringContainsString(' --model '.escapeshellarg($model), (string) $command);
    }

    public function test_codex_command_keeps_its_model_behaviour(): void
    {
        $command = build_command('codex', '/usr/bin/codex', model: 'auto');

        $this->assertStringEndsWith('exec --json --full-auto --model '.escapeshellarg('auto'), (string) $command);
    }

    public function test_assistant_command_passes_the_model_unescaped_as_two_arguments(): void
    {
        $args = build_claude_code_assistant_command('/usr/bin/claude', 'system', false, 'claude-opus-4-6')['command'];

        $position = array_search('--model', $args, true);

        $this->assertNotFalse($position);
        $this->assertSame('claude-opus-4-6', $args[$position + 1]);
    }

    public function test_assistant_command_has_no_model_flag_for_default_values(): void
    {
        foreach ([null, '', 'auto', 'claude-code'] as $model) {
            $args = build_claude_code_assistant_command('/usr/bin/claude', 'system', false, $model)['command'];

            $this->assertNotContains('--model', $args);
        }
    }
}
