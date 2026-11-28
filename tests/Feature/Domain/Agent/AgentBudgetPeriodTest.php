<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Enums\LedgerType;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

class AgentBudgetPeriodTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Budget Period Exec Team',
            'slug' => 'budget-period-exec',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
    }

    private function makeAgent(array $attributes): Agent
    {
        return Agent::factory()->create(array_merge([
            'team_id' => $this->team->id,
            'budget_cap_credits' => 100,
            'budget_spent_credits' => 100,
        ], $attributes));
    }

    public function test_lifetime_cap_never_resets(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 12:00:00', 'UTC'));
        $agent = $this->makeAgent(['budget_period' => null]);

        $this->assertFalse($agent->hasBudgetRemaining());
        $this->assertSame(0, $agent->budgetRemainingCredits());
        $this->assertNull($agent->resetsAt());

        $this->travelTo(Carbon::parse('2026-02-24 12:00:00', 'UTC'));
        $agent = $agent->fresh();

        $this->assertFalse($agent->hasBudgetRemaining());
        $this->assertSame(0, $agent->budgetRemainingCredits());
        $this->assertNull($agent->resetsAt());
    }

    public function test_daily_cap_resets_at_next_utc_day(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 18:30:00', 'UTC'));
        $agent = $this->makeAgent([
            'budget_period' => 'daily',
            'budget_period_started_at' => Carbon::parse('2026-01-15 00:00:00', 'UTC'),
        ]);

        $this->assertFalse($agent->hasBudgetRemaining());
        $this->assertTrue($agent->resetsAt()->equalTo(Carbon::parse('2026-01-16 00:00:00', 'UTC')));

        $this->travelTo(Carbon::parse('2026-01-16 00:00:01', 'UTC'));
        $agent = $agent->fresh();

        $this->assertTrue($agent->hasBudgetRemaining());
        $this->assertSame(100, $agent->budgetRemainingCredits());
        $this->assertTrue($agent->resetsAt()->equalTo(Carbon::parse('2026-01-17 00:00:00', 'UTC')));
    }

    public function test_monthly_cap_resets_at_utc_month_start(): void
    {
        $this->travelTo(Carbon::parse('2026-01-31 10:00:00', 'UTC'));
        $agent = $this->makeAgent(['budget_period' => 'monthly', 'budget_spent_credits' => 0]);
        $agent->recordBudgetSpend(100);

        $this->travelTo(Carbon::parse('2026-01-31 23:59:00', 'UTC'));
        $agent = $agent->fresh();
        $this->assertFalse($agent->hasBudgetRemaining());
        $this->assertTrue($agent->resetsAt()->equalTo(Carbon::parse('2026-02-01 00:00:00', 'UTC')));

        $this->travelTo(Carbon::parse('2026-02-01 00:00:00', 'UTC'));
        $agent = $agent->fresh();
        $this->assertTrue($agent->hasBudgetRemaining());
        $this->assertTrue($agent->resetsAt()->equalTo(Carbon::parse('2026-03-01 00:00:00', 'UTC')));
    }

    public function test_record_budget_spend_accumulates_and_resets_per_period(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 09:00:00', 'UTC'));
        $agent = $this->makeAgent([
            'budget_period' => 'daily',
            'budget_spent_credits' => 10,
            'budget_period_started_at' => Carbon::parse('2026-01-15 00:00:00', 'UTC'),
        ]);

        $agent->recordBudgetSpend(5);
        $this->assertSame(15, $agent->fresh()->budget_spent_credits);
        $this->assertSame(15, $agent->budget_spent_credits);

        $this->travelTo(Carbon::parse('2026-01-17 08:00:00', 'UTC'));
        $agent->recordBudgetSpend(7);
        $fresh = $agent->fresh();
        $this->assertSame(7, $fresh->budget_spent_credits);
        $this->assertTrue($fresh->budget_period_started_at->equalTo(Carbon::parse('2026-01-17 00:00:00', 'UTC')));

        $lifetime = $this->makeAgent(['budget_period' => null, 'budget_spent_credits' => 40]);
        $lifetime->recordBudgetSpend(3);
        $this->travelTo(Carbon::parse('2026-03-01 08:00:00', 'UTC'));
        $lifetime->recordBudgetSpend(3);
        $fresh = $lifetime->fresh();
        $this->assertSame(46, $fresh->budget_spent_credits);
        $this->assertNull($fresh->budget_period_started_at);
    }

    public function test_execute_agent_respects_daily_budget_reset(): void
    {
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

        $this->travelTo(Carbon::parse('2026-01-15 12:00:00', 'UTC'));
        $agent = $this->makeAgent([
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'config' => [],
            'budget_period' => 'daily',
            'budget_period_started_at' => Carbon::parse('2026-01-15 00:00:00', 'UTC'),
        ]);

        $result = $this->runAgent($agent);
        $this->assertSame('failed', $result['execution']->status);
        $this->assertSame('Agent budget cap reached', $result['execution']->error_message);

        $this->travelTo(Carbon::parse('2026-01-16 12:00:00', 'UTC'));
        $result = $this->runAgent($agent->fresh());
        $this->assertNotSame('Agent budget cap reached', $result['execution']->error_message ?? '');
    }

    private function runAgent(Agent $agent): array
    {
        return app(ExecuteAgentAction::class)->execute(
            agent: $agent,
            input: ['task' => 'hello'],
            teamId: $this->team->id,
            userId: $this->user->id,
        );
    }
}
