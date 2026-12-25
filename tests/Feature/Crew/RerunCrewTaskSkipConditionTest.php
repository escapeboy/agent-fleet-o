<?php

declare(strict_types=1);

namespace Tests\Feature\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Actions\RerunCrewTaskAction;
use App\Domain\Crew\Actions\SynthesizeResultAction;
use App\Domain\Crew\Actions\ValidateTaskOutputAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Crew\Services\CrewOrchestrator;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Sequential re-runs driven through the real orchestrator until the run ends.
 * Plan: X; S depends on X and is skipped by its condition; A; B depends on S and A.
 */
class RerunCrewTaskSkipConditionTest extends TestCase
{
    use RefreshDatabase;

    /** Holds while X returns its first output. */
    private const SKIP_CONDITION = ['field' => 'node:0.result', 'operator' => '==', 'value' => 'X output'];

    private Agent $agent;

    private CrewExecution $execution;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $team->id]);
        $this->actingAs($user);
        $this->agent = Agent::factory()->for($team)->create();
        $crew = Crew::factory()->for($team)->create([
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);
        $this->execution = CrewExecution::create([
            'team_id' => $team->id,
            'crew_id' => $crew->id,
            'goal' => 'Re-run with a skipped task',
            'status' => CrewExecutionStatus::Completed,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'final_output' => ['result' => 'old final'],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);

        $synthesis = Mockery::mock(SynthesizeResultAction::class);
        $synthesis->shouldReceive('execute')->andReturn(['result' => ['result' => 'new final'], 'cost' => 0]);
        $this->app->instance(SynthesizeResultAction::class, $synthesis);

        $qa = Mockery::mock(ValidateTaskOutputAction::class);
        $qa->shouldReceive('execute')->andReturn(['passed' => true, 'score' => 0.9, 'feedback' => 'ok', 'issues' => []]);
        $this->app->instance(ValidateTaskOutputAction::class, $qa);
    }

    /** @return array<string, array{string}> */
    public static function tasksThatWouldRunTheSkippableTask(): array
    {
        return ['the skipped task' => ['S'], 'its upstream task' => ['X']];
    }

    #[DataProvider('tasksThatWouldRunTheSkippableTask')]
    public function test_refuses_when_a_skippable_task_with_dependents_would_run_again(string $title): void
    {
        $this->makePlanWithDependentOfSkippedTask();
        Bus::fake();
        $task = $this->task($title);

        $this->assertArrayNotHasKey($task->id, app(RerunCrewTaskAction::class)->rerunnableTasks($this->execution));

        try {
            app(RerunCrewTaskAction::class)->execute($this->execution, $task->id);
            $this->fail('Expected InvalidCrewExecutionStateException');
        } catch (InvalidCrewExecutionStateException $e) {
            $this->assertStringContainsString('may be skipped', $e->getMessage());
        }

        $this->assertSame(CrewExecutionStatus::Completed, $this->execution->fresh()?->status);
        $this->assertSame(['result' => 'B output'], $this->task('B')->output);
        Bus::assertNothingDispatched();
    }

    public function test_rerun_beside_a_kept_skipped_task_reaches_synthesis(): void
    {
        $this->makePlanWithDependentOfSkippedTask();
        Bus::fake();

        app(RerunCrewTaskAction::class)->execute($this->execution, $this->task('A')->id);
        $this->resumeRun();
        $this->finishTask('A');
        $this->finishTask('B');

        $this->assertRunCompleted();
        $this->assertSame(CrewTaskStatus::Skipped, $this->task('S')->status);
        Bus::assertDispatchedTimes(ExecuteCrewTaskJob::class, 2);
    }

    public function test_skipped_task_without_dependents_can_run_again_and_be_skipped_again(): void
    {
        $x = $this->makeTask('X', 0);
        $this->makeSkippedTask($x);
        Bus::fake();

        app(RerunCrewTaskAction::class)->execute($this->execution, $this->task('S')->id);
        $this->resumeRun();

        $this->assertRunCompleted();
        $this->assertSame(CrewTaskStatus::Skipped, $this->task('S')->status);
        Bus::assertNotDispatched(ExecuteCrewTaskJob::class);
    }

    private function makePlanWithDependentOfSkippedTask(): void
    {
        $x = $this->makeTask('X', 0);
        $s = $this->makeSkippedTask($x);
        $a = $this->makeTask('A', 2);
        $this->makeTask('B', 3, ['depends_on' => [$s->id, $a->id]]);
    }

    private function makeSkippedTask(CrewTaskExecution $upstream): CrewTaskExecution
    {
        return $this->makeTask('S', 1, [
            'depends_on' => [$upstream->id],
            'skip_condition' => self::SKIP_CONDITION,
            'status' => CrewTaskStatus::Skipped,
            'output' => null,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function makeTask(string $title, int $sortOrder, array $attributes = []): CrewTaskExecution
    {
        $task = new CrewTaskExecution;
        $task->forceFill(array_merge([
            'crew_execution_id' => $this->execution->id,
            'agent_id' => $this->agent->id,
            'title' => $title,
            'description' => 'Work',
            'status' => CrewTaskStatus::Validated,
            'input_context' => [],
            'output' => ['result' => "{$title} output"],
            'depends_on' => [],
            'attempt_number' => 1,
            'max_attempts' => 3,
            'sort_order' => $sortOrder,
        ], $attributes))->save();

        return $task;
    }

    private function task(string $title): CrewTaskExecution
    {
        return CrewTaskExecution::query()
            ->where('crew_execution_id', $this->execution->id)
            ->where('title', $title)
            ->firstOrFail();
    }

    /** What ExecuteCrewJob does with resume: true. */
    private function resumeRun(): void
    {
        app(CrewOrchestrator::class)->resume(CrewExecution::query()->findOrFail($this->execution->id));
    }

    /** What the task and validation jobs do once a queued task passes QA. */
    private function finishTask(string $title): void
    {
        $task = $this->task($title);
        $this->assertSame(CrewTaskStatus::Assigned, $task->status, "{$title} was not queued");
        $task->update(['status' => CrewTaskStatus::Validated, 'output' => ['result' => "{$title} again"]]);

        app(CrewOrchestrator::class)->onTaskValidated(
            CrewExecution::query()->findOrFail($this->execution->id),
            $task,
        );
    }

    private function assertRunCompleted(): void
    {
        $execution = CrewExecution::query()->findOrFail($this->execution->id);
        $this->assertSame(CrewExecutionStatus::Completed, $execution->status);
        $this->assertSame(['result' => 'new final'], $execution->final_output);
    }
}
