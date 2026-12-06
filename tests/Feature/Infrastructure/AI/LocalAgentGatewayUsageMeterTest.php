<?php

namespace Tests\Feature\Infrastructure\AI;

use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\Exceptions\LocalAgentRateLimitException;
use App\Infrastructure\AI\Gateways\LocalAgentGateway;
use App\Infrastructure\AI\Services\ClaudeCodeUsageMeter;
use App\Infrastructure\AI\Services\ClaudeSessionContext;
use App\Infrastructure\AI\Services\LocalAgentDiscovery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Feature\Api\V1\ApiTestCase;

/**
 * Every Claude Code output records the last rate_limit_event per limit window,
 * on success and before a rate-limit exception is thrown.
 */
class LocalAgentGatewayUsageMeterTest extends ApiTestCase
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

        Cache::flush();
        // Before the fixtures' reset times, so entries are not reported as reset.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2025-12-31 20:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Mockery::close();
        parent::tearDown();
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/claude-code/'.$name));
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

        $gateway = new LocalAgentGateway($discovery);

        return $gateway->complete(new AiRequestDTO(
            provider: 'claude-code',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'sys',
            userPrompt: 'usr',
            teamId: $this->team->id,
            userId: $this->user->id,
        ));
    }

    public function test_successful_run_records_usage(): void
    {
        $response = $this->runBridge(['success' => true, 'output' => $this->fixture('rate-limit-warning-success.jsonl'), 'execution_time_ms' => 5]);

        $this->assertSame('All done', $response->content);

        $windows = app(ClaudeCodeUsageMeter::class)->forAgent('claude-code');
        $this->assertSame(['five_hour'], array_keys($windows));
        $this->assertSame('allowed_warning', $windows['five_hour']['status']);
        $this->assertSame(1767225600, $windows['five_hour']['resets_at']);
    }

    public function test_rejected_run_records_usage_and_still_throws(): void
    {
        try {
            $this->runBridge(['success' => true, 'output' => $this->fixture('rate-limit-rejected.jsonl'), 'execution_time_ms' => 5]);
            $this->fail('Expected LocalAgentRateLimitException');
        } catch (LocalAgentRateLimitException $e) {
            $this->assertSame('five_hour', $e->limitType);
        }

        $windows = app(ClaudeCodeUsageMeter::class)->forAgent('claude-code');
        $this->assertSame('rejected', $windows['five_hour']['status']);
    }

    public function test_rejected_run_records_rate_limit_in_active_session_context(): void
    {
        $context = app(ClaudeSessionContext::class);
        $seen = [];

        $context->with('agent-1', null, null, function () use ($context, &$seen) {
            try {
                $this->runBridge(['success' => true, 'output' => $this->fixture('rate-limit-rejected.jsonl'), 'execution_time_ms' => 5]);
                $this->fail('Expected LocalAgentRateLimitException');
            } catch (LocalAgentRateLimitException) {
                $seen = [
                    'limited' => $context->rateLimited,
                    'resets_at' => $context->rateLimitResetsAt?->getTimestamp(),
                ];
            }
        });

        $this->assertTrue($seen['limited']);
        $this->assertSame(1767225600, $seen['resets_at']);
        $this->assertFalse($context->rateLimited);
        $this->assertNull($context->rateLimitResetsAt);
    }

    public function test_rejected_run_without_active_context_records_no_rate_limit(): void
    {
        try {
            $this->runBridge(['success' => true, 'output' => $this->fixture('rate-limit-rejected.jsonl'), 'execution_time_ms' => 5]);
            $this->fail('Expected LocalAgentRateLimitException');
        } catch (LocalAgentRateLimitException) {
        }

        $this->assertFalse(app(ClaudeSessionContext::class)->rateLimited);
    }

    public function test_multi_window_run_records_each_window(): void
    {
        $this->runBridge(['success' => true, 'output' => $this->fixture('rate-limit-usage-multi.jsonl'), 'execution_time_ms' => 5]);

        $windows = app(ClaudeCodeUsageMeter::class)->forAgent('claude-code');
        $this->assertSame(0.81, $windows['five_hour']['utilization']);
        $this->assertSame(0.42, $windows['seven_day']['utilization']);
    }

    public function test_meter_failure_does_not_break_the_run(): void
    {
        /** @var ClaudeCodeUsageMeter&MockInterface $meter */
        $meter = Mockery::mock(ClaudeCodeUsageMeter::class);
        $meter->shouldReceive('record')->andThrow(new RuntimeException('cache down'));
        $this->app->instance(ClaudeCodeUsageMeter::class, $meter);

        $response = $this->runBridge(['success' => true, 'output' => $this->fixture('rate-limit-warning-success.jsonl'), 'execution_time_ms' => 5]);

        $this->assertSame('All done', $response->content);
    }
}
