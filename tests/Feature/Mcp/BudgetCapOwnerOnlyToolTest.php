<?php

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Models\Crew;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Agent\AgentUpdateTool;
use App\Mcp\Tools\Crew\CrewUpdateTool;
use App\Mcp\Tools\Experiment\ExperimentUpdateTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Request;
use Tests\TestCase;

class BudgetCapOwnerOnlyToolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->member = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Budget Owner Only Team',
            'slug' => 'budget-owner-only-'.uniqid(),
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
        $this->team->users()->attach($this->admin->id, ['role' => 'admin']);
        $this->team->users()->attach($this->member->id, ['role' => 'member']);
        foreach ([$this->owner, $this->admin, $this->member] as $user) {
            $user->update(['current_team_id' => $this->team->id]);
        }
        app()->instance('mcp.team_id', $this->team->id);
    }

    public function test_member_cannot_change_agent_cap_or_period(): void
    {
        $agent = $this->agent();
        $this->actingAs($this->member);

        $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'budget_cap_credits' => 0]));
        $this->assertTrue($response->isError());

        $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'budget_period' => 'daily']));
        $this->assertTrue($response->isError());

        $fresh = Agent::withoutGlobalScopes()->findOrFail($agent->id);
        $this->assertSame(500, $fresh->budget_cap_credits);
        $this->assertSame('monthly', $fresh->budget_period);
    }

    public function test_member_can_update_other_fields_and_resend_same_budget(): void
    {
        $agent = $this->agent();
        $this->actingAs($this->member);

        $response = app(AgentUpdateTool::class)->handle(new Request([
            'agent_id' => $agent->id,
            'name' => 'Renamed',
            'budget_cap_credits' => 500,
            'budget_period' => 'monthly',
        ]));
        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertSame('Renamed', Agent::withoutGlobalScopes()->findOrFail($agent->id)->name);
    }

    public function test_admin_can_change_agent_cap(): void
    {
        $agent = $this->agent();
        $this->actingAs($this->admin);

        $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'budget_cap_credits' => 0]));
        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertNull(Agent::withoutGlobalScopes()->findOrFail($agent->id)->budget_cap_credits);
    }

    public function test_member_cannot_change_crew_run_cap(): void
    {
        $crew = $this->crew();
        $this->actingAs($this->member);

        $response = app(CrewUpdateTool::class)->handle(new Request(['crew_id' => $crew->id, 'max_credits_per_run' => 0]));
        $this->assertTrue($response->isError());
        $this->assertSame(300, Crew::withoutGlobalScopes()->findOrFail($crew->id)->max_credits_per_run);

        $response = app(CrewUpdateTool::class)->handle(new Request(['crew_id' => $crew->id, 'name' => 'Renamed Crew', 'max_credits_per_run' => 300]));
        $this->assertFalse($response->isError(), (string) $response->content());

        $this->actingAs($this->owner);
        $response = app(CrewUpdateTool::class)->handle(new Request(['crew_id' => $crew->id, 'max_credits_per_run' => 0]));
        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertNull(Crew::withoutGlobalScopes()->findOrFail($crew->id)->max_credits_per_run);
    }

    public function test_member_cannot_change_experiment_cap(): void
    {
        $experiment = Experiment::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->owner->id,
            'budget_cap_credits' => 5000,
        ]);
        $this->actingAs($this->member);

        $response = app(ExperimentUpdateTool::class)->handle(new Request(['experiment_id' => $experiment->id, 'budget_cap_credits' => 999999]));
        $this->assertTrue($response->isError());
        $this->assertSame(5000, Experiment::withoutGlobalScopes()->findOrFail($experiment->id)->budget_cap_credits);

        $response = app(ExperimentUpdateTool::class)->handle(new Request(['experiment_id' => $experiment->id, 'title' => 'New title', 'budget_cap_credits' => 5000]));
        $this->assertFalse($response->isError(), (string) $response->content());

        $this->actingAs($this->admin);
        $response = app(ExperimentUpdateTool::class)->handle(new Request(['experiment_id' => $experiment->id, 'budget_cap_credits' => 100]));
        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertSame(100, Experiment::withoutGlobalScopes()->findOrFail($experiment->id)->budget_cap_credits);
    }

    private function agent(): Agent
    {
        return Agent::factory()->create([
            'team_id' => $this->team->id,
            'budget_cap_credits' => 500,
            'budget_period' => 'monthly',
        ]);
    }

    private function crew(): Crew
    {
        $coordinator = Agent::factory()->create(['team_id' => $this->team->id]);
        $qa = Agent::factory()->create(['team_id' => $this->team->id]);

        return Crew::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->owner->id,
            'coordinator_agent_id' => $coordinator->id,
            'qa_agent_id' => $qa->id,
            'max_credits_per_run' => 300,
        ]);
    }
}
