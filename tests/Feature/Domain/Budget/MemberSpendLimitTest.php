<?php

namespace Tests\Feature\Domain\Budget;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Budget\Services\MemberSpendLimit;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MemberSpendLimitTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Team $otherTeam;

    private User $owner;

    private User $member;

    private User $otherMember;

    private Agent $agent;

    private Agent $otherAgent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        $this->otherMember = User::factory()->create();

        $this->team = Team::create([
            'name' => 'Member Cap Team',
            'slug' => 'member-cap-'.uniqid(),
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
        $this->team->users()->attach($this->member->id, ['role' => 'member']);
        $this->team->users()->attach($this->otherMember->id, ['role' => 'member']);

        $this->otherTeam = Team::create([
            'name' => 'Other Team',
            'slug' => 'other-team-'.uniqid(),
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);
        $this->otherTeam->users()->attach($this->member->id, ['role' => 'member']);

        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->otherAgent = Agent::factory()->create(['team_id' => $this->otherTeam->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_month_to_date_spend_counts_only_this_month_this_member_this_team(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-30 23:00:00', 'UTC'));
        $this->execution($this->agent, $this->member, 500); // last month

        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->execution($this->agent, $this->member, 30);
        $this->execution($this->agent, $this->member, 12);
        $this->execution($this->agent, $this->otherMember, 70);
        $this->execution($this->otherAgent, $this->member, 90);
        $this->execution($this->agent, null, 40);

        $limits = new MemberSpendLimit;

        $this->assertSame(42, $limits->monthToDateSpend($this->team->id, $this->member->id));
        $this->assertSame(70, $limits->monthToDateSpend($this->team->id, $this->otherMember->id));
        $this->assertSame(90, $limits->monthToDateSpend($this->otherTeam->id, $this->member->id));
    }

    public function test_cap_set_read_clear_and_check(): void
    {
        $limits = new MemberSpendLimit;

        $this->assertNull($limits->capFor($this->team->id, $this->member->id));
        $this->assertNull($limits->check($this->team->id, $this->member->id));

        $limits->setCap($this->team->id, $this->member->id, 50);
        $this->assertSame(50, $limits->capFor($this->team->id, $this->member->id));
        // The cap is per team: the same user in another team has none.
        $this->assertNull($limits->capFor($this->otherTeam->id, $this->member->id));

        $this->execution($this->agent, $this->member, 49);
        $this->assertNull($limits->check($this->team->id, $this->member->id));

        $this->execution($this->agent, $this->member, 1);
        $message = $limits->check($this->team->id, $this->member->id);
        $this->assertNotNull($message);
        $this->assertStringStartsWith(MemberSpendLimit::ERROR_PREFIX, $message);
        $this->assertStringContainsString('50 of 50 credits used', $message);

        $limits->setCap($this->team->id, $this->member->id, 0);
        $this->assertNull($limits->capFor($this->team->id, $this->member->id));
        $this->assertNull($limits->check($this->team->id, $this->member->id));
    }

    private function execution(Agent $agent, ?User $by, int $cost): void
    {
        $execution = AgentExecution::withoutGlobalScopes()->create([
            'agent_id' => $agent->id,
            'team_id' => $agent->team_id,
            'status' => 'completed',
            'input' => [],
            'cost_credits' => $cost,
            'triggered_by_user_id' => $by?->id,
        ]);
        $execution->forceFill(['created_at' => now()])->save();
    }
}
