<?php

namespace App\Domain\Crew\Actions;

use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Models\CrewExecution;

class PauseCrewExecutionAction
{
    /**
     * Pause a planning/executing crew run. In-flight tasks still complete;
     * the orchestrator and task jobs stop dispatching new work for paused runs.
     *
     * @throws InvalidCrewExecutionStateException
     */
    public function execute(CrewExecution $execution): CrewExecution
    {
        $updated = CrewExecution::withoutGlobalScopes()
            ->whereKey($execution->id)
            ->whereIn('status', [CrewExecutionStatus::Planning->value, CrewExecutionStatus::Executing->value])
            ->update(['status' => CrewExecutionStatus::Paused->value]);

        if ($updated === 0) {
            $status = $execution->refresh()->getRawOriginal('status');
            $status = is_string($status) ? $status : 'unknown';

            throw new InvalidCrewExecutionStateException(
                "Cannot pause execution in status '{$status}'. Only planning/executing executions can be paused.",
            );
        }

        return $execution->refresh();
    }
}
