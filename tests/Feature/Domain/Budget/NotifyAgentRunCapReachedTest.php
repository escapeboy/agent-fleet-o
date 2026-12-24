<?php

namespace Tests\Feature\Domain\Budget;

use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Actions\NotifyAgentRunCapReached;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Domain\Shared\Services\NotificationPreferencesService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class NotifyAgentRunCapReachedTest extends TestCase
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
            'name' => 'Run Cap Notice Team',
            'slug' => 'run-cap-notice-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
    }

    public function test_the_last_slot_notifies_the_owner_once_per_window(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 09:00:00', 'UTC'));
        $agent = $this->makeAgent(2);

        $this->claim($agent);
        $this->assertNoticeCount(0);
        $this->claim($agent);
        $this->assertNoticeCount(1, $this->user->id);
        $this->claim($agent);
        $this->claim($agent);
        $this->assertNoticeCount(1);

        $notification = UserNotification::withoutGlobalScopes()->where('type', 'agent.run_cap.reached')->firstOrFail();
        $data = $notification->getAttribute('data');
        $this->assertSame($agent->id, data_get($data, 'agent_id'));
        $this->assertSame(2, data_get($data, 'runs_used'));
        $this->assertSame(2, data_get($data, 'cap'));
        $this->assertSame(24, data_get($data, 'window_hours'));
        $this->assertSame('/agents/'.$agent->id, data_get($data, 'url'));

        $this->travelTo(Carbon::parse('2026-01-16 09:00:00', 'UTC'));
        $this->claim($agent);
        $this->claim($agent);
        $this->assertNoticeCount(2);
    }

    public function test_lowering_the_cap_below_the_count_notifies_on_the_next_refusal(): void
    {
        $agent = $this->makeAgent(5);
        $this->claim($agent);
        $this->claim($agent);

        $agent->update(['run_cap' => 1]);
        $this->assertFalse($this->claim($agent));
        $this->assertFalse($this->claim($agent));

        $this->assertNoticeCount(1);
    }

    public function test_a_raised_cap_can_notify_again(): void
    {
        $agent = $this->makeAgent(1);
        $this->claim($agent);
        $this->assertNoticeCount(1);

        $agent->update(['run_cap' => 3]);
        $this->claim($agent);
        $this->claim($agent);

        $this->assertNoticeCount(2);
    }

    public function test_agent_without_owner_notifies_team_owners_and_admins(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $this->team->users()->attach($admin, ['role' => 'admin']);
        $this->team->users()->attach($member, ['role' => 'member']);
        $agent = $this->makeAgent(1, null);

        $this->claim($agent);

        $this->assertNoticeCount(1, $this->user->id);
        $this->assertNoticeCount(1, $admin->id);
        $this->assertNoticeCount(0, $member->id);
    }

    public function test_notification_type_is_registered_in_preferences(): void
    {
        $this->assertSame(['in_app', 'mail', 'push'], NotificationPreferencesService::defaults()['agent.run_cap.reached'] ?? null);
        $this->assertSame(['in_app', 'mail', 'push'], NotificationPreferencesService::availableChannels()['agent.run_cap.reached'] ?? null);
    }

    private function makeAgent(int $cap, ?string $ownerId = 'default'): Agent
    {
        $agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'owner_user_id' => $ownerId === 'default' ? $this->user->id : $ownerId,
        ]);
        $agent->update(['run_cap' => $cap]);

        return $agent;
    }

    private function claim(Agent $agent): bool
    {
        $claim = $agent->claimRun();
        if ($claim['notify']) {
            app(NotifyAgentRunCapReached::class)->execute($agent);
        }

        return $claim['allowed'];
    }

    private function assertNoticeCount(int $expected, ?string $userId = null): void
    {
        $count = UserNotification::withoutGlobalScopes()
            ->where('type', 'agent.run_cap.reached')
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->count();

        $this->assertSame($expected, $count);
    }
}
