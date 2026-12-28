<?php

namespace Tests\Unit\Infrastructure\AI;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

class HostBridgeExecuteModelTest extends TestCase
{
    private const SECRET = 'test-bridge-secret';

    private string $binDir = '';

    private string $url = '';

    private ?Process $server = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->binDir = sys_get_temp_dir().'/fleetq_bridge_'.bin2hex(random_bytes(6));
        mkdir($this->binDir);

        // Fake CLI: prints each argument on its own line.
        $this->writeExecutable('claude', "#!/bin/sh\nprintf '%s\\n' \"\$@\"\n");
        // The bridge preamble loops over `seq 3 20` to close descriptors. Some
        // shells abort on two-digit descriptors, so the loop gets no items here.
        $this->writeExecutable('seq', "#!/bin/sh\nexit 0\n");

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $this->url = 'http://'.$address;
        $this->server = new Process(
            [PHP_BINARY, '-S', $address, base_path('docker/host-bridge.php')],
            base_path(),
            [
                'PATH' => $this->binDir.PATH_SEPARATOR.getenv('PATH'),
                'LOCAL_AGENT_BRIDGE_SECRET' => self::SECRET,
            ],
        );
        $this->server->start();

        $this->waitForServer();
    }

    protected function tearDown(): void
    {
        $this->server?->stop(1);
        File::deleteDirectory($this->binDir);

        parent::tearDown();
    }

    public function test_execute_passes_the_model_to_claude_code(): void
    {
        $args = $this->executeAgent(['model' => 'claude-opus-4-6']);

        $this->assertModelArgument('claude-opus-4-6', $args);
    }

    public function test_execute_passes_the_model_in_assistant_mode(): void
    {
        $args = $this->executeAgent([
            'model' => 'claude-opus-4-6',
            'purpose' => 'platform_assistant',
            'system_prompt' => 'system',
            'user_prompt' => 'hello',
        ]);

        $this->assertContains('--system-prompt', $args);
        $this->assertModelArgument('claude-opus-4-6', $args);
    }

    public function test_execute_adds_no_model_flag_for_the_agent_key(): void
    {
        $this->assertNotContains('--model', $this->executeAgent(['model' => 'claude-code']));
    }

    public function test_execute_ignores_a_model_that_is_not_a_string(): void
    {
        $args = $this->executeAgent([
            'model' => ['claude-opus-4-6'],
            'purpose' => 'platform_assistant',
            'system_prompt' => 'system',
        ]);

        $this->assertContains('--print', $args);
        $this->assertNotContains('--model', $args);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function executeAgent(array $payload): array
    {
        $response = Http::withToken(self::SECRET)->timeout(30)->post($this->url.'/execute', [
            'agent_key' => 'claude-code',
            'prompt' => 'hello',
            'timeout' => 20,
            ...$payload,
        ]);

        $this->assertTrue($response->json('success'), $response->body());

        return explode("\n", (string) $response->json('output'));
    }

    /**
     * @param  list<string>  $args
     */
    private function assertModelArgument(string $model, array $args): void
    {
        $position = array_search('--model', $args, true);

        $this->assertNotFalse($position, 'The CLI did not receive --model.');
        $this->assertSame($model, $args[$position + 1]);
    }

    private function writeExecutable(string $name, string $content): void
    {
        file_put_contents($this->binDir.'/'.$name, $content);
        chmod($this->binDir.'/'.$name, 0755);
    }

    private function waitForServer(): void
    {
        $deadline = microtime(true) + 10;

        while (microtime(true) < $deadline) {
            try {
                if (Http::timeout(1)->get($this->url.'/health')->successful()) {
                    return;
                }
            } catch (Throwable) {
                usleep(100_000);
            }
        }

        $this->fail('The host bridge did not start: '.$this->server?->getErrorOutput());
    }
}
