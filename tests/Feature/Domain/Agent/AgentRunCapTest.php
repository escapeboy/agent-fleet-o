<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Actions\NotifyAgentRunCapReached;
use App\Domain\Budget\Enums\LedgerType;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class AgentRunCapTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    /** @var MockInterface&AiGatewayInterface */
    private MockInterface $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->owner = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Run Cap Team',
            'slug' => 'run-cap-'.uniqid(),
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);
        $this->owner->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
        $this->actingAs($this->owner);

        CreditLedger::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->owner->id,
            'type' => LedgerType::Purchase,
            'amount' => 100000,
            'balance_after' => 100000,
            'description' => 'Test credit',
        ]);

        /** @var MockInterface&AiGatewayInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('estimateCost')->andReturn(0)->byDefault();
        $this->gateway = $gateway;
        $this->app->instance(AiGatewayInterface::class, $gateway);
    }

    public function test_third_zero_cost_run_is_refused_without_calling_the_gateway(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 09:00:00', 'UTC'));
        $this->gateway->shouldReceive('complete')->twice()->andReturn($this->okResponse());
        $agent = $this->agent(['run_cap' => 2]);

        $statuses = [
            $this->runAgent($agent)['execution']->status,
            $this->runAgent($agent)['execution']->status,
        ];
        $this->assertSame(['completed', 'completed'], $statuses);
        $third = $this->runAgent($agent);

        $this->assertNull($third['output']);
        $this->assertSame('failed', $third['execution']->status);
        $message = (string) $third['execution']->error_message;
        $this->assertStringStartsWith(ExecuteAgentAction::RUN_CAP_ERROR, $message);
        $this->assertStringContainsString('2 of 2 runs used', $message);
        $this->assertStringContainsString('2026-01-16T09:00:00', $message);
        $this->assertSame(AgentStatus::Active, $this->fresh($agent)->status);
    }

    public function test_refused_runs_do_not_raise_the_counter(): void
    {
        $this->gateway->shouldReceive('complete')->once()->andReturn($this->okResponse());
        $agent = $this->agent(['run_cap' => 1]);

        $this->runAgent($agent);
        $this->runAgent($agent);
        $this->runAgent($agent);

        $this->assertSame(1, $this->fresh($agent)->run_window_count);
    }

    public function test_a_new_window_allows_runs_again(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 09:00:00', 'UTC'));
        $this->gateway->shouldReceive('complete')->twice()->andReturn($this->okResponse());
        $agent = $this->agent(['run_cap' => 1, 'run_cap_window_hours' => 72]);
        $this->runAgent($agent);

        $this->travelTo(Carbon::parse('2026-01-18 08:59:00', 'UTC'));
        $this->assertSame('failed', $this->runAgent($agent)['execution']->status);

        $this->travelTo(Carbon::parse('2026-01-18 09:00:00', 'UTC'));
        $this->assertSame(0, $this->fresh($agent)->effectiveRunCount());
        $this->assertNull($this->fresh($agent)->runCapResetsAt());
        $this->assertSame('completed', $this->runAgent($agent)['execution']->status);
        $this->assertSame(1, $this->fresh($agent)->run_window_count);
        $this->assertSame('2026-01-21T09:00:00+00:00', $this->fresh($agent)->runCapResetsAt()?->toIso8601String());
    }

    public function test_runs_refused_by_an_earlier_guard_use_no_slot(): void
    {
        $this->gateway->shouldNotReceive('complete');
        $agent = $this->agent(['run_cap' => 1, 'status' => AgentStatus::Disabled]);

        $this->runAgent($agent);

        $this->assertSame(0, (int) $this->fresh($agent)->run_window_count);
    }

    public function test_uncapped_agent_is_not_counted(): void
    {
        $this->gateway->shouldReceive('complete')->twice()->andReturn($this->okResponse());
        $agent = $this->agent([]);

        $this->runAgent($agent);
        $this->assertSame('completed', $this->runAgent($agent)['execution']->status);

        $this->assertSame(0, (int) $this->fresh($agent)->run_window_count);
        $this->assertNull($this->fresh($agent)->run_window_started_at);
    }

    public function test_failing_notification_does_not_fail_the_run(): void
    {
        $this->gateway->shouldReceive('complete')->once()->andReturn($this->okResponse());
        $notify = Mockery::mock(NotifyAgentRunCapReached::class);
        $notify->shouldReceive('execute')->once()->andThrow(new \RuntimeException('boom'));
        $this->app->instance(NotifyAgentRunCapReached::class, $notify);

        $result = $this->runAgent($this->agent(['run_cap' => 1]));

        $this->assertSame('completed', $result['execution']->status, (string) $result['execution']->error_message);
    }

    /** @param  array<string, mixed>  $attributes */
    private function agent(array $attributes): Agent
    {
        $agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'config' => [],
        ]);
        $agent->forceFill($attributes)->save();

        return $agent;
    }

    private function fresh(Agent $agent): Agent
    {
        return Agent::withoutGlobalScopes()->findOrFail($agent->id);
    }

    private function okResponse(): AiResponseDTO
    {
        return new AiResponseDTO(
            content: 'ok',
            parsedOutput: null,
            usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
            provider: 'anthropic',
            model: 'claude-sonnet-4-5',
            latencyMs: 10,
        );
    }

    /**
     * @return array{execution: mixed, output: mixed}
     */
    private function runAgent(Agent $agent): array
    {
        return app(ExecuteAgentAction::class)->execute(
            agent: $agent,
            input: ['task' => 'hello'],
            teamId: $this->team->id,
            userId: $this->owner->id,
        );
    }
}
