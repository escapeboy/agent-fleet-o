<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Agent\Models\Agent;
use Laravel\Sanctum\Sanctum;

class AgentBudgetCapPermissionTest extends ApiTestCase
{
    private function cappedAgent(): Agent
    {
        return Agent::factory()->create([
            'team_id' => $this->team->id,
            'budget_cap_credits' => 500,
        ]);
    }

    private function capOf(Agent $agent): ?int
    {
        return Agent::withoutGlobalScopes()->findOrFail($agent->id)->budget_cap_credits;
    }

    public function test_member_cannot_clear_or_change_cap(): void
    {
        $agent = $this->cappedAgent();
        Sanctum::actingAs($this->createTeamMember('member'), ['*']);

        $this->putJson("/api/v1/agents/{$agent->id}", ['budget_cap_credits' => null])->assertStatus(403);
        $this->putJson("/api/v1/agents/{$agent->id}", ['budget_cap_credits' => 999999])->assertStatus(403);

        $this->assertSame(500, $this->capOf($agent));
    }

    public function test_member_can_update_name_and_resend_same_cap(): void
    {
        $agent = $this->cappedAgent();
        Sanctum::actingAs($this->createTeamMember('member'), ['*']);

        $this->putJson("/api/v1/agents/{$agent->id}", ['name' => 'Renamed'])->assertOk();
        $this->putJson("/api/v1/agents/{$agent->id}", ['name' => 'Renamed again', 'budget_cap_credits' => 500])->assertOk();

        $this->assertSame(500, $this->capOf($agent));
    }

    public function test_admin_can_change_cap(): void
    {
        $agent = $this->cappedAgent();
        Sanctum::actingAs($this->createTeamMember('admin'), ['*']);

        $this->putJson("/api/v1/agents/{$agent->id}", ['budget_cap_credits' => 750])->assertOk();

        $this->assertSame(750, $this->capOf($agent));
    }
}
