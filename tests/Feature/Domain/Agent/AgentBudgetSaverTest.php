<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Enums\LedgerType;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Mockery;
use Tests\TestCase;

class AgentBudgetSaverTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    /** @var list<AiRequestDTO> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Budget Saver Team',
            'slug' => 'budget-saver-'.uniqid(),
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
    }

    private function makeAgent(array $attributes = []): Agent
    {
        return Agent::factory()->create(array_merge([
            'team_id' => $this->team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'config' => [],
            'budget_cap_credits' => 100,
            'budget_spent_credits' => 0,
            'budget_period' => null,
            'budget_saver_provider' => 'anthropic',
            'budget_saver_model' => 'claude-haiku-4-5',
        ], $attributes));
    }

    public function test_saver_inactive_below_default_threshold_and_active_at_it(): void
    {
        $agent = $this->makeAgent(['budget_spent_credits' => 79]);
        $this->assertSame(80, $agent->budgetSaverThresholdPct());
        $this->assertFalse($agent->isBudgetSaverActive());

        $agent = $this->makeAgent(['budget_spent_credits' => 80]);
        $this->assertTrue($agent->isBudgetSaverActive());
        $this->assertSame(['provider' => 'anthropic', 'model' => 'claude-haiku-4-5'], $agent->budgetSaverPair());

        $agent = $this->makeAgent(['budget_spent_credits' => 95]);
        $this->assertTrue($agent->isBudgetSaverActive());
    }

    public function test_custom_threshold_is_honoured(): void
    {
        $agent = $this->makeAgent(['budget_spent_credits' => 49, 'budget_saver_threshold_pct' => 50]);
        $this->assertSame(50, $agent->budgetSaverThresholdPct());
        $this->assertFalse($agent->isBudgetSaverActive());

        $agent = $this->makeAgent(['budget_spent_credits' => 50, 'budget_saver_threshold_pct' => 50]);
        $this->assertTrue($agent->isBudgetSaverActive());

        $agent = $this->makeAgent(['budget_spent_credits' => 85, 'budget_saver_threshold_pct' => 90]);
        $this->assertFalse($agent->isBudgetSaverActive());
    }

    public function test_saver_inactive_without_cap_or_incomplete_pair(): void
    {
        $this->assertFalse($this->makeAgent(['budget_cap_credits' => null, 'budget_spent_credits' => 500])->isBudgetSaverActive());
        $this->assertFalse($this->makeAgent(['budget_cap_credits' => 0, 'budget_spent_credits' => 500])->isBudgetSaverActive());
        $this->assertFalse($this->makeAgent(['budget_spent_credits' => 90, 'budget_saver_provider' => null])->isBudgetSaverActive());
        $this->assertFalse($this->makeAgent(['budget_spent_credits' => 90, 'budget_saver_model' => null])->isBudgetSaverActive());
        $this->assertNull($this->makeAgent(['budget_saver_model' => null])->budgetSaverPair());
    }

    public function test_saver_turns_off_when_monthly_period_rolls_over(): void
    {
        $this->travelTo(Carbon::parse('2026-01-20 12:00:00', 'UTC'));
        $agent = $this->makeAgent([
            'budget_period' => 'monthly',
            'budget_spent_credits' => 90,
            'budget_period_started_at' => Carbon::parse('2026-01-01 00:00:00', 'UTC'),
        ]);
        $this->assertTrue($agent->isBudgetSaverActive());

        $this->travelTo(Carbon::parse('2026-02-01 00:00:01', 'UTC'));
        $this->assertFalse($agent->fresh()->isBudgetSaverActive());
    }

    public function test_execute_uses_saver_pair_only_past_threshold_and_until_period_rolls_over(): void
    {
        $this->fakeGateway();

        $this->travelTo(Carbon::parse('2026-01-20 12:00:00', 'UTC'));
        $agent = $this->makeAgent([
            'budget_period' => 'monthly',
            'budget_spent_credits' => 50,
            'budget_period_started_at' => Carbon::parse('2026-01-01 00:00:00', 'UTC'),
        ]);

        $this->runAgent($agent);
        $this->assertLastRequest('anthropic', 'claude-sonnet-4-5');

        $agent->forceFill(['budget_spent_credits' => 85])->save();
        $this->runAgent($agent->fresh());
        $this->assertLastRequest('anthropic', 'claude-haiku-4-5');

        $this->travelTo(Carbon::parse('2026-02-02 12:00:00', 'UTC'));
        $this->runAgent($agent->fresh());
        $this->assertLastRequest('anthropic', 'claude-sonnet-4-5');
        $this->assertCount(3, $this->requests);
    }

    public function test_run_at_cap_is_still_refused_with_saver_configured(): void
    {
        $this->fakeGateway();

        $agent = $this->makeAgent(['budget_spent_credits' => 100]);
        $this->assertTrue($agent->isBudgetSaverActive());

        $result = $this->runAgent($agent);

        $this->assertSame('failed', $result['execution']->status);
        $this->assertSame('Agent budget cap reached', $result['execution']->error_message);
        $this->assertCount(0, $this->requests);
    }

    private function assertLastRequest(string $provider, string $model): void
    {
        $this->assertNotEmpty($this->requests, 'The gateway received no request.');
        $last = $this->requests[array_key_last($this->requests)];
        $this->assertSame($provider, $last->provider);
        $this->assertSame($model, $last->model);
    }

    private function fakeGateway(): void
    {
        Config::set('services.platform_api_keys.anthropic', 'sk-ant-test');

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

        $capture = function (AiRequestDTO $request) use ($response): AiResponseDTO {
            // Only the agent's own run request; internal helper calls are ignored.
            if (in_array($request->purpose, ['agent.workflow_step', 'agent.execute_with_tools'], true)) {
                $this->requests[] = $request;
            }

            return $response;
        };

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')->andReturnUsing($capture)->byDefault();
        $gateway->shouldReceive('stream')->andReturnUsing($capture)->byDefault();
        $gateway->shouldReceive('estimateCost')->andReturn(0)->byDefault();
        $this->app->instance(AiGatewayInterface::class, $gateway);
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
            userId: $this->user->id,
        );
    }
}
