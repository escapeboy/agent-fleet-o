<?php

namespace Tests\Feature\Infrastructure\AI;

use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\Gateways\LocalAgentGateway;
use App\Infrastructure\AI\Gateways\LocalAgentOutputParser;
use App\Infrastructure\AI\Gateways\LocalAgentPromptBuilder;
use App\Infrastructure\AI\Services\LocalAgentDiscovery;
use Illuminate\Support\Facades\Http;
use Mockery;
use Mockery\MockInterface;
use Tests\Feature\Api\V1\ApiTestCase;

/**
 * Claude Code runs store the token counts from the claude -p `usage` block
 * and fall back to the 4-characters-per-token estimate when it is missing.
 */
class LocalAgentGatewayUsageTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['llm_providers.claude-code' => [
            'name' => 'Claude Code (Local)',
            'local' => true,
            'agent_key' => 'claude-code',
            'models' => [
                'claude-sonnet-4-5' => ['label' => 'Claude Sonnet 4.5', 'input_cost' => 0, 'output_cost' => 0],
            ],
        ]]);

        config(['local_agents.timeout' => 60]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/claude-code/'.$name));
    }

    private function request(): AiRequestDTO
    {
        return new AiRequestDTO(
            provider: 'claude-code',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'sys',
            userPrompt: 'usr',
            teamId: $this->team->id,
            userId: $this->user->id,
        );
    }

    /**
     * @param  array<string, mixed>  $bridgeResponse
     */
    private function runBridge(array $bridgeResponse): AiResponseDTO
    {
        /** @var LocalAgentDiscovery&MockInterface $discovery */
        $discovery = Mockery::mock(LocalAgentDiscovery::class);
        $discovery->shouldReceive('agentConfig')->andReturn(['name' => 'Claude Code', 'binary' => 'claude']);
        $discovery->shouldReceive('isBridgeMode')->andReturn(true);
        $discovery->shouldReceive('bridgeUrl')->andReturn('http://bridge.test:9000');
        $discovery->shouldReceive('bridgeSecret')->andReturn('test-secret');

        Http::fake([
            'http://bridge.test:9000/execute' => Http::response($bridgeResponse, 200),
        ]);

        return (new LocalAgentGateway($discovery))->complete($this->request());
    }

    public function test_json_result_usage_is_stored(): void
    {
        $response = $this->runBridge(['success' => true, 'output' => $this->fixture('usage-json.json'), 'execution_time_ms' => 5]);

        $this->assertSame('Usage answer', $response->content);
        $this->assertSame(123, $response->usage->promptTokens);
        $this->assertSame(456, $response->usage->completionTokens);
        $this->assertSame(7890, $response->usage->cachedInputTokens);
        $this->assertSame(321, $response->usage->cacheWriteInputTokens);
        $this->assertSame(0, $response->usage->costCredits);
    }

    public function test_missing_usage_falls_back_to_estimate(): void
    {
        $response = $this->runBridge(['success' => true, 'output' => $this->fixture('usage-missing.json'), 'execution_time_ms' => 5]);

        $prompt = LocalAgentPromptBuilder::buildPrompt($this->request());

        $this->assertSame('No usage here', $response->content);
        $this->assertSame(LocalAgentOutputParser::estimateTokens($prompt), $response->usage->promptTokens);
        $this->assertSame(LocalAgentOutputParser::estimateTokens('No usage here'), $response->usage->completionTokens);
        $this->assertSame(0, $response->usage->cachedInputTokens);
        $this->assertSame(0, $response->usage->cacheWriteInputTokens);
        $this->assertSame(0, $response->usage->costCredits);
    }

    public function test_exit_one_recovery_uses_stream_result_usage(): void
    {
        $response = $this->runBridge([
            'success' => false,
            'exit_code' => 1,
            'output' => $this->fixture('usage-stream.jsonl'),
            'error' => 'Process exited with non-zero code',
        ]);

        $this->assertSame('Streamed answer', $response->content);
        $this->assertSame(42, $response->usage->promptTokens);
        $this->assertSame(77, $response->usage->completionTokens);
        $this->assertSame(5000, $response->usage->cachedInputTokens);
        $this->assertSame(900, $response->usage->cacheWriteInputTokens);
        $this->assertSame(0, $response->usage->costCredits);
    }
}
