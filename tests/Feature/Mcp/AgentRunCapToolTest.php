<?php

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Agent\AgentGetTool;
use App\Mcp\Tools\Agent\AgentUpdateTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Tests\TestCase;

class AgentRunCapToolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Run Cap Tool Team',
            'slug' => 'run-cap-tool-'.uniqid(),
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
        $this->team->users()->attach($this->member->id, ['role' => 'member']);
        foreach ([$this->owner, $this->member] as $user) {
            $user->update(['current_team_id' => $this->team->id]);
        }
        app()->instance('mcp.team_id', $this->team->id);
    }

    public function test_update_sets_and_clears_the_cap(): void
    {
        $agent = $this->agent();
        $this->actingAs($this->owner);

        $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'run_cap' => 7, 'run_cap_window_hours' => 72]));
        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertSame(7, $this->fresh($agent)->run_cap);
        $this->assertSame(72, $this->fresh($agent)->run_cap_window_hours);

        $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'run_cap' => 0]));
        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertNull($this->fresh($agent)->run_cap);
    }

    public function test_update_rejects_an_invalid_window(): void
    {
        $agent = $this->agent();
        $this->actingAs($this->owner);

        $this->expectException(ValidationException::class);

        app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'run_cap_window_hours' => 48]));
    }

    public function test_member_cannot_change_the_cap_or_window(): void
    {
        $agent = $this->agent(['run_cap' => 5]);
        $this->actingAs($this->member);

        foreach ([['run_cap' => 0], ['run_cap' => 50], ['run_cap_window_hours' => 168]] as $change) {
            $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id] + $change));
            $this->assertTrue($response->isError());
        }

        $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'run_cap' => 5, 'run_cap_window_hours' => 24]));
        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertSame(5, $this->fresh($agent)->run_cap);
    }

    public function test_get_returns_the_cap_window_count_and_reset_time(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 09:00:00', 'UTC'));
        $agent = $this->agent(['run_cap' => 5, 'run_window_count' => 3, 'run_window_started_at' => now()]);
        $this->actingAs($this->owner);

        $data = $this->get_agent($agent);
        $this->assertSame(5, $data['run_cap']);
        $this->assertSame(24, $data['run_cap_window_hours']);
        $this->assertSame(3, $data['run_count']);
        $this->assertStringStartsWith('2026-01-16T09:00:00', $data['run_cap_resets_at']);

        $this->travelTo(Carbon::parse('2026-01-16 09:00:00', 'UTC'));
        $data = $this->get_agent($agent);
        $this->assertSame(0, $data['run_count']);
        $this->assertNull($data['run_cap_resets_at']);
    }

    /** @return array<string, mixed> */
    private function get_agent(Agent $agent): array
    {
        $response = app(AgentGetTool::class)->handle(new Request(['agent_id' => $agent->id]));

        return json_decode((string) $response->content(), true);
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
