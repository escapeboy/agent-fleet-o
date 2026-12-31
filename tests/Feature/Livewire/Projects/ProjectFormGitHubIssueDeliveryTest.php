<?php

namespace Tests\Feature\Livewire\Projects;

use App\Domain\Agent\Models\Agent;
use App\Domain\Project\Models\Project;
use App\Domain\Shared\Models\Team;
use App\Livewire\Projects\CreateProjectForm;
use App\Livewire\Projects\EditProjectForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class ProjectFormGitHubIssueDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const HINT = 'posted on the issue that started the run';

    private Team $team;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);
        $this->agent = Agent::factory()->for($this->team)->create();
    }

    public function test_create_form_saves_github_issue_without_a_target(): void
    {
        // A one-shot project starts its first run on save.
        Queue::fake();

        Livewire::test(CreateProjectForm::class)
            ->assertSet('deliveryChannel', 'none')
            ->assertSee('GitHub issue comment')
            ->assertDontSee(self::HINT)
            ->set('deliveryTarget', 'stale')
            ->set('deliveryChannel', 'github_issue')
            ->assertSee(self::HINT)
            ->assertSeeHtml('aria-describedby="delivery-github-issue-help"')
            ->assertSeeHtml('id="delivery-github-issue-help"')
            ->assertDontSeeHtml('wire:model="deliveryTarget"')
            ->assertSeeHtml('wire:model="deliveryFormat"')
            ->set('title', 'Issue bot')
            ->set('description', 'Answers issues')
            ->set('agentId', $this->agent->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertGitHubIssueConfig(Project::where('title', 'Issue bot')->sole());
    }

    public function test_create_form_checks_channel_and_target(): void
    {
        Livewire::test(CreateProjectForm::class)
            ->set('deliveryChannel', 'email')
            ->call('save')
            ->assertHasErrors(['deliveryTarget'])
            ->set('deliveryChannel', 'pigeon')
            ->call('save')
            ->assertHasErrors(['deliveryChannel']);
    }

    public function test_edit_form_clears_the_old_target(): void
    {
        $project = $this->makeProject(['channel' => 'webhook', 'target' => 'https://example.com/hook']);

        Livewire::test(EditProjectForm::class, ['project' => $project])
            ->assertSee('GitHub issue comment')
            ->set('deliveryChannel', 'github_issue')
            ->assertSee(self::HINT)
            ->assertSeeHtml('aria-describedby="delivery-github-issue-help"')
            ->assertSeeHtml('id="delivery-github-issue-help"')
            ->assertDontSeeHtml('wire:model="deliveryTarget"')
            ->assertSeeHtml('wire:model="deliveryFormat"')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertGitHubIssueConfig($project->refresh());
    }

    public function test_edit_form_defaults_to_none_and_checks_channel_and_target(): void
    {
        Livewire::test(EditProjectForm::class, ['project' => $this->makeProject([])])
            ->assertSet('deliveryChannel', 'none')
            ->set('deliveryChannel', 'email')
            ->call('save')
            ->assertHasErrors(['deliveryTarget'])
            ->set('deliveryChannel', 'pigeon')
            ->call('save')
            ->assertHasErrors(['deliveryChannel']);
    }

    public function test_edit_form_keeps_a_channel_that_was_set_through_the_api(): void
    {
        $project = $this->makeProject(['channel' => 'ntfy', 'target' => 'alerts']);

        Livewire::test(EditProjectForm::class, ['project' => $project])
            ->set('title', 'Renamed project')
            ->call('save')
            ->assertHasNoErrors();

        $project->refresh();
        $this->assertSame('Renamed project', $project->title);
        $this->assertSame('ntfy', ((array) $project->getAttribute('delivery_config'))['channel']);
    }

    private function assertGitHubIssueConfig(Project $project): void
    {
        $config = (array) $project->getAttribute('delivery_config');

        $this->assertSame('github_issue', $config['channel']);
        $this->assertSame('', $config['target']);
    }

    /** @param  array<string, mixed>  $delivery */
    private function makeProject(array $delivery): Project
    {
        return Project::factory()->for($this->team)->create([
            'agent_config' => ['lead_agent_id' => $this->agent->id],
            'delivery_config' => $delivery,
        ]);
    }
}
