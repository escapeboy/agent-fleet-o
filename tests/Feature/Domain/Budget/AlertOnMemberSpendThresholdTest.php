<?php

namespace Tests\Feature\Domain\Budget;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Budget\Actions\AlertOnMemberSpendThreshold;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Domain\Shared\Services\NotificationPreferencesService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AlertOnMemberSpendThresholdTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $member;

    private User $otherMember;

    private Team $team;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->owner = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->member = User::factory()->create();
        $this->otherMember = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Member Spend Warning Team',
            'slug' => 'member-spend-warning-'.uniqid(),
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
        $this->team->users()->attach($this->admin->id, ['role' => 'admin']);
        $this->team->users()->attach($this->member->id, ['role' => 'member']);
        $this->team->users()->attach($this->otherMember->id, ['role' => 'member']);
        foreach ([$this->owner, $this->admin, $this->member, $this->otherMember] as $user) {
            $user->update(['current_team_id' => $this->team->id]);
        }
        $this->actingAs($this->owner);

        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
    }

    public function test_below_threshold_sends_nothing(): void
    {
        $this->setCap($this->member, 100);
        $this->spend($this->member, 79);

        $this->assertFalse($this->alert($this->member));
        $this->assertWarningCount(0);
    }

    public function test_crossing_threshold_notifies_member_and_owners_admins_once(): void
    {
        $this->setCap($this->member, 100);
        $this->spend($this->member, 85);

        $this->assertTrue($this->alert($this->member));

        $this->assertWarningCount(1, $this->member);
        $this->assertWarningCount(1, $this->owner);
        $this->assertWarningCount(1, $this->admin);
        $this->assertWarningCount(0, $this->otherMember);

        $notification = UserNotification::withoutGlobalScopes()
            ->where('type', 'member.budget.warning')
            ->where('user_id', $this->owner->id)
            ->firstOrFail();
        $data = $notification->getAttribute('data');
        $this->assertSame($this->member->id, data_get($data, 'user_id'));
        $this->assertSame(85, data_get($data, 'spent'));
        $this->assertSame(100, data_get($data, 'cap'));
        $this->assertEquals(85.0, data_get($data, 'pct_used'));
    }

    public function test_second_call_same_month_sends_nothing(): void
    {
        $this->travelTo(Carbon::parse('2026-01-10 09:00:00', 'UTC'));
        $this->setCap($this->member, 100);
        $this->spend($this->member, 85);
        $this->assertTrue($this->alert($this->member));
        $before = $this->warningCount();

        $this->travelTo(Carbon::parse('2026-01-25 09:00:00', 'UTC'));
        $this->spend($this->member, 10);

        $this->assertFalse($this->alert($this->member));
        $this->assertSame($before, $this->warningCount());
    }

    public function test_new_month_warns_again(): void
    {
        $this->travelTo(Carbon::parse('2026-01-20 09:00:00', 'UTC'));
        $this->setCap($this->member, 100);
        $this->spend($this->member, 85);
        $this->assertTrue($this->alert($this->member));
        $this->assertWarningCount(1, $this->member);

        $this->travelTo(Carbon::parse('2026-02-03 09:00:00', 'UTC'));
        $this->spend($this->member, 85);

        $this->assertTrue($this->alert($this->member));
        $this->assertWarningCount(2, $this->member);
    }

    public function test_no_cap_never_warns(): void
    {
        $this->spend($this->member, 100000);

        $this->assertFalse($this->alert($this->member));
        $this->assertWarningCount(0);
        $this->assertNull(DB::table('team_user')
            ->where('team_id', $this->team->id)
            ->where('user_id', $this->member->id)
            ->value('budget_warned_at'));
    }

    public function test_member_who_is_owner_gets_one_notification(): void
    {
        $this->setCap($this->owner, 100);
        $this->spend($this->owner, 90);

        $this->assertTrue($this->alert($this->owner));

        $this->assertWarningCount(1, $this->owner);
        $this->assertWarningCount(1, $this->admin);
        $this->assertWarningCount(2);
    }

    public function test_notification_type_is_registered_in_preferences(): void
    {
        $this->assertArrayHasKey('member.budget.warning', NotificationPreferencesService::defaults());
        $this->assertArrayHasKey('member.budget.warning', NotificationPreferencesService::availableChannels());
    }

    private function alert(User $user): bool
    {
        return app(AlertOnMemberSpendThreshold::class)->execute($this->team->id, $user->id);
    }

    private function setCap(User $user, int $cap): void
    {
        DB::table('team_user')
            ->where('team_id', $this->team->id)
            ->where('user_id', $user->id)
            ->update(['monthly_budget_cap_credits' => $cap]);
    }

    private function spend(User $user, int $cost): void
    {
        AgentExecution::withoutGlobalScopes()->create([
            'agent_id' => $this->agent->id,
            'team_id' => $this->team->id,
            'status' => 'completed',
            'input' => [],
            'cost_credits' => $cost,
            'triggered_by_user_id' => $user->id,
        ]);
    }

    private function warningCount(?User $user = null): int
    {
        return UserNotification::withoutGlobalScopes()
            ->where('type', 'member.budget.warning')
            ->when($user !== null, fn ($q) => $q->where('user_id', $user?->id))
            ->count();
    }

    private function assertWarningCount(int $expected, ?User $user = null): void
    {
        $this->assertSame($expected, $this->warningCount($user));
    }
}
