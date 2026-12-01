<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Audit\Models\AuditEntry;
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

class AgentExecutionTriggeredByTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Run By Team',
            'slug' => 'run-by-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);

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
    }

    private function agent(): Agent
    {
        return Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'config' => [],
        ]);
    }

    public function test_execute_with_triggered_by_user_stores_it_on_execution(): void
    {
        $result = app(ExecuteAgentAction::class)->execute(
            agent: $this->agent(),
            input: ['task' => 'hello'],
            teamId: $this->team->id,
            userId: $this->user->id,
            triggeredByUserId: $this->user->id,
        );

        /** @var AgentExecution $execution */
        $execution = $result['execution'];
        $this->assertSame($this->user->id, $execution->fresh()?->triggered_by_user_id);

        $audit = AuditEntry::withoutGlobalScopes()
            ->where('event', 'agent.run')
            ->where('subject_id', $execution->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame($this->user->id, $audit->user_id);
        $this->assertSame(AgentExecution::class, $audit->subject_type);
    }

    public function test_execute_without_triggered_by_leaves_it_null_and_writes_no_audit(): void
    {
        $action = app(ExecuteAgentAction::class);
        $agent = $this->agent();

        // A first run with a person must not leak into the next run.
        $action->execute(
            agent: $agent,
            input: ['task' => 'first'],
            teamId: $this->team->id,
            userId: $this->user->id,
            triggeredByUserId: $this->user->id,
        );

        $result = $action->execute(
            agent: $agent,
            input: ['task' => 'second'],
            teamId: $this->team->id,
            userId: $this->user->id,
        );

        /** @var AgentExecution $execution */
        $execution = $result['execution'];
        $this->assertNull($execution->fresh()?->triggered_by_user_id);
        $this->assertFalse(
            AuditEntry::withoutGlobalScopes()
                ->where('event', 'agent.run')
                ->where('subject_id', $execution->id)
                ->exists(),
        );
    }
}
