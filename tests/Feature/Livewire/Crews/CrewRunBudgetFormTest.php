<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CreateCrewForm;
use App\Livewire\Crews\CrewDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CrewRunBudgetFormTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Agent $coordinator;

    private Agent $qa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Run Budget Form Team',
            'slug' => 'run-budget-form-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);

        $this->coordinator = Agent::factory()->for($this->team)->create(['name' => 'Coordinator']);
        $this->qa = Agent::factory()->for($this->team)->create(['name' => 'QA']);
    }

    public function test_create_form_stores_cap_and_empty_leaves_null(): void
    {
        Livewire::test(CreateCrewForm::class)
            ->set('name', 'Capped Crew')
            ->set('coordinatorAgentId', $this->coordinator->id)
            ->set('qaAgentId', $this->qa->id)
            ->set('maxCreditsPerRun', '250')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(250, Crew::where('name', 'Capped Crew')->firstOrFail()->max_credits_per_run);

        Livewire::test(CreateCrewForm::class)
            ->set('name', 'Open Crew')
            ->set('coordinatorAgentId', $this->coordinator->id)
            ->set('qaAgentId', $this->qa->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull(Crew::where('name', 'Open Crew')->firstOrFail()->max_credits_per_run);
    }

    public function test_detail_page_edit_sets_and_clears_cap(): void
    {
        $crew = Crew::factory()->for($this->team)->create([
            'user_id' => $this->user->id,
            'coordinator_agent_id' => $this->coordinator->id,
            'qa_agent_id' => $this->qa->id,
            'status' => CrewStatus::Active,
        ]);

        Livewire::test(CrewDetailPage::class, ['crew' => $crew])
            ->call('startEdit')
            ->assertSet('editMaxCreditsPerRun', '')
            ->set('editMaxCreditsPerRun', '400')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(400, $this->capOf($crew));

        Livewire::test(CrewDetailPage::class, ['crew' => Crew::whereKey($crew->id)->firstOrFail()])
            ->call('startEdit')
            ->assertSet('editMaxCreditsPerRun', '400')
            ->set('editMaxCreditsPerRun', '')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull($this->capOf($crew));
    }

    private function capOf(Crew $crew): ?int
    {
        return Crew::whereKey($crew->id)->firstOrFail()->max_credits_per_run;
    }
}
