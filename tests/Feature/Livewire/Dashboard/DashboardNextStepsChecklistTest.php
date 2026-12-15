<?php

namespace Tests\Feature\Livewire\Dashboard;

use App\Domain\Agent\Enums\AgentScope;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Models\Tool;
use App\Livewire\Dashboard\DashboardPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardNextStepsChecklistTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Dashboard Steps Team',
            'slug' => 'dashboard-steps-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($user, ['role' => TeamRole::Owner->value]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    private function execution(Agent $agent): AgentExecution
    {
        return AgentExecution::create([
            'agent_id' => $agent->id,
            'team_id' => $agent->team_id,
            'status' => 'completed',
            'duration_ms' => 10,
            'cost_credits' => 0,
        ]);
    }

    private function attachTool(Agent $agent, string $mode, ?array $conditions = null): void
    {
        $tool = Tool::factory()->create(['team_id' => $agent->team_id]);
        $agent->tools()->attach($tool->id, ['approval_mode' => $mode, 'approval_conditions' => $conditions]);
    }

    public function test_checklist_hidden_when_team_has_no_agents(): void
    {
        Livewire::test(DashboardPage::class)->assertDontSee('What next');
    }

    public function test_auto_provisioned_personal_agent_does_not_trigger_or_complete_checklist(): void
    {
        $personal = Agent::factory()->create([
            'team_id' => $this->team->id,
            'scope' => AgentScope::Personal->value,
            'owner_user_id' => auth()->id(),
            'budget_cap_credits' => 500,
        ]);
        $this->execution($personal);

        Livewire::test(DashboardPage::class)->assertDontSee('What next');

        Cache::flush();
        $agent = Agent::factory()->create(['team_id' => $this->team->id, 'budget_cap_credits' => null]);

        Livewire::test(DashboardPage::class)
            ->assertSee('What next')
            ->assertSee(route('agents.show', $agent->id))
            ->assertDontSee(route('agents.show', $personal->id))
            ->assertSeeHtml('data-step="run" data-step-done="0"')
            ->assertSeeHtml('data-step="budget" data-step-done="0"');
    }

    public function test_approval_step_done_when_auto_tool_has_approval_conditions(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id, 'budget_cap_credits' => null]);
        $this->attachTool($agent, 'auto', [['arg' => 'amount', 'op' => 'gt', 'value' => 1000, 'action' => 'require_approval']]);

        Livewire::test(DashboardPage::class)
            ->assertSeeHtml('data-step="approval" data-step-done="1"');
    }

    public function test_checklist_shown_with_all_steps_open_after_first_agent(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id, 'budget_cap_credits' => null]);

        Livewire::test(DashboardPage::class)
            ->assertSee('What next')
            ->assertSee('Run your agent')
            ->assertSee('Set a budget')
            ->assertSee('Add an approval rule')
            ->assertSee(route('agents.show', $agent->id))
            ->assertSeeHtml('data-step="run" data-step-done="0"')
            ->assertSeeHtml('data-step="budget" data-step-done="0"')
            ->assertSeeHtml('data-step="approval" data-step-done="0"');
    }

    public function test_run_step_done_after_agent_execution(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id, 'budget_cap_credits' => null]);
        $this->execution($agent);

        Livewire::test(DashboardPage::class)
            ->assertSee('What next')
            ->assertSeeHtml('data-step="run" data-step-done="1"')
            ->assertSeeHtml('data-step="budget" data-step-done="0"')
            ->assertSeeHtml('data-step="approval" data-step-done="0"');
    }

    public function test_budget_step_done_when_agent_has_budget_cap(): void
    {
        Agent::factory()->create(['team_id' => $this->team->id, 'budget_cap_credits' => 500]);

        Livewire::test(DashboardPage::class)
            ->assertSeeHtml('data-step="budget" data-step-done="1"')
            ->assertSeeHtml('data-step="run" data-step-done="0"');
    }

    public function test_approval_step_done_when_tool_requires_approval(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id, 'budget_cap_credits' => null]);
        $this->attachTool($agent, 'auto');

        Livewire::test(DashboardPage::class)
            ->assertSeeHtml('data-step="approval" data-step-done="0"');

        Cache::flush();
        $this->attachTool($agent, 'ask');

        Livewire::test(DashboardPage::class)
            ->assertSeeHtml('data-step="approval" data-step-done="1"');
    }

    public function test_checklist_hidden_when_all_steps_done(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id, 'budget_cap_credits' => 500]);
        $this->execution($agent);
        $this->attachTool($agent, 'ask');

        Livewire::test(DashboardPage::class)->assertDontSee('What next');
    }

    public function test_checklist_ignores_other_teams_state(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id, 'budget_cap_credits' => null]);

        $owner = User::factory()->create();
        $other = Team::create([
            'name' => 'Other Steps Team',
            'slug' => 'other-steps-'.uniqid(),
            'owner_id' => $owner->id,
            'settings' => [],
        ]);
        $otherAgent = Agent::factory()->create(['team_id' => $other->id, 'budget_cap_credits' => 500]);
        $this->execution($otherAgent);
        $this->attachTool($otherAgent, 'ask');

        Livewire::test(DashboardPage::class)
            ->assertSee('What next')
            ->assertSee(route('agents.show', $agent->id))
            ->assertSeeHtml('data-step="run" data-step-done="0"')
            ->assertSeeHtml('data-step="budget" data-step-done="0"')
            ->assertSeeHtml('data-step="approval" data-step-done="0"');
    }
}
