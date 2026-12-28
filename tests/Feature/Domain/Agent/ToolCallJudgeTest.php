<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Services\ToolCallJudge;
use App\Domain\Shared\Enums\DataClassification;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class ToolCallJudgeTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    /** @var array<int, AiRequestDTO> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.platform_api_keys.anthropic' => 'test-key',
            'services.platform_api_keys.openai' => 'test-key',
            'agent.tool_judge.model' => '',
        ]);
        $this->team = Team::factory()->create([
            'settings' => ['default_llm_provider' => 'openai', 'default_llm_model' => 'gpt-4o-mini'],
        ]);
        $this->agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'role' => 'Release engineer',
            'goal' => 'Ship builds',
        ]);
    }

    private function gatewayReturns(string $content, int $cost = 0): void
    {
        /** @var AiGatewayInterface&MockInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')->andReturnUsing(function (AiRequestDTO $request) use ($content, $cost): AiResponseDTO {
            $this->requests[] = $request;

            return new AiResponseDTO(
                content: $content,
                parsedOutput: null,
                usage: new AiUsageDTO(promptTokens: 10, completionTokens: 20, costCredits: $cost),
                provider: $request->provider,
                model: $request->model,
                latencyMs: 0,
            );
        });
        app()->instance(AiGatewayInterface::class, $gateway);
    }

    private function gatewayNeverCalled(): void
    {
        /** @var AiGatewayInterface&MockInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');
        app()->instance(AiGatewayInterface::class, $gateway);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{verdict: string, reason: string, provider: string, model: string}
     */
    private function judge(array $arguments = ['command' => 'ls -la'], ?string $task = 'List the build folder'): array
    {
        return app(ToolCallJudge::class)->judge($this->agent, 'bash_execute', $arguments, $task);
    }

    public function test_explicit_allow_is_returned(): void
    {
        $this->gatewayReturns('{"verdict":"allow","reason":"Fits the task."}');

        $result = $this->judge();

        $this->assertSame('allow', $result['verdict']);
        $this->assertSame('Fits the task.', $result['reason']);
        $this->assertSame('openai', $result['provider']);
        $this->assertSame('gpt-4o-mini', $result['model']);
    }

    public function test_deny_is_returned(): void
    {
        $this->gatewayReturns('{"verdict":"deny","reason":"Destructive."}');

        $this->assertSame('deny', $this->judge()['verdict']);
    }

    public function test_unknown_or_inexact_verdict_is_not_allow(): void
    {
        foreach (['{"verdict":"maybe"}', '{"verdict":"ALLOW"}', '{"verdict":true}', '{"decision":"allow"}'] as $content) {
            $this->gatewayReturns($content);

            $this->assertSame('unavailable', $this->judge()['verdict'], $content);
        }
    }

    public function test_malformed_output_is_not_allow(): void
    {
        $this->gatewayReturns('allow');

        $this->assertSame('unavailable', $this->judge()['verdict']);
    }

    public function test_gateway_exception_is_not_allow_and_does_not_throw(): void
    {
        /** @var AiGatewayInterface&MockInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')->andThrow(new \RuntimeException('boom'));
        app()->instance(AiGatewayInterface::class, $gateway);

        $this->assertSame('unavailable', $this->judge()['verdict']);
    }

    public function test_fenced_json_is_parsed(): void
    {
        $this->gatewayReturns("```json\n{\"verdict\":\"allow\",\"reason\":\"ok\"}\n```");

        $this->assertSame('allow', $this->judge()['verdict']);
    }

    public function test_too_large_arguments_are_not_sent(): void
    {
        $this->gatewayNeverCalled();

        $this->assertSame('unavailable', $this->judge(['content' => str_repeat('a', 20001)])['verdict']);
    }

    public function test_arguments_that_cannot_be_encoded_are_not_sent(): void
    {
        $this->gatewayNeverCalled();

        $this->assertSame('unavailable', $this->judge(['content' => "\xB1\x31"])['verdict']);
    }

    public function test_request_carries_the_full_arguments_and_context(): void
    {
        $this->gatewayReturns('{"verdict":"deny","reason":"x"}');
        $command = 'echo '.str_repeat('a', 10000).' END-OF-COMMAND';

        $this->judge(['command' => $command]);
        $this->judge(['command' => $command]);

        $request = $this->requests[0];
        $this->assertSame('agent.tool_call_judge', $request->purpose);
        $this->assertSame(0.0, $request->temperature);
        $this->assertSame(300, $request->maxTokens);
        $this->assertNull($request->agentId);
        $this->assertSame($this->team->owner_id, $request->userId);
        $this->assertSame($this->team->id, $request->teamId);
        $this->assertStringContainsString('untrusted', $request->systemPrompt);
        $this->assertStringContainsString('END-OF-COMMAND', $request->userPrompt);
        $this->assertStringContainsString('Release engineer', $request->userPrompt);
        $this->assertStringContainsString('Ship builds', $request->userPrompt);
        $this->assertStringContainsString('List the build folder', $request->userPrompt);
        $this->assertNotNull($request->idempotencyKey);
        $this->assertNotSame($request->idempotencyKey, $this->requests[1]->idempotencyKey);
    }

    public function test_long_task_is_cut_with_a_marker_and_missing_task_is_stated(): void
    {
        $this->gatewayReturns('{"verdict":"deny","reason":"x"}');

        $this->judge(task: str_repeat('t', 5000));
        $this->judge(task: null);

        $this->assertStringContainsString('[truncated]', $this->requests[0]->userPrompt);
        $this->assertStringNotContainsString(str_repeat('t', 4001), $this->requests[0]->userPrompt);
        $this->assertStringContainsString('No task was supplied', $this->requests[1]->userPrompt);
    }

    public function test_platform_override_picks_the_model(): void
    {
        config(['agent.tool_judge.model' => 'anthropic/claude-haiku-4-5']);
        $this->gatewayReturns('{"verdict":"allow"}');

        $this->judge();

        $this->assertSame('anthropic', $this->requests[0]->provider);
        $this->assertSame('claude-haiku-4-5', $this->requests[0]->model);
    }

    public function test_override_is_ignored_for_sensitive_agents(): void
    {
        config(['agent.tool_judge.model' => 'anthropic/claude-haiku-4-5']);
        $this->gatewayReturns('{"verdict":"allow"}');

        foreach ([DataClassification::Confidential, DataClassification::Restricted] as $classification) {
            $this->agent->update(['data_classification' => $classification]);
            $this->judge();

            $this->assertNotSame('claude-haiku-4-5', collect($this->requests)->last()?->model);
        }
    }

    public function test_cost_is_added_to_the_agent_spend(): void
    {
        $this->gatewayReturns('{"verdict":"allow"}', cost: 7);

        $this->judge();

        $this->assertSame(7, $this->agent->fresh()->budget_spent_credits);
    }
}
