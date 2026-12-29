<?php

namespace App\Domain\Crew\Actions;

use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Project\Actions\SyncProjectRunWithCrewExecutionAction;
use Carbon\CarbonInterface;

class TerminateCrewExecutionAction
{
    /** duration_ms is a 32-bit integer column; PostgreSQL rejects larger values (about 24.8 days). */
    private const MAX_DURATION_MS = 2_147_483_647;

    /**
     * Terminate a planning/executing/paused crew run. This is final: calls already in
     * flight finish and are charged. No new step starts, but a planning, QA or synthesis
     * step already in progress can still make its remaining AI calls.
     *
     * @throws InvalidCrewExecutionStateException
     */
    public function execute(CrewExecution $execution): CrewExecution
    {
        $startedAt = $execution->getAttribute('started_at');

        $updated = CrewExecution::withoutGlobalScopes()
            ->whereKey($execution->id)
            ->whereIn('status', [
                CrewExecutionStatus::Planning->value,
                CrewExecutionStatus::Executing->value,
                CrewExecutionStatus::Paused->value,
            ])
            ->update([
                'status' => CrewExecutionStatus::Terminated->value,
                'error_message' => 'Terminated by user.',
                'completed_at' => now(),
                'duration_ms' => $startedAt instanceof CarbonInterface
                    ? min((int) $startedAt->diffInMilliseconds(now()), self::MAX_DURATION_MS)
                    : null,
            ]);

        if ($updated === 0) {
            $status = $execution->fresh()?->getRawOriginal('status');
            $status = is_string($status) ? $status : 'unknown';

            throw new InvalidCrewExecutionStateException(
                "Cannot terminate execution in status '{$status}'. Only planning/executing/paused executions can be terminated.",
            );
        }

        activity()
            ->performedOn($execution)
            ->log('crew.execution_terminated');

        app(SyncProjectRunWithCrewExecutionAction::class)->execute($execution);

        return $execution->refresh();
    }
}
