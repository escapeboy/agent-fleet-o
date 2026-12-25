<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Crew\Services\CrewOrchestrator;
use App\Domain\Crew\Services\DependencyGraph;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class DependencyGraphTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
        $this->agent = Agent::factory()->for($this->team)->create();
    }

    public function test_parallel_run_passes_upstream_output_to_the_unblocked_dependent(): void
    {
        [$execution, $a, $b] = $this->makeRun(CrewExecutionStatus::Executing);
        Bus::fake();

        app(CrewOrchestrator::class)->onTaskValidated($execution, $a);

        $b = CrewTaskExecution::query()->findOrFail($b->id);
        $this->assertSame(CrewTaskStatus::Assigned, $b->status);
        $this->assertEquals(
            ['expected_output' => 'kept', 'dependency_outputs' => ['A' => ['result' => 'from A']]],
            $b->input_context,
        );
        Bus::assertDispatchedTimes(ExecuteCrewTaskJob::class, 1);
    }

    public function test_paused_run_stores_outputs_but_queues_nothing(): void
    {
        [$execution, $a, $b] = $this->makeRun(CrewExecutionStatus::Paused);
        Bus::fake();

        app(CrewOrchestrator::class)->onTaskValidated($execution, $a);

        $b = CrewTaskExecution::query()->findOrFail($b->id);
        $this->assertSame(CrewTaskStatus::Pending, $b->status);
        $this->assertSame(['A' => ['result' => 'from A']], data_get($b->getAttribute('input_context'), 'dependency_outputs'));
        Bus::assertNotDispatched(ExecuteCrewTaskJob::class);
    }

    public function test_downstream_ids_returns_direct_and_indirect_dependents(): void
    {
        $task = function (string $id, array $dependsOn): CrewTaskExecution {
            $model = new CrewTaskExecution(['depends_on' => $dependsOn]);
            $model->id = $id;

            return $model;
        };
        $tasks = collect([
            $task('a', []),
            $task('b', ['a']),
            $task('c', ['b']),
            $task('d', []),
            $task('e', ['a', 'c']),
        ]);

        $graph = app(DependencyGraph::class);

        $this->assertEqualsCanonicalizing(['b', 'c', 'e'], $graph->downstreamIds($tasks, 'a'));
        $this->assertEqualsCanonicalizing(['c', 'e'], $graph->downstreamIds($tasks, 'b'));
        $this->assertSame([], $graph->downstreamIds($tasks, 'd'));
    }

    /** @return array{CrewExecution, CrewTaskExecution, CrewTaskExecution} */
    private function makeRun(CrewExecutionStatus $status): array
    {
        $crew = Crew::factory()->for($this->team)->create([
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);
        $execution = CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $crew->id,
            'goal' => 'Dependencies',
            'status' => $status,
            'config_snapshot' => ['process_type' => CrewProcessType::Parallel->value],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);
        $base = [
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->agent->id,
            'description' => 'Work',
            'attempt_number' => 1,
            'max_attempts' => 3,
        ];
        $a = CrewTaskExecution::create($base + [
            'title' => 'A',
            'status' => CrewTaskStatus::Validated,
            'output' => ['result' => 'from A'],
            'input_context' => [],
            'depends_on' => [],
            'sort_order' => 0,
        ]);
        $b = CrewTaskExecution::create($base + [
            'title' => 'B',
            'status' => CrewTaskStatus::Blocked,
            'input_context' => ['expected_output' => 'kept'],
            'depends_on' => [$a->id],
            'sort_order' => 1,
        ]);

        return [$execution, $a, $b];
    }
}
