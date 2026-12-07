<?php

namespace Tests\Feature\Domain\Assistant;

use App\Domain\Agent\Models\Agent;
use App\Domain\Assistant\Tools\Mutations\AgentMutationTools;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpdateAgentBudgetPermissionTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $admin;

    private User $member;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->member = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Assistant Budget Team',
            'slug' => 'assistant-budget-'.uniqid(),
            'owner_id' => $owner->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($owner->id, ['role' => 'owner']);
        $this->team->users()->attach($this->admin->id, ['role' => 'admin']);
        $this->team->users()->attach($this->member->id, ['role' => 'member']);
        foreach ([$owner, $this->admin, $this->member] as $user) {
            $user->update(['current_team_id' => $this->team->id]);
        }

        $this->agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'budget_cap_credits' => 500,
        ]);
    }

    public function test_member_cannot_clear_cap(): void
    {
        $this->actingAs($this->member);

        $result = json_decode((string) AgentMutationTools::updateAgent()->handle(agent_id: $this->agent->id, budget_cap_credits: 0), true);

        $this->assertArrayHasKey('error', $result);
        $this->assertSame(500, $this->capOf());
    }

    public function test_admin_can_clear_cap(): void
    {
        $this->actingAs($this->admin);

        $result = json_decode((string) AgentMutationTools::updateAgent()->handle(agent_id: $this->agent->id, budget_cap_credits: 0), true);

        $this->assertTrue($result['success'] ?? false, json_encode($result) ?: '');
        $this->assertNull($this->capOf());
    }

    public function test_member_can_change_role(): void
    {
        $this->actingAs($this->member);

        $result = json_decode((string) AgentMutationTools::updateAgent()->handle(agent_id: $this->agent->id, role: 'New role'), true);

        $this->assertTrue($result['success'] ?? false, json_encode($result) ?: '');
        $this->assertSame('New role', Agent::withoutGlobalScopes()->findOrFail($this->agent->id)->role);
    }

    private function capOf(): ?int
    {
        return Agent::withoutGlobalScopes()->findOrFail($this->agent->id)->budget_cap_credits;
    }
}
