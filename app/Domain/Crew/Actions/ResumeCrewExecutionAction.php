<?php

namespace App\Domain\Crew\Actions;

use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Models\CrewExecution;

class ResumeCrewExecutionAction
{
    /**
     * Resume a paused crew run: set it to executing and queue the orchestrator
     * to continue the existing pending tasks without re-planning.
     *
     * @throws InvalidCrewExecutionStateException
     */
    public function execute(CrewExecution $execution): CrewExecution
    {
        $updated = CrewExecution::withoutGlobalScopes()
            ->whereKey($execution->id)
            ->where('status', CrewExecutionStatus::Paused->value)
            ->update(['status' => CrewExecutionStatus::Executing->value]);

        if ($updated === 0) {
            $status = $execution->refresh()->getRawOriginal('status');
            $status = is_string($status) ? $status : 'unknown';

            throw new InvalidCrewExecutionStateException(
                "Cannot resume execution in status '{$status}'. Only paused executions can be resumed.",
            );
        }

        ExecuteCrewJob::dispatch($execution->id, $execution->team_id, resume: true);

        return $execution->refresh();
    }
}
