<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Models\Crew;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CrewListPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Tests\TestCase;

class CrewListTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        unset($this->app['plan.structural_gate']);

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);

        Bus::fake();
    }

    public function test_owner_sees_the_button_in_toolbar_and_empty_state_and_the_picker(): void
    {
        $test = Livewire::test(CrewListPage::class)
            ->assertSee('Create your first one')
            ->assertSeeHtml('href="'.route('crews.create').'"');

        $this->assertSame(2, substr_count($test->html(), 'Start from template'));

        $test->set('showTemplates', true);

        foreach (config('crew-templates') as $template) {
            $test->assertSee($template['name'])
                ->assertSee($template['description'])
                ->assertSee($template['qa']['role'])
                ->assertSeeHtml("createFromTemplate('{$template['slug']}')");
        }
    }

    public function test_choosing_a_template_creates_the_crew_and_redirects(): void
    {
        $test = Livewire::test(CrewListPage::class)
            ->set('showTemplates', true)
            ->call('createFromTemplate', 'research-report')
            ->assertHasNoErrors();

        $crew = Crew::withoutGlobalScopes()->sole();
        $this->assertSame($this->team->id, $crew->team_id);
        $test->assertRedirect(route('crews.execute', $crew));
    }

    public function test_viewer_sees_no_button_and_is_forbidden(): void
    {
        $viewer = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer);

        Livewire::test(CrewListPage::class)
            ->assertDontSee('Start from template')
            ->set('showTemplates', true)
            ->assertDontSeeHtml('createFromTemplate(')
            ->call('createFromTemplate', 'research-report')
            ->assertForbidden();

        $this->assertNothingCreated();
    }

    public function test_unknown_slug_shows_an_error(): void
    {
        Livewire::test(CrewListPage::class)
            ->set('showTemplates', true)
            ->call('createFromTemplate', 'no-such-template')
            ->assertHasErrors('template')
            ->assertSee('Unknown crew template')
            ->assertNoRedirect();

        $this->assertNothingCreated();
    }

    public function test_limit_refusal_shows_an_error(): void
    {
        $this->app->bind('plan.structural_gate', fn () => fn (string $teamId, string $metric, int $adding): string => 'Agent limit reached.');

        Livewire::test(CrewListPage::class)
            ->set('showTemplates', true)
            ->call('createFromTemplate', 'research-report')
            ->assertHasErrors('template')
            ->assertSee('Agent limit reached.')
            ->assertNoRedirect();

        $this->assertNothingCreated();
    }

    private function assertNothingCreated(): void
    {
        $this->assertSame(0, Agent::withoutGlobalScopes()->count());
        $this->assertSame(0, Crew::withoutGlobalScopes()->count());
    }
}
