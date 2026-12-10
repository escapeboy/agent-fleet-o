<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Budget\Actions\AlertOnMemberSpendThreshold;
use App\Domain\Budget\Enums\LedgerType;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class ExecuteAgentMemberSpendCapTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $member;

    private Team $team;

    private Agent $agent;

    /** @var MockInterface&AiGatewayInterface */
    private MockInterface $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Member Spend Cap Team',
            'slug' => 'member-spend-cap-'.uniqid(),
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);
        $this->owner->update(['current_team_id' => $this->team->id]);
        $this->member->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
        $this->team->users()->attach($this->member->id, ['role' => 'member']);
        $this->actingAs($this->member);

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
        $gateway->shouldReceive('stream')->andReturn($this->okResponse())->byDefault();
        $gateway->shouldReceive('estimateCost')->andReturn(0)->byDefault();
        $this->gateway = $gateway;
        $this->app->instance(AiGatewayInterface::class, $gateway);

        $this->agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'config' => [],
        ]);
    }

    public function test_run_started_by_member_over_cap_is_refused(): void
    {
        $this->gateway->shouldNotReceive('complete');
        $this->setCap(100);
        $this->priorSpend(60);
        $this->priorSpend(40);

        $result = $this->runAgent($this->member->id);

        $this->assertNull($result['output']);
        $this->assertSame('failed', $result['execution']->status);
        $message = (string) $result['execution']->error_message;
        $this->assertStringStartsWith(ExecuteAgentAction::MEMBER_SPEND_CAP_ERROR, $message);
        $this->assertStringContainsString('100 of 100 credits used', $message);
        $this->assertSame($this->member->id, $result['execution']->triggered_by_user_id);
    }

    public function test_run_under_cap_proceeds(): void
    {
        $this->gateway->shouldReceive('complete')->andReturn($this->okResponse());
        $this->setCap(100);
        $this->priorSpend(99);

        $result = $this->runAgent($this->member->id);

        $this->assertSame('completed', $result['execution']->status, (string) $result['execution']->error_message);
    }

    public function test_run_without_recorded_starter_is_not_checked(): void
    {
        $this->gateway->shouldReceive('complete')->andReturn($this->okResponse());
        $this->setCap(100);
        $this->priorSpend(500);

        $result = $this->runAgent(null);

        $this->assertSame('completed', $result['execution']->status, (string) $result['execution']->error_message);
    }

    public function test_member_without_cap_is_not_refused(): void
    {
        $this->gateway->shouldReceive('complete')->andReturn($this->okResponse());
        $this->priorSpend(500);

        $result = $this->runAgent($this->member->id);

        $this->assertSame('completed', $result['execution']->status, (string) $result['execution']->error_message);
    }

    public function test_run_crossing_threshold_warns_member(): void
    {
        Queue::fake();
        $this->gateway->shouldReceive('complete')->andReturn($this->okResponse());
        $this->setCap(100);
        $this->priorSpend(85);

        $result = $this->runAgent($this->member->id);

        $this->assertSame('completed', $result['execution']->status, (string) $result['execution']->error_message);
        $this->assertSame(1, UserNotification::withoutGlobalScopes()
            ->where('type', 'member.budget.warning')
            ->where('user_id', $this->member->id)
            ->count());
    }

    public function test_run_without_recorded_starter_sends_no_member_warning(): void
    {
        Queue::fake();
        $this->gateway->shouldReceive('complete')->andReturn($this->okResponse());
        $this->setCap(100);
        $this->priorSpend(90);

        $result = $this->runAgent(null);

        $this->assertSame('completed', $result['execution']->status, (string) $result['execution']->error_message);
        $this->assertSame(0, UserNotification::withoutGlobalScopes()
            ->where('type', 'member.budget.warning')
            ->count());
    }

    public function test_failing_alert_does_not_fail_run(): void
    {
        $this->gateway->shouldReceive('complete')->andReturn($this->okResponse());
        $this->setCap(100);
        $this->priorSpend(85);

        $alert = Mockery::mock(AlertOnMemberSpendThreshold::class);
        $alert->shouldReceive('execute')->once()->andThrow(new \RuntimeException('boom'));
        $this->app->instance(AlertOnMemberSpendThreshold::class, $alert);

        $result = $this->runAgent($this->member->id);

        $this->assertSame('completed', $result['execution']->status, (string) $result['execution']->error_message);
    }

    private function setCap(int $cap): void
    {
        DB::table('team_user')
            ->where('team_id', $this->team->id)
            ->where('user_id', $this->member->id)
            ->update(['monthly_budget_cap_credits' => $cap]);
    }

    private function priorSpend(int $cost): void
    {
        AgentExecution::withoutGlobalScopes()->create([
            'agent_id' => $this->agent->id,
            'team_id' => $this->team->id,
            'status' => 'completed',
            'input' => [],
            'cost_credits' => $cost,
            'triggered_by_user_id' => $this->member->id,
        ]);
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
    private function runAgent(?string $triggeredBy): array
    {
        return app(ExecuteAgentAction::class)->execute(
            agent: $this->agent,
            input: ['task' => 'hello'],
            teamId: $this->team->id,
            userId: $this->owner->id,
            triggeredByUserId: $triggeredBy,
        );
    }
}
