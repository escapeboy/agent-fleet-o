<?php

namespace Tests\Feature\Domain\Project;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectDependency;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Project\Services\DependencyResolver;
use App\Domain\Shared\Models\Team;
use App\Models\Artifact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrewProjectDependencyContextTest extends TestCase
{
    use RefreshDatabase;

    public function test_downstream_project_receives_crew_artifacts_and_final_output(): void
    {
        $user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $user->id]);
        $agent = Agent::factory()->create(['team_id' => $team->id]);
        $crew = Crew::factory()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);
        $owned = ['team_id' => $team->id, 'user_id' => $user->id];
        $upstream = Project::factory()->create($owned);
        $downstream = Project::factory()->create($owned);

        $execution = CrewExecution::create([
            'team_id' => $team->id,
            'crew_id' => $crew->id,
            'goal' => 'Upstream work',
            'status' => CrewExecutionStatus::Completed,
            'config_snapshot' => [],
            'final_output' => ['response' => 'Upstream result'],
        ]);
        ProjectRun::factory()->completed()->create([
            'project_id' => $upstream->id,
            'crew_execution_id' => $execution->id,
        ]);
        $artifact = Artifact::create([
            'team_id' => $team->id,
            'crew_execution_id' => $execution->id,
            'type' => 'report',
            'name' => 'Findings',
            'current_version' => 1,
        ]);
        $artifact->versions()->create(['team_id' => $team->id, 'version' => 1, 'content' => str_repeat('a', 6000)]);

        ProjectDependency::create([
            'project_id' => $downstream->id,
            'depends_on_id' => $upstream->id,
            'team_id' => $team->id,
            'alias' => 'research',
            'reference_type' => 'latest_run',
            'sort_order' => 0,
            'is_required' => true,
        ]);

        $context = app(DependencyResolver::class)->resolve($downstream);

        $this->assertSame('Findings', $context['research']['artifacts'][0]['name']);
        $this->assertStringContainsString('truncated', $context['research']['artifacts'][0]['content']);
        $this->assertSame(['response' => 'Upstream result'], $context['research']['stage_outputs']['crew']);
    }
}
