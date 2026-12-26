<?php

namespace Tests\Feature\Jobs\Middleware;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Crew\Actions\ValidateTaskOutputAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Jobs\ValidateCrewTaskJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Crew\Services\CrewExecutionScope;
use App\Domain\Crew\Services\CrewOrchestrator;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\PlaybookStep;
use App\Domain\Experiment\Pipeline\ExecutePlaybookStepJob;
use App\Domain\Experiment\Pipeline\PlaybookExecutor;
use App\Domain\Shared\Actions\HaltTeamAgentsAction;
use App\Domain\Shared\Actions\ResumeTeamAgentsAction;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Services\LocalAgentDiscovery;
use App\Jobs\Middleware\CheckBudgetAvailable;
use App\Jobs\Middleware\CheckKillSwitch;
use App\Models\User;
use Closure;
use Illuminate\Bus\PendingBatch;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\BatchFake;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class CheckKillSwitchTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Crew $crew;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Kill Switch Team',
            'slug' => 'kill-switch-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);

        $coordinator = Agent::factory()->create(['team_id' => $this->team->id]);
        $qa = Agent::factory()->create(['team_id' => $this->team->id]);

        $this->crew = Crew::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'coordinator_agent_id' => $coordinator->id,
            'qa_agent_id' => $qa->id,
        ]);
    }

    private function makeExperiment(string $status): Experiment
    {
        return Experiment::create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'title' => 'Crew Experiment',
            'status' => $status,
            'track' => 'growth',
            'budget_cap_credits' => 0,
            'budget_spent_credits' => 0,
        ]);
    }

    private function makeExecution(string $status, ?Experiment $experiment = null): CrewExecution
    {
        return CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'experiment_id' => $experiment?->id,
            'goal' => 'Do the thing',
            'status' => $status,
            'config_snapshot' => [],
        ]);
    }

    private function makeTask(CrewExecution $execution, CrewTaskStatus $status): CrewTaskExecution
    {
        return CrewTaskExecution::create([
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->crew->coordinator_agent_id,
            'title' => 'Task 1',
            'description' => 'Task 1 description',
            'status' => $status,
            'depends_on' => [],
            'sort_order' => 1,
        ]);
    }

    /**
     * Runs a real crew job through the kill-switch and budget middlewares it declares,
     * with a queue job that must never be released.
     */
    private function runThroughMiddleware(ExecuteCrewTaskJob $job, Closure $handle): void
    {
        /** @var QueueJob&MockInterface $queueJob */
        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldNotReceive('release');
        $queueJob->shouldIgnoreMissing();
        $job->setJob($queueJob);

        (new Pipeline(app()))
            ->send($job)
            ->through([new CheckKillSwitch, new CheckBudgetAvailable])
            ->then($handle);
    }

    private function makeCrewJob(string $crewExecutionId): object
    {
        return new class($crewExecutionId)
        {
            public ?int $releasedWith = null;

            public function __construct(public readonly string $crewExecutionId) {}

            public function release(int $delay = 0): void
            {
                $this->releasedWith = $delay;
            }
        };
    }

    private function makeExperimentJob(string $experimentId): object
    {
        return new class($experimentId)
        {
            public ?int $releasedWith = null;

            public function __construct(public readonly string $experimentId) {}

            public function release(int $delay = 0): void
            {
                $this->releasedWith = $delay;
            }
        };
    }

    private function runMiddleware(object $job): bool
    {
        $called = false;
        (new CheckKillSwitch)->handle($job, function () use (&$called) {
            $called = true;
        });

        return $called;
    }

    public function test_skips_crew_job_when_linked_experiment_is_killed(): void
    {
        $execution = $this->makeExecution('executing', $this->makeExperiment('killed'));
        $job = $this->makeCrewJob($execution->id);

        $this->assertFalse($this->runMiddleware($job));
        $this->assertNull($job->releasedWith);
    }

    public function test_paused_linked_experiment_keeps_pre_change_behaviour(): void
    {
        // Undecided (owner): a paused experiment's crew job still runs, as before this
        // change. It is not released (its 1-2 attempts would run out), and the crew
        // execution's status is not changed.
        $execution = $this->makeExecution('executing', $this->makeExperiment('paused'));
        $job = $this->makeCrewJob($execution->id);

        $this->assertTrue($this->runMiddleware($job));
        $this->assertNull($job->releasedWith);
        $this->assertSame(CrewExecutionStatus::Executing, $execution->fresh()?->status);
    }

    public function test_skips_crew_job_when_execution_is_terminated(): void
    {
        $job = $this->makeCrewJob($this->makeExecution('terminated')->id);

        $this->assertFalse($this->runMiddleware($job));
        $this->assertNull($job->releasedWith);
    }

    public function test_skips_crew_job_when_execution_has_failed(): void
    {
        $job = $this->makeCrewJob($this->makeExecution('failed')->id);

        $this->assertFalse($this->runMiddleware($job));
        $this->assertNull($job->releasedWith);
    }

    public function test_passes_job_through_when_only_crew_execution_is_paused(): void
    {
        $job = $this->makeCrewJob($this->makeExecution('paused')->id);

        $this->assertTrue($this->runMiddleware($job));
        $this->assertNull($job->releasedWith);
    }

    public function test_paused_crew_task_job_through_middleware_is_requeued_on_resume(): void
    {
        $this->mock(ExecuteAgentAction::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('execute');
        });

        $execution = $this->makeExecution('paused');
        $execution->update(['config_snapshot' => ['process_type' => CrewProcessType::Sequential->value]]);
        $task = $this->makeTask($execution, CrewTaskStatus::Assigned);

        $job = new ExecuteCrewTaskJob(
            crewExecutionId: $execution->id,
            taskExecutionId: $task->id,
            teamId: $this->team->id,
        );
        $this->runThroughMiddleware($job, fn (ExecuteCrewTaskJob $j) => $j->handle(app(ExecuteAgentAction::class)));

        $this->assertSame(CrewTaskStatus::Pending, $task->fresh()?->status);

        // Resume: the task is Pending again, so the orchestrator dispatches it.
        Bus::fake();
        $fresh = CrewExecution::withoutGlobalScopes()->findOrFail($execution->id);
        $fresh->update(['status' => CrewExecutionStatus::Executing]);
        app(CrewOrchestrator::class)->dispatchSequential($fresh, new CrewExecutionScope($fresh));

        Bus::assertDispatched(ExecuteCrewTaskJob::class, fn (ExecuteCrewTaskJob $j) => $j->taskExecutionId === $task->id);
    }

    public function test_runs_executing_crew_job_without_experiment(): void
    {
        $job = $this->makeCrewJob($this->makeExecution('executing')->id);

        $this->assertTrue($this->runMiddleware($job));
    }

    public function test_runs_crew_job_with_running_experiment(): void
    {
        $execution = $this->makeExecution('executing', $this->makeExperiment('executing'));

        $this->assertTrue($this->runMiddleware($this->makeCrewJob($execution->id)));
    }

    public function test_runs_crew_job_with_unknown_execution(): void
    {
        $this->assertTrue($this->runMiddleware($this->makeCrewJob((string) Str::uuid7())));
    }

    public function test_experiment_job_behaviour_is_unchanged(): void
    {
        $this->assertTrue($this->runMiddleware($this->makeExperimentJob($this->makeExperiment('executing')->id)));
        $this->assertFalse($this->runMiddleware($this->makeExperimentJob($this->makeExperiment('killed')->id)));

        $paused = $this->makeExperimentJob($this->makeExperiment('paused')->id);
        $this->assertFalse($this->runMiddleware($paused));
        $this->assertSame(60, $paused->releasedWith);
    }

    private function haltTeam(): void
    {
        Bus::fake();
        Notification::fake();
        app(HaltTeamAgentsAction::class)->execute($this->team, $this->user);
    }

    public function test_halted_team_releases_experiment_job_of_running_experiment(): void
    {
        $this->haltTeam();

        // Started after the halt, so the halt did not pause it.
        $job = $this->makeExperimentJob($this->makeExperiment('executing')->id);

        $this->assertFalse($this->runMiddleware($job));
        $this->assertSame(60, $job->releasedWith);
    }

    public function test_halted_team_pauses_active_crew_execution_and_records_it(): void
    {
        $this->haltTeam();

        $execution = $this->makeExecution('executing');
        $job = $this->makeCrewJob($execution->id);

        $this->assertFalse($this->runMiddleware($job));

        $this->assertNull($job->releasedWith);
        $this->assertSame(CrewExecutionStatus::Paused, $execution->fresh()?->status);

        $entry = AuditEntry::withoutGlobalScopes()
            ->where('team_id', $this->team->id)
            ->where('event', 'team.agents_halted')
            ->sole();
        /** @var array<string, mixed> $properties */
        $properties = $entry->getAttribute('properties');
        $this->assertSame([$execution->id], $properties['paused_crew_execution_ids']);
    }

    public function test_halted_team_skips_crew_job_of_already_paused_execution(): void
    {
        $this->haltTeam();

        $execution = $this->makeExecution('paused');
        $job = $this->makeCrewJob($execution->id);

        $this->assertFalse($this->runMiddleware($job));
        $this->assertNull($job->releasedWith);
        $this->assertSame(CrewExecutionStatus::Paused, $execution->fresh()?->status);
    }

    public function test_halted_team_skips_crew_task_job_and_it_is_requeued_on_resume(): void
    {
        $this->haltTeam();

        $execution = $this->makeExecution('executing');
        $execution->update(['config_snapshot' => ['process_type' => CrewProcessType::Sequential->value]]);
        $task = $this->makeTask($execution, CrewTaskStatus::Assigned);

        $job = new ExecuteCrewTaskJob(
            crewExecutionId: $execution->id,
            taskExecutionId: $task->id,
            teamId: $this->team->id,
        );
        $handled = false;
        $this->runThroughMiddleware($job, function () use (&$handled) {
            $handled = true;
        });

        $this->assertFalse($handled);
        $this->assertSame(CrewExecutionStatus::Paused, $execution->fresh()?->status);
        $this->assertSame(CrewTaskStatus::Pending, $task->fresh()?->status);

        app(ResumeTeamAgentsAction::class)->execute($this->team, $this->user);

        $this->assertSame(CrewExecutionStatus::Executing, $execution->refresh()->status);
        Bus::assertDispatched(ExecuteCrewJob::class, fn (ExecuteCrewJob $j) => $j->crewExecutionId === $execution->id && $j->resume);

        // The task is Pending again, so the crew resume dispatches it.
        Bus::fake();
        app(CrewOrchestrator::class)->dispatchSequential($execution, new CrewExecutionScope($execution));
        Bus::assertDispatched(ExecuteCrewTaskJob::class, fn (ExecuteCrewTaskJob $j) => $j->taskExecutionId === $task->id);
    }

    public function test_halted_team_skips_qa_job_without_llm_call_and_resume_requeues_it(): void
    {
        $this->mock(ValidateTaskOutputAction::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('execute');
            $mock->shouldNotReceive('executeParallel');
        });
        $this->haltTeam();

        $execution = $this->makeExecution('executing');
        $task = $this->makeTask($execution, CrewTaskStatus::Completed);

        $job = new ValidateCrewTaskJob(
            crewExecutionId: $execution->id,
            taskExecutionId: $task->id,
            teamId: $this->team->id,
        );

        /** @var QueueJob&MockInterface $queueJob */
        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldNotReceive('release');
        $queueJob->shouldIgnoreMissing();
        $job->setJob($queueJob);

        $handled = false;
        (new CheckKillSwitch)->handle($job, function () use (&$handled) {
            $handled = true;
        });

        $this->assertFalse($handled);
        $this->assertSame(CrewExecutionStatus::Paused, $execution->fresh()?->status);
        $this->assertSame(CrewTaskStatus::Completed, $task->fresh()?->status);

        app(ResumeTeamAgentsAction::class)->execute($this->team, $this->user);

        Bus::assertDispatched(
            ValidateCrewTaskJob::class,
            fn (ValidateCrewTaskJob $j) => $j->taskExecutionId === $task->id && $j->crewExecutionId === $execution->id,
        );
    }

    public function test_jobs_run_again_after_the_halt_is_resumed(): void
    {
        $this->haltTeam();
        app(ResumeTeamAgentsAction::class)->execute($this->team, $this->user);

        $this->assertTrue($this->runMiddleware($this->makeExperimentJob($this->makeExperiment('executing')->id)));

        $execution = $this->makeExecution('executing');
        $this->assertTrue($this->runMiddleware($this->makeCrewJob($execution->id)));
        $this->assertSame(CrewExecutionStatus::Executing, $execution->fresh()?->status);
    }

    public function test_halt_of_another_team_does_not_affect_jobs(): void
    {
        $other = Team::factory()->create();
        Bus::fake();
        Notification::fake();
        app(HaltTeamAgentsAction::class)->execute($other, $this->user);

        $this->assertTrue($this->runMiddleware($this->makeExperimentJob($this->makeExperiment('executing')->id)));

        $execution = $this->makeExecution('executing');
        $this->assertTrue($this->runMiddleware($this->makeCrewJob($execution->id)));
        $this->assertSame(CrewExecutionStatus::Executing, $execution->fresh()?->status);
    }

    /**
     * @return array{ExecutePlaybookStepJob, PlaybookStep, BatchFake}
     */
    private function makeWaitingStepJob(Experiment $experiment): array
    {
        $step = PlaybookStep::create([
            'experiment_id' => $experiment->id,
            'order' => 1,
            'status' => 'pending',
            'error_message' => 'Waiting for Claude Code usage limit reset until 12:00 UTC (2026-01-10)',
            'error_metadata' => ['usage_limit_wait_token' => 'T'],
            'resume_at' => now()->addHour(),
        ]);

        $job = new ExecutePlaybookStepJob($step->id, $experiment->id, $this->team->id);
        $job->limitWaits = 1;
        $job->limitWaitToken = 'T';
        [, $batch] = $job->withFakeBatch();

        /** @var QueueJob&MockInterface $queueJob */
        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldNotReceive('release');
        $queueJob->shouldIgnoreMissing();
        $job->setJob($queueJob);

        return [$job, $step, $batch];
    }

    private function assertWaitDropped(ExecutePlaybookStepJob $job, PlaybookStep $step, BatchFake $batch): void
    {
        $this->assertFalse($this->runMiddleware($job));
        $this->assertTrue($batch->cancelled());

        $fresh = $step->fresh();
        $this->assertSame('pending', $fresh?->status);
        $this->assertNull($fresh->resume_at);
        $this->assertNull($fresh->error_message);
    }

    public function test_waiting_copy_of_a_paused_experiment_drops_itself(): void
    {
        $this->assertWaitDropped(...$this->makeWaitingStepJob($this->makeExperiment('paused')));
    }

    public function test_dropping_one_copy_lets_resume_dispatch_every_waiting_step_of_the_batch(): void
    {
        $experiment = $this->makeExperiment('paused');
        [$job, $dropped, $batch] = $this->makeWaitingStepJob($experiment);
        $dropped->update(['execution_mode' => 'parallel', 'group_id' => $groupId = (string) Str::uuid7()]);
        $sibling = PlaybookStep::create([
            'experiment_id' => $experiment->id,
            'order' => 2,
            'status' => 'pending',
            'execution_mode' => 'parallel',
            'group_id' => $groupId,
            'error_message' => 'Waiting for Claude Code usage limit reset until 13:00 UTC (2026-01-10)',
            'error_metadata' => ['usage_limit_wait_token' => 'S'],
            'resume_at' => now()->addHours(2),
        ]);

        $this->assertWaitDropped($job, $dropped, $batch);
        $this->assertNull($sibling->fresh()?->resume_at);
        $this->assertNull($sibling->fresh()?->error_message);

        $experiment->update(['status' => 'executing']);
        // Without the bridge, steps of one group run in one batch.
        $this->mock(LocalAgentDiscovery::class)->shouldReceive('isBridgeMode')->andReturn(false);
        Bus::fake();
        app(PlaybookExecutor::class)->execute($experiment);

        Bus::assertBatchCount(1);
        Bus::assertBatched(fn (PendingBatch $pending) => $pending->jobs->pluck('stepId')->all() === [$dropped->id, $sibling->id]);
    }

    public function test_redelivered_copy_of_a_completed_step_keeps_its_batch_during_a_pause(): void
    {
        [$job, $step, $batch] = $this->makeWaitingStepJob($this->makeExperiment('paused'));
        $step->update(['status' => 'completed', 'resume_at' => null, 'error_message' => null]);

        $this->assertFalse($this->runMiddleware($job));
        $this->assertFalse($batch->cancelled());
        $this->assertSame('completed', $step->fresh()?->status);
    }

    public function test_outdated_copy_is_not_released_during_a_pause(): void
    {
        [$job, $step, $batch] = $this->makeWaitingStepJob($this->makeExperiment('paused'));
        $step->update(['error_metadata' => ['usage_limit_wait_token' => 'NEWER']]);

        $this->assertFalse($this->runMiddleware($job));
        $this->assertTrue($batch->cancelled());
        $this->assertTrue($step->fresh()?->isWaitingForUsageLimit());
    }

    public function test_waiting_copy_of_a_halted_team_drops_itself(): void
    {
        $this->haltTeam();

        $this->assertWaitDropped(...$this->makeWaitingStepJob($this->makeExperiment('executing')));
    }

    public function test_waiting_copy_of_a_killed_experiment_does_not_run(): void
    {
        [$job, $step] = $this->makeWaitingStepJob($this->makeExperiment('killed'));

        $this->assertFalse($this->runMiddleware($job));
        $this->assertSame('pending', $step->fresh()?->status);
    }

    public function test_ordinary_step_job_of_a_paused_experiment_is_still_released(): void
    {
        $experiment = $this->makeExperiment('paused');
        $job = new ExecutePlaybookStepJob((string) Str::uuid7(), $experiment->id, $this->team->id);

        /** @var QueueJob&MockInterface $queueJob */
        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldReceive('release')->once()->with(60);
        $job->setJob($queueJob);

        $this->assertFalse($this->runMiddleware($job));
    }

    public function test_runs_job_without_experiment_or_crew_execution(): void
    {
        $job = new class
        {
            public string $someOtherProp = 'value';
        };

        $this->assertTrue($this->runMiddleware($job));
    }
}
