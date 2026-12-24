<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Agent\Models\Agent;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

class AgentRunCapApiTest extends ApiTestCase
{
    public function test_admin_can_set_and_clear_the_cap(): void
    {
        $agent = $this->agent();
        Sanctum::actingAs($this->createTeamMember('admin'), ['*']);

        $this->putJson("/api/v1/agents/{$agent->id}", ['run_cap' => 10, 'run_cap_window_hours' => 168])
            ->assertOk()
            ->assertJsonPath('data.run_cap', 10)
            ->assertJsonPath('data.run_cap_window_hours', 168);

        $this->putJson("/api/v1/agents/{$agent->id}", ['run_cap' => null])
            ->assertOk()
            ->assertJsonPath('data.run_cap', null);

        $this->assertNull($this->fresh($agent)->run_cap);
    }

    public function test_member_cannot_change_the_cap_or_window_but_can_resend_them(): void
    {
        $agent = $this->agent(['run_cap' => 5]);
        Sanctum::actingAs($this->createTeamMember('member'), ['*']);

        $this->putJson("/api/v1/agents/{$agent->id}", ['run_cap' => null])->assertStatus(403);
        $this->putJson("/api/v1/agents/{$agent->id}", ['run_cap' => 500])->assertStatus(403);
        $this->putJson("/api/v1/agents/{$agent->id}", ['run_cap_window_hours' => 168])->assertStatus(403);
        $this->putJson("/api/v1/agents/{$agent->id}", ['name' => 'Renamed', 'run_cap' => 5, 'run_cap_window_hours' => 24])->assertOk();

        $this->assertSame(5, $this->fresh($agent)->run_cap);
        $this->assertSame(24, $this->fresh($agent)->runCapWindowHours());
    }

    public function test_invalid_window_and_cap_are_rejected(): void
    {
        $agent = $this->agent();
        $this->actingAsApiUser();

        $this->putJson("/api/v1/agents/{$agent->id}", ['run_cap_window_hours' => 48])
            ->assertStatus(422)->assertJsonValidationErrors('run_cap_window_hours');
        $this->putJson("/api/v1/agents/{$agent->id}", ['run_cap' => 0])
            ->assertStatus(422)->assertJsonValidationErrors('run_cap');
    }

    public function test_response_contains_the_cap_window_count_and_reset_time(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 09:00:00', 'UTC'));
        $agent = $this->agent(['run_cap' => 5, 'run_window_count' => 3, 'run_window_started_at' => now()]);
        $this->actingAsApiUser();

        $this->getJson("/api/v1/agents/{$agent->id}")
            ->assertOk()
            ->assertJsonPath('data.run_cap', 5)
            ->assertJsonPath('data.run_cap_window_hours', 24)
            ->assertJsonPath('data.run_count', 3)
            ->assertJsonPath('data.run_cap_resets_at', Carbon::parse('2026-01-16 09:00:00', 'UTC')->toISOString());
    }

    /** @param  array<string, mixed>  $attributes */
    private function agent(array $attributes = []): Agent
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $agent->forceFill($attributes)->save();

        return $agent;
    }

    private function fresh(Agent $agent): Agent
    {
        return Agent::withoutGlobalScopes()->findOrFail($agent->id);
    }
}
