<?php

namespace Tests\Feature\Livewire;

use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Services\BudgetCapPermission;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Livewire\Crews\CrewDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BudgetCapOwnerOnlyFormTest extends TestCase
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
            'name' => 'Budget Form Team',
            'slug' => 'budget-form-'.uniqid(),
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
        $this->team->users()->attach($this->member->id, ['role' => 'member']);
        foreach ([$this->owner, $this->member] as $user) {
            $user->update(['current_team_id' => $this->team->id]);
        }
    }

    public function test_member_cannot_change_agent_cap_or_period(): void
    {
        $agent = $this->agent();
        $this->actingAs($this->member);

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->call('startEdit')
            ->set('editBudgetCap', 99999)
            ->call('save')
            ->assertHasErrors('editBudgetCap');

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->call('startEdit')
            ->set('editBudgetPeriod', 'daily')
            ->call('save')
            ->assertHasErrors(['editBudgetCap' => BudgetCapPermission::DENIED_MESSAGE]);

        $fresh = Agent::withoutGlobalScopes()->findOrFail($agent->id);
        $this->assertSame(500, $fresh->budget_cap_credits);
        $this->assertSame('monthly', $fresh->budget_period);
    }

    public function test_member_can_rename_agent_with_budget_untouched(): void
    {
        $agent = $this->agent();
        $this->actingAs($this->member);

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->call('startEdit')
            ->set('editName', 'Renamed Agent')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Renamed Agent', Agent::withoutGlobalScopes()->findOrFail($agent->id)->name);
    }

    public function test_member_cannot_change_crew_cap_but_can_rename(): void
    {
        $crew = $this->crew();
        $this->actingAs($this->member);

        Livewire::test(CrewDetailPage::class, ['crew' => $crew])
            ->call('startEdit')
            ->set('editMaxCreditsPerRun', '')
            ->call('save')
            ->assertHasErrors('editMaxCreditsPerRun');
        $this->assertSame(300, Crew::withoutGlobalScopes()->findOrFail($crew->id)->max_credits_per_run);

        Livewire::test(CrewDetailPage::class, ['crew' => $crew])
            ->call('startEdit')
            ->set('editName', 'Renamed Crew')
            ->call('save')
            ->assertHasNoErrors();
        $fresh = Crew::withoutGlobalScopes()->findOrFail($crew->id);
        $this->assertSame('Renamed Crew', $fresh->name);
        $this->assertSame(300, $fresh->max_credits_per_run);
    }

    public function test_owner_can_change_crew_cap(): void
    {
        $crew = $this->crew();
        $this->actingAs($this->owner);

        Livewire::test(CrewDetailPage::class, ['crew' => $crew])
            ->call('startEdit')
            ->set('editMaxCreditsPerRun', '')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull(Crew::withoutGlobalScopes()->findOrFail($crew->id)->max_credits_per_run);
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
            'status' => CrewStatus::Active,
            'max_credits_per_run' => 300,
        ]);
    }
}
