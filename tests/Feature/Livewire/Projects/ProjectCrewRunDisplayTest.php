<?php

namespace Tests\Feature\Livewire\Projects;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Shared\Models\Team;
use App\Livewire\Projects\ProjectActivityTimeline;
use App\Livewire\Projects\ProjectRunsTable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProjectCrewRunDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_runs_table_and_timeline_link_the_report_and_show_the_cost(): void
    {
        $user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $team->id]);
        $team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);

        $agent = Agent::factory()->create(['team_id' => $team->id]);
        $crew = Crew::factory()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);
        $project = Project::factory()->create(['team_id' => $team->id, 'user_id' => $user->id]);
        $execution = CrewExecution::create([
            'team_id' => $team->id,
            'crew_id' => $crew->id,
            'goal' => 'Show me',
            'status' => CrewExecutionStatus::Completed,
            'config_snapshot' => [],
        ]);
        ProjectRun::factory()->completed()->create([
            'project_id' => $project->id,
            'crew_execution_id' => $execution->id,
            'spend_credits' => 137,
        ]);

        foreach ([ProjectRunsTable::class, ProjectActivityTimeline::class] as $component) {
            Livewire::test($component, ['project' => $project])
                ->assertSee(route('crews.report', $execution->id), false)
                ->assertSee('137 credits');
        }
    }
}
