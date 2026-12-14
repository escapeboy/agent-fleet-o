<?php

namespace Tests\Feature\Livewire;

use App\Domain\Agent\Models\Agent;
use App\Domain\Project\Models\Project;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\CreateAgentForm;
use App\Livewire\Credentials\CreateCredentialForm;
use App\Livewire\Crews\CreateCrewForm;
use App\Livewire\Projects\CreateProjectForm;
use App\Livewire\Projects\EditProjectForm;
use App\Livewire\Skills\CreateSkillForm;
use App\Livewire\Tools\CreateToolForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SaveButtonLoadingStateTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Loading State Team',
            'slug' => 'loading-state-team-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($user->id, ['role' => 'owner']);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    /**
     * @return array<string, array{0: class-string, 1: array<string, mixed>, 2: string, 3: string}>
     */
    public static function createForms(): array
    {
        return [
            'agent' => [CreateAgentForm::class, [], 'Create Agent', 'Creating...'],
            'project' => [CreateProjectForm::class, [], 'Create Project', 'Creating...'],
            'crew' => [CreateCrewForm::class, [], 'Create Crew', 'Creating...'],
            'tool' => [CreateToolForm::class, ['step' => 3], 'Create Tool', 'Creating...'],
            'credential' => [CreateCredentialForm::class, ['step' => 4], 'Create Credential', 'Creating...'],
            'skill' => [CreateSkillForm::class, ['step' => 4], 'Create Skill', 'Creating...'],
        ];
    }

    /**
     * @param  class-string  $component
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('createForms')]
    public function test_create_form_save_button_has_busy_state(string $component, array $state, string $label, string $busy): void
    {
        $test = Livewire::test($component);
        foreach ($state as $key => $value) {
            $test->set($key, $value);
        }

        $test->assertSeeHtml('wire:target="save"')
            ->assertSeeHtml('disabled:cursor-wait')
            ->assertSee($label)
            ->assertSee($busy);

        $this->assertStringContainsString('wire:loading.remove wire:target="save"', $test->html());
    }

    public function test_create_form_buttons_disable_while_saving(): void
    {
        foreach (['agent' => CreateAgentForm::class, 'project' => CreateProjectForm::class] as $component) {
            $this->assertStringContainsString(
                'wire:loading.attr="disabled" wire:target="save"',
                Livewire::test($component)->html(),
            );
        }
    }

    public function test_edit_project_save_button_has_busy_state(): void
    {
        $agent = Agent::factory()->for($this->team)->create();
        $project = Project::factory()->for($this->team)->create([
            'agent_config' => ['lead_agent_id' => $agent->id],
        ]);

        $test = Livewire::test(EditProjectForm::class, ['project' => $project]);

        $test->assertSee('Save Changes')->assertSee('Saving...');
        $this->assertStringContainsString('wire:loading.attr="disabled" wire:target="save"', $test->html());
    }

    public function test_app_css_defines_data_loading_rule(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertMatchesRegularExpression(
            '/\[data-loading\]\s*\{[^}]*pointer-events:\s*none[^}]*cursor:\s*wait|\[data-loading\]\s*\{[^}]*cursor:\s*wait[^}]*pointer-events:\s*none/s',
            $css,
        );
    }
}
