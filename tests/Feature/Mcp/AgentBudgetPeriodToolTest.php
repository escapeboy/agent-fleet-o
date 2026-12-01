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

class AgentBudgetPeriodToolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Budget Period Team',
            'slug' => 'budget-period-team',
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
        app()->instance('mcp.team_id', $this->team->id);
    }

    public function test_update_sets_and_clears_budget_period(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id]);

        $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'budget_period' => 'daily']));
        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertSame('daily', $agent->fresh()->budget_period);

        $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'budget_period' => '']));
        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertNull($agent->fresh()->budget_period);
    }

    public function test_update_rejects_unknown_budget_period(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id, 'budget_period' => 'monthly']);

        $rejected = false;
        try {
            $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'budget_period' => 'weekly']));
            $rejected = $response->isError();
        } catch (ValidationException) {
            $rejected = true;
        }

        $this->assertTrue($rejected);
        $this->assertSame('monthly', $agent->fresh()->budget_period);
    }

    public function test_get_returns_period_reset_time_and_current_period_spend(): void
    {
        $this->travelTo(Carbon::parse('2026-03-10 15:00:00', 'UTC'));

        $agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'budget_cap_credits' => 100,
            'budget_spent_credits' => 70,
            'budget_period' => 'daily',
            'budget_period_started_at' => Carbon::parse('2026-03-09 00:00:00', 'UTC'),
        ]);

        $payload = $this->getAgent($agent);
        $this->assertSame('daily', $payload['budget_period']);
        $this->assertSame(0, $payload['budget_spent']);
        $this->assertNotNull($payload['resets_at']);
        $this->assertTrue(Carbon::parse($payload['resets_at'])->equalTo(Carbon::parse('2026-03-11 00:00:00', 'UTC')));

        $agent->update(['budget_period_started_at' => Carbon::parse('2026-03-10 00:00:00', 'UTC')]);
        $this->assertSame(70, $this->getAgent($agent)['budget_spent']);

        $agent->update(['budget_period' => null]);
        $payload = $this->getAgent($agent);
        $this->assertNull($payload['budget_period']);
        $this->assertNull($payload['resets_at']);
        $this->assertSame(70, $payload['budget_spent']);
    }

    private function getAgent(Agent $agent): array
    {
        $response = app(AgentGetTool::class)->handle(new Request(['agent_id' => $agent->id]));
        $this->assertFalse($response->isError(), (string) $response->content());

        return json_decode((string) $response->content(), true);
    }
}
