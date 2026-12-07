<?php

namespace Tests\Feature\Domain\Budget;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Domain\Shared\Services\NotificationPreferencesService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AlertOnAgentBudgetThresholdTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Budget Warning Team',
            'slug' => 'budget-warning-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeAgent(array $attributes): Agent
    {
        return Agent::factory()->create(array_merge([
            'team_id' => $this->team->id,
            'owner_user_id' => $this->user->id,
            'budget_cap_credits' => 100,
            'budget_spent_credits' => 0,
        ], $attributes));
    }

    private function assertBudgetWarningCount(int $expected, ?string $userId = null): void
    {
        $count = UserNotification::withoutGlobalScopes()
            ->where('type', 'agent.budget.warning')
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->count();

        $this->assertSame($expected, $count);
    }

    public function test_crossing_threshold_notifies_owner_once(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 09:00:00', 'UTC'));
        $agent = $this->makeAgent([
            'budget_period' => 'daily',
            'budget_spent_credits' => 70,
            'budget_period_started_at' => Carbon::parse('2026-01-15 00:00:00', 'UTC'),
        ]);

        $agent->recordBudgetSpend(15);

        $this->assertBudgetWarningCount(1);
        $notification = UserNotification::withoutGlobalScopes()->where('type', 'agent.budget.warning')->firstOrFail();
        $this->assertSame($this->user->id, $notification->getAttribute('user_id'));
        $this->assertSame($agent->id, data_get($notification->getAttribute('data'), 'agent_id'));
    }

    public function test_second_spend_in_same_period_does_not_notify_again(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 09:00:00', 'UTC'));
        $agent = $this->makeAgent([
            'budget_period' => 'daily',
            'budget_spent_credits' => 70,
            'budget_period_started_at' => Carbon::parse('2026-01-15 00:00:00', 'UTC'),
        ]);

        $agent->recordBudgetSpend(15);
        $this->travelTo(Carbon::parse('2026-01-15 20:00:00', 'UTC'));
        $agent->recordBudgetSpend(10);

        $this->assertBudgetWarningCount(1);
    }

    public function test_daily_period_warns_again_next_day(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 09:00:00', 'UTC'));
        $agent = $this->makeAgent([
            'budget_period' => 'daily',
            'budget_spent_credits' => 70,
            'budget_period_started_at' => Carbon::parse('2026-01-15 00:00:00', 'UTC'),
        ]);
        $agent->recordBudgetSpend(15);

        $this->travelTo(Carbon::parse('2026-01-16 08:00:00', 'UTC'));
        $agent->recordBudgetSpend(50);
        $this->assertBudgetWarningCount(1);
        $agent->recordBudgetSpend(35);

        $this->assertBudgetWarningCount(2);
    }

    public function test_monthly_period_warns_again_next_month(): void
    {
        $this->travelTo(Carbon::parse('2026-01-20 09:00:00', 'UTC'));
        $agent = $this->makeAgent(['budget_period' => 'monthly']);
        $agent->recordBudgetSpend(90);
        $this->assertBudgetWarningCount(1);

        $this->travelTo(Carbon::parse('2026-01-31 09:00:00', 'UTC'));
        $agent->recordBudgetSpend(5);
        $this->assertBudgetWarningCount(1);

        $this->travelTo(Carbon::parse('2026-02-01 09:00:00', 'UTC'));
        $agent->recordBudgetSpend(85);

        $this->assertBudgetWarningCount(2);
    }

    public function test_uncapped_agent_never_notifies(): void
    {
        $agent = $this->makeAgent(['budget_cap_credits' => null, 'budget_period' => 'daily']);

        $agent->recordBudgetSpend(100000);

        $this->assertBudgetWarningCount(0);
    }

    public function test_spend_under_threshold_does_not_notify(): void
    {
        $agent = $this->makeAgent(['budget_period' => 'daily']);

        $agent->recordBudgetSpend(50);

        $this->assertBudgetWarningCount(0);
    }

    public function test_agent_without_owner_notifies_team_owners_and_admins(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $this->team->users()->attach($admin, ['role' => 'admin']);
        $this->team->users()->attach($member, ['role' => 'member']);

        $agent = $this->makeAgent(['owner_user_id' => null, 'budget_period' => 'daily']);
        $agent->recordBudgetSpend(90);

        $this->assertBudgetWarningCount(1, $this->user->id);
        $this->assertBudgetWarningCount(1, $admin->id);
        $this->assertBudgetWarningCount(0, $member->id);
    }

    public function test_lifetime_cap_warns_only_once(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 09:00:00', 'UTC'));
        $agent = $this->makeAgent(['budget_period' => null, 'budget_cap_credits' => 1000]);
        $agent->recordBudgetSpend(850);
        $this->assertBudgetWarningCount(1);

        $this->travelTo(Carbon::parse('2026-06-15 09:00:00', 'UTC'));
        $agent->recordBudgetSpend(50);

        $this->assertBudgetWarningCount(1);
    }

    public function test_notification_type_is_registered_in_preferences(): void
    {
        $this->assertArrayHasKey('agent.budget.warning', NotificationPreferencesService::defaults());
        $this->assertArrayHasKey('agent.budget.warning', NotificationPreferencesService::availableChannels());
    }
}
