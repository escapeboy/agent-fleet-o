<?php

namespace App\Domain\Crew\Actions;

use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Audit\Services\OcsfMapper;
use App\Domain\Budget\Services\BudgetCapPermission;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Jobs\ValidateCrewTaskJob;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Project\Actions\SyncProjectRunWithCrewExecutionAction;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class ResumeFailedCrewExecutionAction
{
    /**
     * Process types whose failed runs can be continued: their resume path
     * dispatches pending tasks again. Fanout and chat-room runs cannot.
     */
    private const RESUMABLE_PROCESS_TYPES = [
        CrewProcessType::Sequential,
        CrewProcessType::Parallel,
        CrewProcessType::Hierarchical,
        CrewProcessType::SelfClaim,
        CrewProcessType::Adversarial,
    ];

    /** Task statuses that run again from the start after a resume. */
    private const RESET_TASK_STATUSES = [
        CrewTaskStatus::Failed,
        CrewTaskStatus::QaFailed,
        CrewTaskStatus::Running,
        CrewTaskStatus::Assigned,
        CrewTaskStatus::NeedsRevision,
    ];

    /**
     * Continue a failed crew run from its saved state: validated tasks keep their
     * output, unfinished and failed tasks go back to pending, and the orchestrator
     * resumes the same execution without re-planning.
     *
     * A run that reached its credit cap resumes only with a higher $newCap, which
     * the $actor must be allowed to set. The cap applies to this run only.
     *
     * @throws InvalidCrewExecutionStateException
     * @throws AuthorizationException
     */
    public function execute(CrewExecution $execution, ?int $newCap = null, ?User $actor = null): CrewExecution
    {
        if ($newCap !== null && ! BudgetCapPermission::canChange($actor, $execution->team_id)) {
            throw new AuthorizationException(BudgetCapPermission::DENIED_MESSAGE);
        }

        if (! self::supportsProcessType($execution)) {
            throw new InvalidCrewExecutionStateException(
                'Failed runs of this process type cannot be resumed; start a new run.',
            );
        }

        DB::transaction(function () use ($execution, $newCap, $actor): void {
            $current = CrewExecution::withoutGlobalScopes()
                ->whereKey($execution->id)
                ->lockForUpdate()
                ->first();

            $isFailed = $current?->getAttribute('status') === CrewExecutionStatus::Failed;
            $oldCap = (int) $current?->getAttribute('max_credits_per_run');
            $spent = (int) $current?->getAttribute('total_cost_credits');

            // The orchestrator's budget guard would fail the run again at once, after
            // the reset below had already discarded the failed tasks' state.
            if ($isFailed && $newCap === null && $current->runBudgetExceeded()) {
                throw new InvalidCrewExecutionStateException(
                    'This run reached its credit cap; the cap must be raised to resume it.',
                );
            }

            if ($isFailed && $newCap !== null) {
                if (! $current->runBudgetExceeded()) {
                    throw new InvalidCrewExecutionStateException(
                        'This run has not reached its credit cap, so the cap cannot be changed.',
                    );
                }

                if ($newCap <= $spent) {
                    throw new InvalidCrewExecutionStateException(
                        "The new cap must be greater than the {$spent} credits already spent.",
                    );
                }
            }

            // A job of the resumed run would be dropped again while the budget problem lasts.
            $blockReason = $current?->getAttribute('status') === CrewExecutionStatus::Failed
                ? $current->budgetBlockReason()
                : null;

            if ($blockReason !== null) {
                throw new InvalidCrewExecutionStateException($blockReason->resumeRefusedMessage());
            }

            $metadata = $current?->getAttribute('error_metadata');
            $metadata = is_array($metadata) ? $metadata : [];
            $metadata['resumed_after_failure'] = [
                'previous_error' => $current?->error_message,
                'previous_reason' => $metadata['reason'] ?? null,
                'resumed_at' => now()->toIso8601String(),
            ];
            unset($metadata['reason'], $metadata['spent'], $metadata['cap'], $metadata['balance']);

            $changes = [
                'status' => CrewExecutionStatus::Executing->value,
                'error_message' => null,
                'completed_at' => null,
                'duration_ms' => null,
                'error_metadata' => json_encode($metadata),
                'stalled_at' => null,
                'recovery_attempts' => 0,
            ];

            if ($newCap !== null) {
                $changes['max_credits_per_run'] = $newCap;
            }

            $updated = CrewExecution::withoutGlobalScopes()
                ->whereKey($execution->id)
                ->where('status', CrewExecutionStatus::Failed->value)
                ->update($changes);

            if ($updated === 0) {
                $status = $current?->getRawOriginal('status');
                $status = is_string($status) ? $status : 'unknown';

                throw new InvalidCrewExecutionStateException(
                    "Cannot resume execution in status '{$status}'. Only failed executions can be resumed this way.",
                );
            }

            if ($newCap !== null) {
                $ocsf = OcsfMapper::classify('crew.execution_cap_raised');
                AuditEntry::create([
                    'team_id' => $execution->team_id,
                    'user_id' => $actor?->id,
                    'event' => 'crew.execution_cap_raised',
                    'ocsf_class_uid' => $ocsf['class_uid'],
                    'ocsf_severity_id' => $ocsf['severity_id'],
                    'subject_type' => CrewExecution::class,
                    'subject_id' => $execution->id,
                    'properties' => [
                        'old_cap' => $oldCap,
                        'new_cap' => $newCap,
                        'spent' => $spent,
                    ],
                    'created_at' => now(),
                ]);
            }

            CrewTaskExecution::query()
                ->where('crew_execution_id', $execution->id)
                ->whereIn('status', array_map(fn (CrewTaskStatus $s) => $s->value, self::RESET_TASK_STATUSES))
                ->update([
                    'status' => CrewTaskStatus::Pending->value,
                    'attempt_number' => 1,
                    'recovery_attempts' => 0,
                    'output' => null,
                    'error_message' => null,
                    'started_at' => null,
                    'completed_at' => null,
                ]);

            // QA is queued for every completed task below, so no stall marker is left to recover.
            CrewTaskExecution::query()
                ->where('crew_execution_id', $execution->id)
                ->whereNotNull('stalled_at')
                ->update(['stalled_at' => null]);
        });

        // Before any job is queued, so the project run is open again when the run ends.
        app(SyncProjectRunWithCrewExecutionAction::class)->execute($execution);

        // A completed task was waiting for QA; its validation job may have died with the worker.
        $awaitingQa = CrewTaskExecution::query()
            ->where('crew_execution_id', $execution->id)
            ->where('status', CrewTaskStatus::Completed->value)
            ->pluck('id');

        foreach ($awaitingQa as $taskId) {
            ValidateCrewTaskJob::dispatch($execution->id, (string) $taskId, $execution->team_id);
        }

        ExecuteCrewJob::dispatch($execution->id, $execution->team_id, resume: true);

        activity()
            ->performedOn($execution)
            ->log('crew.execution_resumed_after_failure');

        return $execution->refresh();
    }

    /**
     * Whether a failed run of this execution can be resumed: it is Failed, its process
     * type is resumable, its run credit cap is not reached and no experiment cap or
     * empty credit balance blocks it.
     */
    public static function canResume(CrewExecution $execution): bool
    {
        return $execution->getAttribute('status') === CrewExecutionStatus::Failed
            && self::supportsProcessType($execution)
            && ! $execution->runBudgetExceeded()
            && $execution->budgetBlockReason() === null;
    }

    /**
     * Whether a failed run that reached its credit cap can be resumed with a higher
     * cap. Says nothing about who may change the cap.
     */
    public static function canRaiseCapAndResume(CrewExecution $execution): bool
    {
        return $execution->getAttribute('status') === CrewExecutionStatus::Failed
            && self::supportsProcessType($execution)
            && $execution->runBudgetExceeded()
            && $execution->budgetBlockReason() === null;
    }

    private static function supportsProcessType(CrewExecution $execution): bool
    {
        $snapshot = $execution->getAttribute('config_snapshot');
        $rawType = is_array($snapshot) ? ($snapshot['process_type'] ?? null) : null;
        $processType = is_string($rawType) ? CrewProcessType::tryFrom($rawType) : null;

        return $processType !== null && in_array($processType, self::RESUMABLE_PROCESS_TYPES, true);
    }
}
