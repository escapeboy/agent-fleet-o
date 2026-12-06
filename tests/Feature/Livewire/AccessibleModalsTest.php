<?php

namespace Tests\Feature\Livewire;

use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentListPage;
use App\Livewire\Crews\CreateCrewForm;
use App\Livewire\Experiments\ExperimentCheckpointsPage;
use App\Livewire\Experiments\ExperimentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AccessibleModalsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Modal A11y Test',
            'slug' => 'modal-a11y-test',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
    }

    private function makeExperiment(): Experiment
    {
        return Experiment::create([
            'team_id' => $this->team->id,
            'title' => 'Modal Target',
            'status' => 'executing',
            'track' => 'growth',
            'description' => 't',
            'user_id' => $this->user->id,
            'initiated_by_user_id' => $this->user->id,
        ]);
    }

    public function test_agent_import_modal_is_an_accessible_dialog(): void
    {
        Livewire::test(AgentListPage::class)
            ->assertDontSee('agent-import-modal-title', false)
            ->set('showImportModal', true)
            ->assertSeeHtml('role="dialog"')
            ->assertSeeHtml('aria-labelledby="agent-import-modal-title"')
            ->assertSeeHtml('id="agent-import-modal-title"')
            ->assertSeeHtml('x-trap')
            ->assertSee('Import Agent Workspace');
    }

    public function test_experiment_share_modal_is_an_accessible_dialog(): void
    {
        $experiment = $this->makeExperiment();

        Livewire::test(ExperimentDetailPage::class, ['experiment' => $experiment])
            ->set('showShareModal', true)
            ->assertSeeHtml('aria-labelledby="share-modal-title"')
            ->assertSeeHtml('id="share-modal-title"')
            ->assertSeeHtml('aria-label="Close"')
            ->assertSee('Share Experiment')
            ->assertSee('Generate Share Link');
    }

    public function test_checkpoint_resume_modal_is_an_accessible_dialog(): void
    {
        $experiment = $this->makeExperiment();

        Livewire::test(ExperimentCheckpointsPage::class, ['experiment' => $experiment->id])
            ->set('showResumeConfirm', true)
            ->assertSeeHtml('role="dialog"')
            ->assertSeeHtml('aria-labelledby="resume-checkpoint-modal-title"')
            ->assertSeeHtml('id="resume-checkpoint-modal-title"')
            ->assertSee('Resume from checkpoint?');
    }

    public function test_crew_generate_modal_is_an_accessible_dialog(): void
    {
        Livewire::test(CreateCrewForm::class)
            ->set('showGenerateModal', true)
            ->assertSeeHtml('role="dialog"')
            ->assertSeeHtml('aria-labelledby="crew-generate-modal-title"')
            ->assertSeeHtml('id="crew-generate-modal-title"')
            ->assertSeeHtml('max-w-lg')
            ->assertSee('Generate Crew from Prompt');
    }
}
