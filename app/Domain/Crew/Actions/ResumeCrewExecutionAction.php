<?php

namespace App\Domain\Crew\Actions;

use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Jobs\ValidateCrewTaskJob;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ResumeCrewExecutionAction
{
    /**
     * Resume a paused crew run: set it to executing and queue the orchestrator
     * to continue the existing pending tasks without re-planning. Tasks whose
     * quality check failed for good get it queued again.
     *
     * @throws InvalidCrewExecutionStateException
     */
    public function execute(CrewExecution $execution): CrewExecution
    {
        /** @var list<string>|null $awaitingQa */
        $awaitingQa = DB::transaction(function () use ($execution): ?array {
            $updated = CrewExecution::withoutGlobalScopes()
                ->whereKey($execution->id)
                ->where('status', CrewExecutionStatus::Paused->value)
                ->update(['status' => CrewExecutionStatus::Executing->value]);

            if ($updated === 0) {
                return null;
            }

            $marked = CrewTaskExecution::query()
                ->where('crew_execution_id', $execution->id)
                ->whereNotNull('stalled_at')
                ->get();

            $awaitingQa = [];
            foreach ($marked as $task) {
                $completedAt = $task->getAttribute('completed_at');
                $waitsForQa = in_array($task->getAttribute('status'), [CrewTaskStatus::Completed, CrewTaskStatus::NeedsRevision], true);
                // A later completion means the marker belongs to an older attempt.
                $stale = $completedAt instanceof CarbonInterface && $completedAt->gt($task->getAttribute('stalled_at'));

                if ($waitsForQa && ! $stale) {
                    $awaitingQa[] = (string) $task->id;
                }
            }

            CrewTaskExecution::query()
                ->whereKey($marked->modelKeys())
                ->update(['stalled_at' => null, 'recovery_attempts' => 0]);

            CrewExecution::withoutGlobalScopes()
                ->whereKey($execution->id)
                ->update(['stalled_at' => null, 'recovery_attempts' => 0]);

            return $awaitingQa;
        });

        if ($awaitingQa === null) {
            $status = $execution->fresh()?->getRawOriginal('status');
            $status = is_string($status) ? $status : 'unknown';

            throw new InvalidCrewExecutionStateException(
                "Cannot resume execution in status '{$status}'. Only paused executions can be resumed.",
            );
        }

        foreach ($awaitingQa as $taskId) {
            ValidateCrewTaskJob::dispatch($execution->id, $taskId, $execution->team_id);
        }

        ExecuteCrewJob::dispatch($execution->id, $execution->team_id, resume: true);

        return $execution->refresh();
    }
}
