<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Jobs\ExecuteAgentHeartbeatJob;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Budget\Enums\LedgerType;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ExecuteAgentHeartbeatJobTriggeredByTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Heartbeat Run By Team',
            'slug' => 'heartbeat-run-by-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);

        CreditLedger::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'type' => LedgerType::Purchase,
            'amount' => 100000,
            'balance_after' => 100000,
            'description' => 'Test credit',
        ]);

        $response = new AiResponseDTO(
            content: 'ok',
            parsedOutput: null,
            usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
            provider: 'anthropic',
            model: 'claude-sonnet-4-5',
            latencyMs: 10,
        );
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')->andReturn($response)->byDefault();
        $gateway->shouldReceive('stream')->andReturn($response)->byDefault();
        $gateway->shouldReceive('estimateCost')->andReturn(0)->byDefault();
        $this->app->instance(AiGatewayInterface::class, $gateway);

        $this->agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'config' => [],
        ]);
    }

    private function latestExecution(): ?AgentExecution
    {
        return AgentExecution::withoutGlobalScopes()
            ->where('agent_id', $this->agent->id)
            ->latest()
            ->first();
    }

    public function test_scheduled_heartbeat_has_null_triggered_by(): void
    {
        $job = new ExecuteAgentHeartbeatJob($this->agent->id, $this->team->id, 'Scheduled check-in');
        $job->handle(app(ExecuteAgentAction::class));

        $execution = $this->latestExecution();
        $this->assertNotNull($execution);
        $this->assertNull($execution->triggered_by_user_id);
    }

    public function test_degraded_agent_heartbeat_is_skipped(): void
    {
        $this->agent->update(['status' => AgentStatus::Degraded]);

        $job = new ExecuteAgentHeartbeatJob($this->agent->id, $this->team->id, 'Manual check-in', $this->user->id);
        $job->handle(app(ExecuteAgentAction::class));

        $this->assertNull($this->latestExecution());
    }

    public function test_manual_heartbeat_stores_triggering_user(): void
    {
        $job = new ExecuteAgentHeartbeatJob($this->agent->id, $this->team->id, 'Manual check-in', $this->user->id);
        $job->handle(app(ExecuteAgentAction::class));

        $execution = $this->latestExecution();
        $this->assertNotNull($execution);
        $this->assertSame($this->user->id, $execution->triggered_by_user_id);
    }
}
