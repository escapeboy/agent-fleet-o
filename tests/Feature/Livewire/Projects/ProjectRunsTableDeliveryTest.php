<?php

namespace Tests\Feature\Livewire\Projects;

use App\Domain\Project\Enums\ProjectRunDeliveryFailure;
use App\Domain\Project\Enums\ProjectRunDeliveryStatus;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Shared\Models\Team;
use App\Livewire\Projects\ProjectRunsTable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class ProjectRunsTableDeliveryTest extends TestCase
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

    public function test_delivered_run_shows_delivered(): void
    {
        $this->makeRun([
            'delivery_status' => ProjectRunDeliveryStatus::Delivered,
            'delivery_attempted_at' => now(),
        ]);

        $this->runsTable()
            ->assertSee('Delivered')
            ->assertDontSee('Not delivered');
    }

    public function test_failed_delivery_shows_the_reason(): void
    {
        $this->makeRun([
            'delivery_status' => ProjectRunDeliveryStatus::Failed,
            'delivery_error' => ProjectRunDeliveryFailure::NotConfigured,
            'delivery_attempted_at' => now(),
        ]);

        $this->runsTable()
            ->assertSee('Not delivered')
            ->assertSee(ProjectRunDeliveryFailure::NotConfigured->label());
    }

    public function test_run_without_a_delivery_attempt_shows_neither(): void
    {
        $this->makeRun([]);

        $this->runsTable()
            ->assertSee('Delivery')
            ->assertDontSee('Delivered')
            ->assertDontSee('Not delivered');
    }

    /** @param  array<string, mixed>  $attributes */
    private function makeRun(array $attributes): void
    {
        ProjectRun::factory()->completed()->create($attributes + ['project_id' => $this->project->id]);
    }

    private function runsTable(): Testable
    {
        return Livewire::test(ProjectRunsTable::class, ['project' => $this->project]);
    }
}
