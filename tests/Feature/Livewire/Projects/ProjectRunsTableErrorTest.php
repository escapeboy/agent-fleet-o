<?php

namespace Tests\Feature\Livewire\Projects;

use App\Domain\Credential\Services\SecretRedactor;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Shared\Models\Team;
use App\Livewire\Projects\ProjectRunsTable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class ProjectRunsTableErrorTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $team->id]);
        $team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);

        $this->project = Project::factory()->create(['team_id' => $team->id, 'user_id' => $user->id]);
    }

    public function test_short_error_of_a_failed_run_is_shown_without_a_toggle(): void
    {
        $this->makeFailedRun('MARKER-SHORT-ERROR');

        $this->runsTable()
            ->assertSee('MARKER-SHORT-ERROR')
            ->assertDontSee('Show error');
    }

    public function test_long_error_has_a_preview_a_toggle_and_the_full_text(): void
    {
        $error = "MARKER-START\n".str_repeat('word ', 40)."\nMARKER-END";
        $this->makeFailedRun($error);

        $this->runsTable()
            ->assertSeeHtml('MARKER-START word word')
            ->assertSeeHtml('word wo...')
            ->assertSeeHtml('>Show error</button>')
            ->assertSeeHtml(':aria-expanded="showError"')
            ->assertSeeHtml($error)
            ->assertDontSee('Showing the first 5,000 characters.');
    }

    public function test_very_long_error_is_cut_with_a_notice(): void
    {
        $this->makeFailedRun('MARKER-START'.str_repeat('a', 5000).'MARKER-AFTER-LIMIT');

        $this->runsTable()
            ->assertSee('MARKER-START')
            ->assertSee('Showing the first 5,000 characters.')
            ->assertDontSee('MARKER-AFTER-LIMIT');
    }

    public function test_secret_in_error_message_is_redacted(): void
    {
        $this->makeFailedRun('MARKER-BEFORE password=NotARealPw123; MARKER-AFTER');

        $this->runsTable()
            ->assertSee('MARKER-BEFORE password=[REDACTED]; MARKER-AFTER')
            ->assertDontSeeHtml('NotARealPw123');
    }

    public function test_error_message_is_hidden_when_redaction_fails(): void
    {
        $this->makeFailedRun('MARKER-ERROR-TEXT');
        $this->app->bind(SecretRedactor::class, fn () => throw new \RuntimeException('redactor down'));

        $this->runsTable()
            ->assertSee(SecretRedactor::FAILED)
            ->assertDontSeeHtml('MARKER-ERROR-TEXT');
    }

    public function test_html_in_error_message_is_escaped(): void
    {
        $this->makeFailedRun('<script>errorMarker()</script>');

        $this->runsTable()
            ->assertSeeHtml('&lt;script&gt;errorMarker()&lt;/script&gt;')
            ->assertDontSeeHtml('<script>errorMarker()</script>');
    }

    public function test_failed_run_without_error_text_has_no_error_block(): void
    {
        $this->makeFailedRun(null);
        $this->makeFailedRun('');

        $this->runsTable()
            ->assertSee('Failed')
            ->assertDontSee('Show error')
            ->assertDontSeeHtml('text-red-600');
    }

    public function test_leftover_error_of_a_completed_run_is_not_shown(): void
    {
        ProjectRun::factory()->completed()->create([
            'project_id' => $this->project->id,
            'error_message' => 'MARKER-LEFTOVER-ERROR',
        ]);

        $this->runsTable()->assertDontSee('MARKER-LEFTOVER-ERROR');
    }

    private function makeFailedRun(?string $error): void
    {
        ProjectRun::factory()->create([
            'project_id' => $this->project->id,
            'status' => ProjectRunStatus::Failed,
            'error_message' => $error,
        ]);
    }

    private function runsTable(): Testable
    {
        return Livewire::test(ProjectRunsTable::class, ['project' => $this->project]);
    }
}
