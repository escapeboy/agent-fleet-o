<?php

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Crew\Services\CrewChatRoomOrchestrator;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Mockery;
use Tests\TestCase;

class CrewProjectRestrictionsTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $user;

    private Agent $agent;

    private Crew $crew;

    /** @var list<?string> project ids handed to the agent, null when none */
    private array $projects = [];

    /** Credits each agent call costs. */
    private int $turnCost = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->crew = Crew::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);
        CrewMember::factory()->create(['crew_id' => $this->crew->id, 'agent_id' => $this->agent->id, 'role' => 'worker']);

        $executeAgent = Mockery::mock(ExecuteAgentAction::class);
        $executeAgent->shouldReceive('execute')->andReturnUsing(function (...$arguments): array {
            // Mockery passes named arguments positionally; the project is the only Project among them.
            $project = collect($arguments)->first(fn ($a) => $a instanceof Project);
            $this->projects[] = $project?->id;

            return [
                'execution' => (object) ['cost_credits' => $this->turnCost, 'duration_ms' => 1],
                'output' => ['response' => $this->turnCost > 0 ? 'Not yet' : 'I agree'],
            ];
        });
        $this->app->instance(ExecuteAgentAction::class, $executeAgent);

        Bus::fake();
    }

    public function test_task_job_passes_the_owning_project(): void
    {
        $execution = $this->makeExecution();
        $project = $this->ownByProject($execution);

        $this->runTask($execution);

        $this->assertSame([$project->id], $this->projects);
    }

    public function test_standalone_task_job_passes_no_project(): void
    {
        $this->runTask($this->makeExecution());

        $this->assertSame([null], $this->projects);
    }

    public function test_chat_room_round_passes_the_owning_project(): void
    {
        $execution = $this->makeExecution(['max_chat_rounds' => 1]);
        $project = $this->ownByProject($execution);

        app(CrewChatRoomOrchestrator::class)->start($execution);

        $this->assertSame([$project->id], $this->projects);
    }

    public function test_chat_room_stops_and_fails_at_the_run_cap(): void
    {
        $this->turnCost = 60;
        $execution = $this->makeExecution();
        $execution->update(['max_credits_per_run' => 100]);
        $project = $this->ownByProject($execution);

        app(CrewChatRoomOrchestrator::class)->start($execution);

        // Soft cap: the second turn crosses it, no third turn starts.
        $this->assertCount(2, $this->projects);
        $fresh = CrewExecution::withoutGlobalScopes()->findOrFail($execution->id);
        $this->assertSame(CrewExecutionStatus::Failed, $fresh->getAttribute('status'));
        $this->assertSame(120, $fresh->total_cost_credits);
        $this->assertSame('run_budget_exceeded', data_get($fresh->getAttribute('error_metadata'), 'reason'));
        $this->assertSame(120, $project->fresh()?->total_spend_credits);
    }

    public function test_project_of_another_team_is_not_resolved(): void
    {
        $execution = $this->makeExecution();
        $other = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        $this->ownByProject($execution, $other);

        $this->assertNull($execution->resolveProject());
    }

    private function runTask(CrewExecution $execution): void
    {
        $task = CrewTaskExecution::create([
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->agent->id,
            'title' => 'Task',
            'description' => 'Do it',
            'status' => CrewTaskStatus::Assigned,
            'depends_on' => [],
            'sort_order' => 1,
        ]);

        app()->call([new ExecuteCrewTaskJob($execution->id, $task->id, $this->team->id), 'handle']);
    }

    private function ownByProject(CrewExecution $execution, ?Team $team = null): Project
    {
        $project = Project::factory()->create([
            'team_id' => ($team ?? $this->team)->id,
            'user_id' => $this->user->id,
        ]);
        ProjectRun::factory()->create(['project_id' => $project->id, 'crew_execution_id' => $execution->id]);

        return $project;
    }

    /** @param  array<string, mixed>  $snapshot */
    private function makeExecution(array $snapshot = []): CrewExecution
    {
        return CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'goal' => 'Restrictions',
            'status' => CrewExecutionStatus::Executing,
            'config_snapshot' => $snapshot + ['process_type' => CrewProcessType::Sequential->value],
            'total_cost_credits' => 0,
        ]);
    }
}
