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
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Services\LocalRunWorkdirChanges;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Mockery\MockInterface;
use Tests\TestCase;

class ExecuteCrewTaskJobWorkdirChangesTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    private Crew $crew;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Workdir Task Team',
            'slug' => 'workdir-task-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);

        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->crew = Crew::factory()->create([
            'team_id' => $this->team->id,
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);
    }

    public function test_successful_task_stores_the_changes(): void
    {
        $task = $this->makeTask();

        $this->runJob($task, fn () => [
            'output' => ['result' => 'ok'],
            'execution' => (object) ['cost_credits' => 0, 'workdir_changes' => $this->changes('a.txt')],
        ]);

        $fresh = $task->fresh();
        $this->assertSame(CrewTaskStatus::Completed, $fresh?->status);
        $this->assertEquals($this->changes('a.txt'), $fresh->getAttribute('workdir_changes'));
    }

    public function test_task_without_output_stores_the_changes(): void
    {
        $task = $this->makeTask();

        $this->runJob($task, fn () => [
            'output' => null,
            'execution' => (object) [
                'cost_credits' => 0,
                'error_message' => 'agent failed',
                'workdir_changes' => $this->changes('b.txt'),
            ],
        ]);

        $this->assertEquals($this->changes('b.txt'), $task->fresh()?->getAttribute('workdir_changes'));
    }

    public function test_changes_in_the_holder_are_stored_when_the_action_throws(): void
    {
        $task = $this->makeTask();

        $this->runJob($task, function (): never {
            app(LocalRunWorkdirChanges::class)->record($this->agent->id, $this->changes('c.txt'));

            throw new \RuntimeException('agent crashed');
        });

        $this->assertEquals($this->changes('c.txt'), $task->fresh()?->getAttribute('workdir_changes'));
    }

    public function test_changes_are_merged_across_attempts(): void
    {
        $task = $this->makeTask(['workdir_changes' => $this->changes('old.txt')]);

        $this->runJob($task, fn () => [
            'output' => ['result' => 'ok'],
            'execution' => (object) ['cost_credits' => 0, 'workdir_changes' => $this->changes('new.txt')],
        ]);

        $files = $task->fresh()?->getAttribute('workdir_changes')['changed_files'] ?? [];
        $this->assertSame(['old.txt', 'new.txt'], array_column($files, 'path'));
    }

    public function test_attempt_without_changes_keeps_the_stored_ones(): void
    {
        $task = $this->makeTask(['workdir_changes' => $this->changes('old.txt')]);

        $this->runJob($task, fn () => ['output' => ['result' => 'ok'], 'execution' => (object) ['cost_credits' => 0]]);

        $this->assertEquals($this->changes('old.txt'), $task->fresh()?->getAttribute('workdir_changes'));
    }

    /**
     * @return array<string, mixed>
     */
    private function changes(string $path): array
    {
        return ['changed_files' => [['path' => $path, 'source' => 'worktree']], 'new_commits' => []];
    }

    /**
     * @param  array{workdir_changes?: array<string, mixed>}  $attributes
     */
    private function makeTask(array $attributes = []): CrewTaskExecution
    {
        $execution = CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'status' => CrewExecutionStatus::Executing,
            'goal' => 'Test workdir changes',
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'started_at' => now(),
        ]);

        return CrewTaskExecution::create(array_merge([
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->agent->id,
            'title' => 'Task 1',
            'description' => 'Task 1 description',
            'status' => CrewTaskStatus::Assigned,
            'depends_on' => [],
            'sort_order' => 1,
        ], $attributes));
    }

    private function runJob(CrewTaskExecution $task, callable $execute): void
    {
        Bus::fake();

        $this->mock(ExecuteAgentAction::class, function (MockInterface $mock) use ($execute) {
            $mock->shouldReceive('execute')->once()->andReturnUsing(fn () => $execute());
        });

        $job = new ExecuteCrewTaskJob(
            crewExecutionId: $task->crew_execution_id,
            taskExecutionId: $task->id,
            teamId: $this->team->id,
        );
        $job->handle(app(ExecuteAgentAction::class));
    }
}
