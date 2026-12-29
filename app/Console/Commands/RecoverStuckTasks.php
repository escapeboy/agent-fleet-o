<?php

namespace App\Console\Commands;

use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Jobs\CoordinatorDecisionJob;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Jobs\ValidateCrewTaskJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Crew\Notifications\StuckCrewExecutionNotification;
use App\Domain\Experiment\Actions\PauseExperimentAction;
use App\Domain\Experiment\Actions\TransitionExperimentAction;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Enums\ExperimentTaskStatus;
use App\Domain\Experiment\Enums\ExperimentTrack;
use App\Domain\Experiment\Enums\StageStatus;
use App\Domain\Experiment\Enums\StageType;
use App\Domain\Experiment\Events\StuckPatternDetected;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\ExperimentStage;
use App\Domain\Experiment\Models\ExperimentTask;
use App\Domain\Experiment\Models\PlaybookStep;
use App\Domain\Experiment\Notifications\StuckExperimentNotification;
use App\Domain\Experiment\Pipeline\CollectMetrics;
use App\Domain\Experiment\Pipeline\ExecutePlaybookStepJob;
use App\Domain\Experiment\Pipeline\RunEvaluationStage;
use App\Domain\Experiment\Pipeline\RunPlanningStage;
use App\Domain\Experiment\Pipeline\RunScoringStage;
use App\Domain\Experiment\Services\CheckpointManager;
use App\Domain\Experiment\Services\StuckDetector;
use App\Domain\Project\Actions\SyncProjectRunWithCrewExecutionAction;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Services\NotificationService;
use App\Models\GlobalSetting;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RecoverStuckTasks extends Command
{
    protected $signature = 'tasks:recover-stuck {--timeout=10 : Minutes after which a running task is considered stuck}';

    protected $description = 'Detect and recover experiment tasks and experiments stuck in processing states';

    /**
     * Map processing experiment states to the job class that should be re-dispatched.
     */
    private const STATE_JOB_MAP = [
        'scoring' => RunScoringStage::class,
        'planning' => RunPlanningStage::class,
        'collecting_metrics' => CollectMetrics::class,
        'evaluating' => RunEvaluationStage::class,
    ];

    public function handle(): int
    {
        $timeoutMinutes = (int) $this->option('timeout');
        $cutoff = now()->subMinutes($timeoutMinutes);

        $recovered = $this->recoverStuckTasks($cutoff);
        $resolved = $this->resolveStuckStages();
        $steps = $this->recoverStuckPlaybookSteps();
        $experiments = $this->recoverStuckExperiments();
        $patterns = $this->detectStuckPatterns();
        $runs = $this->syncStaleProjectRuns();
        $crewTasks = $this->recoverStuckCrewExecutions() + $this->recoverStalledCrewFlows();

        $this->info("Recovered {$recovered} stuck task(s), resolved {$resolved} stuck stage(s), {$steps} stuck step(s), {$experiments} stuck experiment(s), {$patterns} stuck pattern(s), {$runs} stale project run(s), {$crewTasks} stuck crew task(s).");

        return self::SUCCESS;
    }

    /**
     * Find crew tasks left in "running" by a dead worker while their execution is
     * still "executing". Re-dispatch only that task's job up to a limit, then put
     * the task back to pending, pause the execution and notify. Never re-runs the
     * whole crew or decomposes the goal again.
     */
    private function recoverStuckCrewExecutions(): int
    {
        if (! config('crew.recovery.enabled', true)) {
            return 0;
        }

        $stuckAfter = (int) config('crew.recovery.stuck_after_minutes', 15);
        $maxRetries = (int) config('crew.recovery.max_retry_attempts', 2);

        $stuckTasks = CrewTaskExecution::withoutGlobalScopes()
            ->where('status', CrewTaskStatus::Running)
            ->whereNull('external_agent_id')
            ->where('updated_at', '<', now()->subMinutes($stuckAfter))
            ->whereHas('crewExecution', function ($q) {
                $q->withoutGlobalScopes()->where('status', CrewExecutionStatus::Executing);
            })
            ->get();

        $recovered = 0;

        foreach ($stuckTasks as $stuckTask) {
            /** @var array{action: string, task: CrewTaskExecution, execution: CrewExecution, attempts: int, duration: string}|null $outcome */
            $outcome = DB::transaction(function () use ($stuckTask, $maxRetries) {
                $task = CrewTaskExecution::withoutGlobalScopes()->lockForUpdate()->find($stuckTask->id);
                if (! $task || $task->getAttribute('status') !== CrewTaskStatus::Running) {
                    return null;
                }

                $execution = CrewExecution::withoutGlobalScopes()->lockForUpdate()->find($task->crew_execution_id);
                if (! $execution || $execution->getAttribute('status') !== CrewExecutionStatus::Executing) {
                    return null;
                }

                $stuckDuration = $task->updated_at?->diffForHumans(now(), CarbonInterface::DIFF_ABSOLUTE) ?? 'unknown';
                $attempts = (int) $task->recovery_attempts;

                if ($attempts < $maxRetries) {
                    $attempts++;
                    // Assigned also refreshes updated_at, which restarts the stuck clock.
                    $task->update([
                        'recovery_attempts' => $attempts,
                        'status' => CrewTaskStatus::Assigned,
                    ]);

                    return ['action' => 'retry', 'task' => $task, 'execution' => $execution, 'attempts' => $attempts, 'duration' => $stuckDuration];
                }

                // Pending: resume() only dispatches ready pending tasks.
                $task->update([
                    'status' => CrewTaskStatus::Pending,
                    'error_message' => "Recovered by tasks:recover-stuck — worker stopped responding; execution paused after {$attempts} recovery attempts",
                ]);
                $execution->update(['status' => CrewExecutionStatus::Paused]);

                return ['action' => 'pause', 'task' => $task, 'execution' => $execution, 'attempts' => $attempts, 'duration' => $stuckDuration];
            });

            if ($outcome === null) {
                continue;
            }

            $task = $outcome['task'];
            $execution = $outcome['execution'];

            if ($outcome['action'] === 'retry') {
                ExecuteCrewTaskJob::dispatch(
                    crewExecutionId: $execution->id,
                    taskExecutionId: $task->id,
                    teamId: $execution->team_id,
                );

                Log::warning('RecoverStuckTasks: Re-dispatched stuck crew task', [
                    'crew_execution_id' => $execution->id,
                    'task_id' => $task->id,
                    'recovery_attempt' => $outcome['attempts'],
                    'stuck_duration' => $outcome['duration'],
                ]);
            } else {
                Log::warning('RecoverStuckTasks: Paused crew execution with stuck task', [
                    'crew_execution_id' => $execution->id,
                    'task_id' => $task->id,
                    'recovery_attempts' => $outcome['attempts'],
                    'stuck_duration' => $outcome['duration'],
                ]);

                try {
                    $this->notifyStuckCrewExecution($execution, $task, $outcome['attempts'], $outcome['duration']);
                } catch (\Throwable $e) {
                    Log::error('RecoverStuckTasks: Failed to notify about stuck crew execution', [
                        'crew_execution_id' => $execution->id,
                        'error' => $e->getMessage(),
                        'exception' => $e,
                    ]);
                }
            }

            $recovered++;
        }

        return $recovered;
    }

    /**
     * Recover runs whose coordinator or QA job failed for good (marked with
     * stalled_at by the job's failed() method). Dispatches only the missing step,
     * up to a limit, then pauses the run and notifies. Never decomposes the goal.
     */
    private function recoverStalledCrewFlows(): int
    {
        if (! config('crew.recovery.enabled', true)) {
            return 0;
        }

        $executing = fn ($q) => $q->withoutGlobalScopes()->where('status', CrewExecutionStatus::Executing);
        $awaitingQa = [CrewTaskStatus::Completed, CrewTaskStatus::NeedsRevision];
        $recovered = 0;

        // 1. The quality check of a finished task.
        $qaTasks = CrewTaskExecution::query()
            ->whereNotNull('stalled_at')
            ->whereIn('status', $awaitingQa)
            ->whereHas('crewExecution', $executing)
            ->get();

        foreach ($qaTasks as $qaTask) {
            $recovered += $this->recoverStalledQualityCheck($qaTask, $awaitingQa);
        }

        // 2. The coordinator decision.
        $runIds = CrewExecution::withoutGlobalScopes()
            ->where('status', CrewExecutionStatus::Executing)
            ->whereNotNull('stalled_at')
            ->pluck('id');

        foreach ($runIds as $runId) {
            $recovered += $this->recoverStalledCoordinator((string) $runId);
        }

        // 3. The continuation or synthesis that follows a quality check.
        $runIds = CrewTaskExecution::query()
            ->whereNotNull('stalled_at')
            ->whereNotIn('status', [...$awaitingQa, CrewTaskStatus::Assigned, CrewTaskStatus::Running])
            ->whereHas('crewExecution', $executing)
            ->distinct()
            ->pluck('crew_execution_id');

        foreach ($runIds as $runId) {
            $recovered += $this->recoverStalledContinuation((string) $runId, $awaitingQa);
        }

        return $recovered;
    }

    /**
     * @param  list<CrewTaskStatus>  $awaitingQa
     */
    private function recoverStalledQualityCheck(CrewTaskExecution $candidate, array $awaitingQa): int
    {
        $outcome = DB::transaction(function () use ($candidate, $awaitingQa) {
            $execution = $this->lockExecutingRun((string) $candidate->getAttribute('crew_execution_id'));
            $task = CrewTaskExecution::query()->lockForUpdate()->find($candidate->id);
            $stalledAt = $task?->getAttribute('stalled_at');

            if (! $execution || ! $task || ! $stalledAt instanceof CarbonInterface
                || ! in_array($task->getAttribute('status'), $awaitingQa, true)) {
                return null;
            }

            // Completed again after the failure: the marker belongs to an older attempt.
            $completedAt = $task->getAttribute('completed_at');
            if ($completedAt instanceof CarbonInterface && $completedAt->gt($stalledAt)) {
                $task->update(['stalled_at' => null]);

                return null;
            }

            $attempts = (int) $task->recovery_attempts;
            if ($attempts >= (int) config('crew.recovery.max_retry_attempts', 2)) {
                return $this->pauseStalledRun($execution, $task, $attempts, $stalledAt);
            }

            $task->update(['stalled_at' => null, 'recovery_attempts' => $attempts + 1]);

            return ['paused' => false, 'execution' => $execution, 'task' => $task, 'attempts' => $attempts + 1, 'stalledAt' => $stalledAt];
        });

        return $this->finishStallRecovery($outcome, 'quality check', fn (CrewExecution $execution) => ValidateCrewTaskJob::dispatch(
            $execution->id,
            $candidate->id,
            $execution->team_id,
        ));
    }

    private function recoverStalledCoordinator(string $runId): int
    {
        $outcome = DB::transaction(function () use ($runId) {
            $execution = $this->lockExecutingRun($runId);
            $stalledAt = $execution?->getAttribute('stalled_at');

            if (! $execution || ! $stalledAt instanceof CarbonInterface) {
                return null;
            }

            // A task in flight continues the run through its own callback.
            if ($this->hasTaskInFlight($execution)) {
                $execution->update(['stalled_at' => null]);

                return null;
            }

            $attempts = (int) $execution->getAttribute('recovery_attempts');
            if ($attempts >= (int) config('crew.recovery.max_retry_attempts', 2)) {
                return $this->pauseStalledRun($execution, null, $attempts, $stalledAt);
            }

            $execution->update(['stalled_at' => null, 'recovery_attempts' => $attempts + 1]);
            // The coordinator decides how the run continues, so it covers marked tasks too.
            $execution->taskExecutions()->whereNotNull('stalled_at')->update(['stalled_at' => null]);

            return ['paused' => false, 'execution' => $execution, 'task' => null, 'attempts' => $attempts + 1, 'stalledAt' => $stalledAt];
        });

        return $this->finishStallRecovery($outcome, 'coordinator decision', fn (CrewExecution $execution) => CoordinatorDecisionJob::dispatch(
            crewExecutionId: $execution->id,
            teamId: $execution->team_id,
        ));
    }

    /**
     * @param  list<CrewTaskStatus>  $awaitingQa
     */
    private function recoverStalledContinuation(string $runId, array $awaitingQa): int
    {
        $outcome = DB::transaction(function () use ($runId, $awaitingQa) {
            $execution = $this->lockExecutingRun($runId);
            if (! $execution) {
                return null;
            }

            $marked = CrewTaskExecution::query()
                ->where('crew_execution_id', $execution->id)
                ->whereNotNull('stalled_at')
                ->whereNotIn('status', [...$awaitingQa, CrewTaskStatus::Assigned, CrewTaskStatus::Running])
                ->lockForUpdate()
                ->get();
            $task = $marked->first();
            $stalledAt = $task?->getAttribute('stalled_at');

            if (! $task || ! $stalledAt instanceof CarbonInterface) {
                return null;
            }

            // Keep the markers while other work of the run may still continue it.
            $quietSince = now()->subMinutes((int) config('crew.recovery.flow_quiet_minutes', 30));
            if ($this->hasTaskInFlight($execution)
                || $execution->taskExecutions()->where('updated_at', '>', $quietSince)->exists()) {
                return null;
            }

            $attempts = (int) $execution->getAttribute('recovery_attempts');
            if ($attempts >= (int) config('crew.recovery.max_retry_attempts', 2)) {
                return $this->pauseStalledRun($execution, $task, $attempts, $stalledAt);
            }

            CrewTaskExecution::query()->whereKey($marked->modelKeys())->update(['stalled_at' => null]);
            $execution->update(['recovery_attempts' => $attempts + 1]);

            return ['paused' => false, 'execution' => $execution, 'task' => $task, 'attempts' => $attempts + 1, 'stalledAt' => $stalledAt];
        });

        // resume() continues the existing tasks, so the goal is never planned again.
        return $this->finishStallRecovery($outcome, 'continuing the run', fn (CrewExecution $execution) => ExecuteCrewJob::dispatch(
            $execution->id,
            $execution->team_id,
            resume: true,
        ));
    }

    private function lockExecutingRun(string $runId): ?CrewExecution
    {
        $execution = CrewExecution::withoutGlobalScopes()->lockForUpdate()->find($runId);

        return $execution?->getAttribute('status') === CrewExecutionStatus::Executing ? $execution : null;
    }

    private function hasTaskInFlight(CrewExecution $execution): bool
    {
        return $execution->taskExecutions()
            ->whereIn('status', [
                CrewTaskStatus::Assigned,
                CrewTaskStatus::Running,
                CrewTaskStatus::Completed,
                CrewTaskStatus::NeedsRevision,
            ])
            ->exists();
    }

    /**
     * Retry limit reached. Task markers stay so that a manual resume can use them.
     *
     * @return array{paused: bool, execution: CrewExecution, task: ?CrewTaskExecution, attempts: int, stalledAt: CarbonInterface}
     */
    private function pauseStalledRun(CrewExecution $execution, ?CrewTaskExecution $task, int $attempts, CarbonInterface $stalledAt): array
    {
        $execution->update(['status' => CrewExecutionStatus::Paused, 'stalled_at' => null]);

        return ['paused' => true, 'execution' => $execution, 'task' => $task, 'attempts' => $attempts, 'stalledAt' => $stalledAt];
    }

    /**
     * Runs after the commit: dispatch the missing step, or report the paused run.
     *
     * @param  array{paused: bool, execution: CrewExecution, task: ?CrewTaskExecution, attempts: int, stalledAt: CarbonInterface}|null  $outcome
     * @param  \Closure(CrewExecution): mixed  $dispatch
     */
    private function finishStallRecovery(?array $outcome, string $step, \Closure $dispatch): int
    {
        if ($outcome === null) {
            return 0;
        }

        $execution = $outcome['execution'];
        $context = [
            'crew_execution_id' => $execution->id,
            'task_id' => $outcome['task']?->id,
            'stalled_step' => $step,
            'recovery_attempts' => $outcome['attempts'],
        ];

        if (! $outcome['paused']) {
            $dispatch($execution);
            Log::warning('RecoverStuckTasks: Re-dispatched stalled crew step', $context);

            return 1;
        }

        Log::warning('RecoverStuckTasks: Paused crew execution with stalled step', $context);

        try {
            $duration = $outcome['stalledAt']->diffForHumans(now(), CarbonInterface::DIFF_ABSOLUTE);
            $this->notifyStuckCrewExecution($execution, $outcome['task'], $outcome['attempts'], $duration, $step);
        } catch (\Throwable $e) {
            Log::error('RecoverStuckTasks: Failed to notify about stuck crew execution', [
                'crew_execution_id' => $execution->id,
                'error' => $e->getMessage(),
                'exception' => $e,
            ]);
        }

        return 1;
    }

    private function notifyStuckCrewExecution(CrewExecution $execution, ?CrewTaskExecution $task, int $attempts, string $stuckDuration, ?string $stalledStep = null): void
    {
        $notification = new StuckCrewExecutionNotification($execution, $task, $attempts, $stuckDuration, $stalledStep);

        $creatorId = Crew::withoutGlobalScopes()->whereKey($execution->crew_id)->value('user_id');

        $recipients = [];

        $team = Team::find($execution->team_id);
        if ($team) {
            // A creator who left the team must not receive its run details.
            $creator = $creatorId ? User::find($creatorId) : null;
            if ($creator && ($team->owner_id === $creator->id || $creator->belongsToTeam($team))) {
                $recipients[] = $creator;
            }

            $admins = $team->users()
                ->wherePivotIn('role', [TeamRole::Owner->value, TeamRole::Admin->value])
                ->when($creatorId, fn ($q) => $q->where('users.id', '!=', $creatorId))
                ->get();

            foreach ($admins as $admin) {
                if ($admin instanceof User) {
                    $recipients[] = $admin;
                }
            }
        }

        // The run is paused already, so this alert is never retried: an error in one
        // channel or for one recipient must not block the others.
        foreach ($recipients as $recipient) {
            try {
                app(NotificationService::class)->notify(
                    userId: (string) $recipient->id,
                    teamId: (string) $execution->getAttribute('team_id'),
                    type: 'crew.stuck',
                    title: $notification->title(),
                    body: $notification->body(),
                    actionUrl: "/crews/{$execution->crew_id}",
                    data: $notification->toArray($recipient),
                    allowEmail: false,
                );
            } catch (\Throwable $e) {
                $this->logStuckAlertFailure($execution, $recipient, 'in_app/push', $e);
            }

            try {
                $recipient->notify($notification);
            } catch (\Throwable $e) {
                $this->logStuckAlertFailure($execution, $recipient, 'mail', $e);
            }
        }
    }

    private function logStuckAlertFailure(CrewExecution $execution, User $recipient, string $channel, \Throwable $e): void
    {
        Log::error('RecoverStuckTasks: Failed to notify about stuck crew execution', [
            'crew_execution_id' => $execution->id,
            'user_id' => $recipient->id,
            'channel' => $channel,
            'error' => $e->getMessage(),
            'exception' => $e,
        ]);
    }

    /**
     * Find tasks stuck in "running" or "queued" status beyond the timeout.
     */
    private function recoverStuckTasks(\DateTimeInterface $cutoff): int
    {
        // Website-build tasks get a longer timeout (30 min) due to sequential LLM page generation
        $websiteCutoff = now()->subMinutes(30);

        // Running tasks that started before the cutoff
        $stuckRunning = ExperimentTask::withoutGlobalScopes()
            ->where('status', ExperimentTaskStatus::Running)
            ->where(function ($q) use ($cutoff, $websiteCutoff) {
                $q->where(function ($q2) use ($cutoff) {
                    $q2->where('type', '!=', 'website_page')->where('started_at', '<', $cutoff);
                })->orWhere(function ($q2) use ($websiteCutoff) {
                    $q2->where('type', 'website_page')->where('started_at', '<', $websiteCutoff);
                });
            })
            ->get();

        foreach ($stuckRunning as $task) {
            $task->update([
                'status' => ExperimentTaskStatus::Failed,
                'error' => 'Recovered by tasks:recover-stuck — task exceeded timeout without completing',
                'completed_at' => now(),
            ]);

            Log::warning('RecoverStuckTasks: Marked stuck running task as failed', [
                'task_id' => $task->id,
                'experiment_id' => $task->experiment_id,
                'name' => $task->name,
                'started_at' => $task->started_at,
            ]);
        }

        // Queued tasks created before the cutoff that were never picked up
        $stuckQueued = ExperimentTask::withoutGlobalScopes()
            ->where('status', ExperimentTaskStatus::Queued)
            ->where('created_at', '<', $cutoff)
            ->get();

        foreach ($stuckQueued as $task) {
            $task->update([
                'status' => ExperimentTaskStatus::Failed,
                'error' => 'Recovered by tasks:recover-stuck — task was queued but never started',
                'completed_at' => now(),
            ]);

            Log::warning('RecoverStuckTasks: Marked stuck queued task as failed', [
                'task_id' => $task->id,
                'experiment_id' => $task->experiment_id,
                'name' => $task->name,
            ]);
        }

        return $stuckRunning->count() + $stuckQueued->count();
    }

    /**
     * Find building stages stuck in "running" where all tasks are terminal.
     * This happens when the batch callbacks fail to fire (e.g., batch_id lost).
     */
    private function resolveStuckStages(): int
    {
        $stuckStages = ExperimentStage::withoutGlobalScopes()
            ->where('stage', 'building')
            ->where('status', StageStatus::Running)
            ->get();

        $resolved = 0;

        foreach ($stuckStages as $stage) {
            $tasks = ExperimentTask::withoutGlobalScopes()
                ->where('experiment_id', $stage->experiment_id)
                ->where('stage', 'building')
                ->get();

            if ($tasks->isEmpty()) {
                continue;
            }

            // Check if all tasks are in a terminal state
            $allTerminal = $tasks->every(fn ($t) => in_array($t->status, [
                ExperimentTaskStatus::Completed,
                ExperimentTaskStatus::Failed,
                ExperimentTaskStatus::Skipped,
            ]));

            if (! $allTerminal) {
                // Check if the batch still exists and has pending work
                $batchId = $stage->output_snapshot['batch_id'] ?? null;
                if ($batchId) {
                    $batch = Bus::findBatch($batchId);
                    if ($batch && ! $batch->finished()) {
                        continue; // Batch is still running, skip
                    }
                }

                // No batch or batch finished — but tasks aren't terminal.
                // This shouldn't happen after recoverStuckTasks runs, so skip for now.
                continue;
            }

            // All tasks are terminal — determine outcome
            $failedCount = $tasks->where('status', ExperimentTaskStatus::Failed)->count();
            $completedCount = $tasks->where('status', ExperimentTaskStatus::Completed)->count();

            // Skip any remaining pending/queued tasks
            ExperimentTask::withoutGlobalScopes()
                ->where('experiment_id', $stage->experiment_id)
                ->where('stage', 'building')
                ->whereIn('status', [ExperimentTaskStatus::Pending, ExperimentTaskStatus::Queued])
                ->update([
                    'status' => ExperimentTaskStatus::Skipped,
                    'error' => 'Skipped by recovery — stage resolved',
                    'completed_at' => now(),
                ]);

            if ($failedCount === 0) {
                // All completed — stage succeeded
                $builtArtifacts = $tasks->where('status', ExperimentTaskStatus::Completed)
                    ->map(fn ($t) => $t->output_data)
                    ->filter()
                    ->values()
                    ->toArray();

                $stage->update([
                    'status' => StageStatus::Completed,
                    'completed_at' => now(),
                    'duration_ms' => $stage->started_at ? (int) $stage->started_at->diffInMilliseconds(now()) : null,
                    'output_snapshot' => array_merge($stage->output_snapshot ?? [], [
                        'artifacts_built' => $builtArtifacts,
                        'recovered_by' => 'tasks:recover-stuck',
                    ]),
                ]);

                $this->transitionExperiment($stage->experiment_id, ExperimentStatus::Building, ExperimentStatus::AwaitingApproval, "All {$completedCount} artifacts built (recovered by scheduler)");
            } else {
                // Some failed — stage failed
                $stage->update([
                    'status' => StageStatus::Failed,
                    'completed_at' => now(),
                    'duration_ms' => $stage->started_at ? (int) $stage->started_at->diffInMilliseconds(now()) : null,
                    'output_snapshot' => array_merge($stage->output_snapshot ?? [], [
                        'error' => "{$failedCount} artifact(s) failed to build",
                        'recovered_by' => 'tasks:recover-stuck',
                    ]),
                ]);

                $this->transitionExperiment($stage->experiment_id, ExperimentStatus::Building, ExperimentStatus::BuildingFailed, "{$failedCount} artifact(s) failed (recovered by scheduler)");
            }

            Log::info('RecoverStuckTasks: Resolved stuck building stage', [
                'experiment_id' => $stage->experiment_id,
                'completed' => $completedCount,
                'failed' => $failedCount,
            ]);

            $resolved++;
        }

        return $resolved;
    }

    /**
     * Find playbook steps stuck in "running" using heartbeat-aware detection.
     */
    private function recoverStuckPlaybookSteps(): int
    {
        $heartbeatStale = now()->subMinutes(2);
        $noHeartbeatStale = now()->subMinutes(5);

        $stuckSteps = PlaybookStep::withoutGlobalScopes()
            ->where('status', 'running')
            ->where(function ($query) use ($heartbeatStale, $noHeartbeatStale) {
                $query
                    ->where(function ($q) use ($heartbeatStale) {
                        $q->whereNotNull('last_heartbeat_at')
                            ->where('last_heartbeat_at', '<', $heartbeatStale);
                    })
                    ->orWhere(function ($q) use ($noHeartbeatStale) {
                        $q->whereNull('last_heartbeat_at')
                            ->where('started_at', '<', $noHeartbeatStale);
                    });
            })
            ->get();

        $recovered = 0;
        $checkpointManager = app(CheckpointManager::class);

        foreach ($stuckSteps as $step) {
            if ($step->hasCheckpoint()) {
                $step->update([
                    'status' => 'pending',
                    'worker_id' => null,
                ]);

                $checkpointManager->writeCheckpoint($step->id, [
                    'phase' => 'recovered',
                    'recovered_at' => now()->toIso8601String(),
                    'previous_worker' => $step->worker_id,
                ]);

                ExecutePlaybookStepJob::dispatch($step->id, $step->experiment_id, $step->experiment?->team_id)
                    ->onQueue('ai-calls');

                Log::info('RecoverStuckTasks: Re-dispatched stuck playbook step with checkpoint', [
                    'step_id' => $step->id,
                    'experiment_id' => $step->experiment_id,
                    'last_heartbeat_at' => $step->last_heartbeat_at,
                ]);
            } else {
                $step->update([
                    'status' => 'failed',
                    'error_message' => 'Recovered by tasks:recover-stuck — step exceeded timeout without heartbeat or checkpoint',
                    'completed_at' => now(),
                    'worker_id' => null,
                ]);

                Log::warning('RecoverStuckTasks: Marked stuck playbook step as failed (no checkpoint)', [
                    'step_id' => $step->id,
                    'experiment_id' => $step->experiment_id,
                    'started_at' => $step->started_at,
                ]);
            }

            $recovered++;
        }

        return $recovered;
    }

    /**
     * Detect experiments stuck in processing states beyond configurable timeouts.
     *
     * Escalation ladder:
     * 1. Auto-retry (attempts 1-2): Re-dispatch the stage job
     * 2. Notify (attempt 3+): Send notification to experiment creator + team admins
     * 3. Auto-pause (attempt 4+): Transition experiment to Paused
     */
    private function recoverStuckExperiments(): int
    {
        if (! config('experiments.recovery.enabled', true)) {
            return 0;
        }

        $timeouts = config('experiments.recovery.timeouts', []);
        $maxAttempts = config('experiments.recovery.max_recovery_attempts', 4);
        $notifyAfter = config('experiments.recovery.notify_after_attempts', 3);
        $pauseAfter = config('experiments.recovery.pause_after_attempts', 4);

        $processingStates = [
            ExperimentStatus::Scoring,
            ExperimentStatus::Planning,
            ExperimentStatus::Building,
            ExperimentStatus::Executing,
            ExperimentStatus::CollectingMetrics,
            ExperimentStatus::Evaluating,
        ];

        $recovered = 0;

        foreach ($processingStates as $state) {
            $timeoutSeconds = $timeouts[$state->value] ?? 900; // Default 15 min
            $cutoff = now()->subSeconds($timeoutSeconds);

            $query = Experiment::withoutGlobalScopes()
                ->where('status', $state)
                ->where('updated_at', '<', $cutoff);

            // Debug-track building experiments run bridge agents for up to 90 min;
            // exclude them from the standard 15-min timeout and handle separately below.
            if ($state === ExperimentStatus::Building) {
                $query->where('track', '!=', ExperimentTrack::Debug->value);
            }

            $stuckExperiments = $query->get();

            foreach ($stuckExperiments as $experiment) {
                if ($state === ExperimentStatus::Executing && $this->isWaitingForUsageLimit($experiment)) {
                    continue;
                }

                $recovered += $this->handleStuckExperiment(
                    $experiment,
                    $state,
                    $maxAttempts,
                    $notifyAfter,
                    $pauseAfter,
                );
            }
        }

        // Debug-track building experiments: fail after 90 min if the bridge agent
        // never called experiment_complete_building.
        $debugBuildingCutoff = now()->subMinutes(90);
        $stuckDebugBuilding = Experiment::withoutGlobalScopes()
            ->where('status', ExperimentStatus::Building)
            ->where('track', ExperimentTrack::Debug->value)
            ->where('updated_at', '<', $debugBuildingCutoff)
            ->get();

        foreach ($stuckDebugBuilding as $experiment) {
            $this->transitionExperiment(
                $experiment->id,
                ExperimentStatus::Building,
                ExperimentStatus::BuildingFailed,
                'Debug-track agent timed out after 90 minutes without signaling completion',
            );

            // Close the building stage too — otherwise it lingers as a
            // status=running row forever and inflates the stuck_experiments
            // alert metric (orphaned stage on a now-terminal experiment).
            ExperimentStage::withoutGlobalScopes()
                ->where('experiment_id', $experiment->id)
                ->where('stage', StageType::Building)
                ->whereIn('status', [StageStatus::Running, StageStatus::Pending])
                ->update([
                    'status' => StageStatus::Failed,
                    'completed_at' => now(),
                    'updated_at' => now(),
                ]);

            $recovered++;
        }

        return $recovered;
    }

    private function isWaitingForUsageLimit(Experiment $experiment): bool
    {
        return PlaybookStep::where('experiment_id', $experiment->id)
            ->where('status', 'pending')
            ->whereNotNull('resume_at')
            ->get()
            ->contains(fn (PlaybookStep $step) => $step->isWaitingForUsageLimit());
    }

    private function handleStuckExperiment(
        Experiment $experiment,
        ExperimentStatus $state,
        int $maxAttempts,
        int $notifyAfter,
        int $pauseAfter,
    ): int {
        // Use lockForUpdate to prevent race conditions with normal pipeline
        return DB::transaction(function () use ($experiment, $state, $notifyAfter, $pauseAfter) {
            $fresh = Experiment::withoutGlobalScopes()->lockForUpdate()->find($experiment->id);
            if (! $fresh || $fresh->status !== $state) {
                return 0; // State changed since detection
            }

            // Find or get the latest stage for this experiment in the current state
            $stage = ExperimentStage::withoutGlobalScopes()
                ->where('experiment_id', $fresh->id)
                ->where('stage', $state->value)
                ->orderByDesc('iteration')
                ->first();

            if ($stage) {
                $attempts = $stage->recovery_attempts + 1;
                $stage->update([
                    'recovery_attempts' => $attempts,
                    'last_recovery_at' => now(),
                    'recovery_reason' => 'timeout',
                ]);
            } else {
                // No stage record exists (e.g. executing state where bridge was disconnected
                // before any stage was created). Track attempts in experiment.meta so the
                // escalation ladder works correctly across repeated invocations.
                $attempts = (int) ($fresh->meta['recovery_attempts'] ?? 0) + 1;
                $fresh->withoutTimestamps(function () use ($fresh, $attempts) {
                    $fresh->update(['meta->recovery_attempts' => $attempts]);
                });
            }

            $stuckDuration = $fresh->updated_at->diffForHumans(now(), true);

            Log::warning('RecoverStuckTasks: Detected stuck experiment', [
                'experiment_id' => $fresh->id,
                'state' => $state->value,
                'recovery_attempt' => $attempts,
                'stuck_duration' => $stuckDuration,
            ]);

            // Escalation ladder
            if ($attempts >= $pauseAfter) {
                // Step 3: Auto-pause
                $this->pauseStuckExperiment($fresh, $state, $attempts, $stuckDuration);
            } elseif ($attempts >= $notifyAfter) {
                // Step 2: Notify + retry
                $this->notifyStuckExperiment($fresh, $attempts, $state->value, $stuckDuration);
                $this->retryStuckExperiment($fresh, $state);
            } else {
                // Step 1: Silent retry
                $this->retryStuckExperiment($fresh, $state);
            }

            return 1;
        });
    }

    private function retryStuckExperiment(Experiment $experiment, ExperimentStatus $state): void
    {
        $jobClass = self::STATE_JOB_MAP[$state->value] ?? null;

        if ($jobClass) {
            // For states with direct job mapping, re-dispatch
            $jobClass::dispatch($experiment->id, $experiment->team_id);

            Log::info('RecoverStuckTasks: Re-dispatched stage job for stuck experiment', [
                'experiment_id' => $experiment->id,
                'state' => $state->value,
                'job' => class_basename($jobClass),
            ]);
        } elseif ($state === ExperimentStatus::Building) {
            // Building is handled by resolveStuckStages, skip here
            Log::debug('RecoverStuckTasks: Building state handled by resolveStuckStages', [
                'experiment_id' => $experiment->id,
            ]);
        } elseif ($state === ExperimentStatus::Executing) {
            // Executing may use playbooks — handled by recoverStuckPlaybookSteps.
            // Do NOT touch() here: without a stage record there is nothing to redispatch,
            // and touching would reset updated_at → the recovery_attempt counter in meta
            // would never persist long enough to trigger auto-pause.
            Log::debug('RecoverStuckTasks: Executing state handled by recoverStuckPlaybookSteps', [
                'experiment_id' => $experiment->id,
            ]);

            return;
        }

        // Touch updated_at to reset the timeout clock so the re-dispatched job
        // has a fresh window before being considered stuck again.
        $experiment->touch();
    }

    private function notifyStuckExperiment(Experiment $experiment, int $attempts, string $stuckState, string $stuckDuration): void
    {
        $notification = new StuckExperimentNotification($experiment, $attempts, $stuckState, $stuckDuration);

        // Notify experiment creator
        if ($experiment->user_id) {
            $creator = User::find($experiment->user_id);
            $creator?->notify($notification);
        }

        // Notify team admins and owner
        $team = $experiment->team ?? Team::find($experiment->team_id);
        if ($team) {
            $admins = $team->users()
                ->wherePivotIn('role', [TeamRole::Owner->value, TeamRole::Admin->value])
                ->where('id', '!=', $experiment->user_id) // Don't double-notify creator
                ->get();

            foreach ($admins as $admin) {
                $admin->notify($notification);
            }
        }
    }

    private function pauseStuckExperiment(Experiment $experiment, ExperimentStatus $state, int $attempts, string $stuckDuration): void
    {
        // Send final notification before pausing
        $this->notifyStuckExperiment($experiment, $attempts, $state->value, $stuckDuration);

        try {
            app(PauseExperimentAction::class)->execute(
                experiment: $experiment,
                reason: "Auto-paused after {$attempts} recovery attempts — stuck in {$state->value} for {$stuckDuration}",
            );

            Log::warning('RecoverStuckTasks: Auto-paused stuck experiment', [
                'experiment_id' => $experiment->id,
                'state' => $state->value,
                'recovery_attempts' => $attempts,
            ]);
        } catch (\Throwable $e) {
            Log::error('RecoverStuckTasks: Failed to auto-pause experiment', [
                'experiment_id' => $experiment->id,
                'error' => $e->getMessage(),
                'exception' => $e,
            ]);
        }
    }

    /** Active crew project runs whose crew execution has already ended. */
    private function syncStaleCrewProjectRuns(): int
    {
        $executions = CrewExecution::withoutGlobalScopes()
            ->whereIn('status', [
                CrewExecutionStatus::Completed->value,
                CrewExecutionStatus::Failed->value,
                CrewExecutionStatus::Terminated->value,
            ])
            ->whereIn('id', ProjectRun::withoutGlobalScopes()
                ->whereIn('status', [ProjectRunStatus::Running->value, ProjectRunStatus::Pending->value])
                ->whereNotNull('crew_execution_id')
                ->select('crew_execution_id'))
            ->get();

        $synced = 0;

        foreach ($executions as $execution) {
            if (app(SyncProjectRunWithCrewExecutionAction::class)->execute($execution)) {
                Log::warning('RecoverStuckTasks: Synced stale project run with ended crew execution', [
                    'crew_execution_id' => $execution->id,
                ]);
                $synced++;
            }
        }

        return $synced;
    }

    /**
     * Find project runs stuck in "running" whose linked experiment has reached a terminal state.
     * This handles cases where the experiment was killed/completed directly (bypassing the
     * SyncProjectStatusOnRunComplete listener) or where the listener failed silently.
     */
    private function syncStaleProjectRuns(): int
    {
        $terminalStates = array_map(fn ($s) => $s->value, ExperimentStatus::terminalStates());

        $staleRuns = ProjectRun::withoutGlobalScopes()
            ->whereIn('status', [ProjectRunStatus::Running->value, ProjectRunStatus::Pending->value])
            ->whereNotNull('experiment_id')
            ->whereHas('experiment', function ($q) use ($terminalStates) {
                $q->withoutGlobalScopes()->whereIn('status', $terminalStates);
            })
            ->with(['experiment' => fn ($q) => $q->withoutGlobalScopes()])
            ->get();

        $synced = $this->syncStaleCrewProjectRuns();

        foreach ($staleRuns as $run) {
            $expStatus = $run->experiment?->status;

            if (! $expStatus) {
                continue;
            }

            $newRunStatus = match ($expStatus) {
                ExperimentStatus::Completed => ProjectRunStatus::Completed,
                ExperimentStatus::Killed, ExperimentStatus::Discarded => ProjectRunStatus::Failed,
                ExperimentStatus::Expired => ProjectRunStatus::Cancelled,
                default => ProjectRunStatus::Failed,
            };

            $run->update([
                'status' => $newRunStatus,
                'completed_at' => $run->experiment->updated_at ?? now(),
                'error_message' => "Synced by tasks:recover-stuck — experiment reached {$expStatus->value} without updating run",
            ]);

            Log::warning('RecoverStuckTasks: Synced stale project run with terminal experiment', [
                'run_id' => $run->id,
                'run_status_was' => $run->getOriginal('status'),
                'experiment_status' => $expStatus->value,
                'new_run_status' => $newRunStatus->value,
            ]);

            $synced++;
        }

        return $synced;
    }

    /**
     * Run sliding-window pattern analysis on active experiments to detect
     * stuck patterns that simple timeouts miss (oscillations, loops, stalls, budget drain).
     */
    private function detectStuckPatterns(): int
    {
        $stuckEnabled = GlobalSetting::get('ai_routing.stuck_detection_enabled') ?? config('ai_routing.stuck_detection.enabled', true);
        if (! $stuckEnabled) {
            return 0;
        }

        $detector = app(StuckDetector::class);

        $activeExperiments = Experiment::withoutGlobalScopes()
            ->whereNotIn('status', array_map(
                fn (ExperimentStatus $s) => $s->value,
                [...ExperimentStatus::terminalStates(), ExperimentStatus::Paused],
            ))
            ->get();

        $detected = 0;

        foreach ($activeExperiments as $experiment) {
            $pattern = $detector->analyze($experiment);

            if ($pattern === null) {
                continue;
            }

            $details = $detector->getDetails($experiment, $pattern);

            Log::warning('StuckDetector: pattern detected', [
                'experiment_id' => $experiment->id,
                'pattern' => $pattern->value,
                'severity' => $pattern->severity(),
                'action' => $pattern->defaultAction(),
            ]);

            event(new StuckPatternDetected(
                experimentId: $experiment->id,
                pattern: $pattern,
                severity: $pattern->severity(),
                details: $details,
            ));

            $detected++;
        }

        return $detected;
    }

    private function transitionExperiment(string $experimentId, ExperimentStatus $expectedState, ExperimentStatus $toState, string $reason): void
    {
        $experiment = Experiment::withoutGlobalScopes()->find($experimentId);
        if (! $experiment || $experiment->status !== $expectedState) {
            return;
        }

        try {
            app(TransitionExperimentAction::class)->execute(
                experiment: $experiment,
                toState: $toState,
                reason: $reason,
            );
        } catch (\Throwable $e) {
            Log::error('RecoverStuckTasks: Failed to transition experiment', [
                'experiment_id' => $experimentId,
                'to_state' => $toState->value,
                'error' => $e->getMessage(),
                'exception' => $e,
            ]);
        }
    }
}
