<?php

namespace App\Jobs\Middleware;

use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Jobs\ValidateCrewTaskJob;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\PlaybookStep;
use App\Domain\Experiment\Pipeline\ExecutePlaybookStepJob;
use App\Domain\Shared\Actions\HaltTeamAgentsAction;
use App\Domain\Shared\Models\Team;
use Closure;
use Illuminate\Support\Facades\Log;

class CheckKillSwitch
{
    public function handle(object $job, Closure $next): void
    {
        if (! property_exists($job, 'experimentId')) {
            if (property_exists($job, 'crewExecutionId') && ! $this->allowsCrewJob($job)) {
                return;
            }

            $next($job);

            return;
        }

        $experiment = Experiment::find($job->experimentId);

        if (! $experiment) {
            Log::warning('CheckKillSwitch: Experiment not found', [
                'experiment_id' => $job->experimentId,
            ]);

            return;
        }

        if ($experiment->status === ExperimentStatus::Killed) {
            Log::info('CheckKillSwitch: Experiment killed, skipping job', [
                'experiment_id' => $experiment->id,
                'job' => class_basename($job),
            ]);

            return;
        }

        if (Team::isHaltedById($experiment->team_id)) {
            if ($this->dropUsageLimitWait($job)) {
                return;
            }

            Log::info('CheckKillSwitch: Team halted, releasing job back to queue', [
                'experiment_id' => $experiment->id,
                'team_id' => $experiment->team_id,
                'job' => class_basename($job),
            ]);
            $job->release(60);

            return;
        }

        if ($experiment->status === ExperimentStatus::Paused) {
            if ($this->dropUsageLimitWait($job)) {
                return;
            }

            Log::info('CheckKillSwitch: Experiment paused, releasing job back to queue', [
                'experiment_id' => $experiment->id,
                'job' => class_basename($job),
            ]);
            $job->release(60);

            return;
        }

        $next($job);
    }

    /**
     * A step job waiting for a usage limit reset is not released: it drops
     * itself and leaves the step pending, so resume dispatches it again.
     */
    private function dropUsageLimitWait(object $job): bool
    {
        if (! $job instanceof ExecutePlaybookStepJob || $job->limitWaits === 0) {
            return false;
        }

        $step = PlaybookStep::find($job->stepId);

        if (! $step) {
            return false;
        }

        $isCurrent = $step->usageLimitWaitToken() === $job->limitWaitToken;

        // The step already finished: nothing to run, and its batch may go on.
        if ($isCurrent && $step->isCompleted()) {
            return true;
        }

        // A run interrupted before the pause is released like any other job.
        if ($isCurrent && ! $step->isPending()) {
            return false;
        }

        if ($step->workflow_node_id) {
            // The batch stays alive for steps still running or waiting in it. Resume
            // takes over the rest; see WorkflowGraphExecutor::nodesLeftWithBatch().
            if ($isCurrent) {
                $step->forgetUsageLimitWait(dropped: true);
            }
        } else {
            // Resume dispatches the whole playbook group again, so the batch must not
            // go on. Cancel first: a step that starts a wait now either sees the
            // cancelled batch or gets its wait cleared here.
            $job->batch()?->cancel();
            if ($isCurrent) {
                PlaybookStep::clearUsageLimitWaits($job->experimentId);
            }
        }

        Log::info('CheckKillSwitch: Dropping usage limit wait', [
            'experiment_id' => $job->experimentId,
            'step_id' => $step->id,
        ]);

        return true;
    }

    /**
     * Crew jobs carry only crewExecutionId. Returns false when the job must be skipped.
     */
    private function allowsCrewJob(object $job): bool
    {
        // Queue workers have no auth/team context, so bypass the team scope.
        $execution = CrewExecution::withoutGlobalScopes()->find($job->crewExecutionId);

        if (! $execution) {
            // Crew jobs log and return for missing rows themselves.
            return true;
        }

        $context = [
            'crew_execution_id' => $execution->id,
            'experiment_id' => $execution->experiment_id,
            'team_id' => $execution->team_id,
            'job' => class_basename($job),
        ];

        // Read the raw value: PHPStan types the enum-cast column as string.
        $status = CrewExecutionStatus::tryFrom((string) $execution->getRawOriginal('status'));

        if ($status?->isTerminal()) {
            Log::info('CheckKillSwitch: Crew execution terminal, skipping job', $context + [
                'status' => $status->value,
            ]);

            return false;
        }

        // Team emergency stop: pause the active execution, record it so resume
        // restarts it, and skip the job (not released: crew jobs have only 1-2 attempts).
        if (Team::isHaltedById($execution->team_id)) {
            $this->skipCrewJobForHaltedTeam($job, $execution, $status);

            Log::info('CheckKillSwitch: Team halted, skipping crew job', $context);

            return false;
        }

        // Paused cases are left unchanged (pending an owner decision): a paused crew
        // execution is handled by each crew job itself (ExecuteCrewTaskJob puts its
        // task back to Pending so resume dispatches it again), and releasing on a
        // paused experiment would use up the crew jobs' 1-2 attempts and fail or
        // stall the crew.

        $experiment = $execution->experiment_id
            ? Experiment::withoutGlobalScopes()->find($execution->experiment_id)
            : null;

        if ($experiment?->status === ExperimentStatus::Killed) {
            Log::info('CheckKillSwitch: Experiment killed, skipping crew job', $context);

            return false;
        }

        return true;
    }

    /**
     * Leaves the crew so a resume can continue it without the skipped job:
     * - a task job's Assigned task goes back to Pending (as the job itself does when
     *   its execution is paused), else the orchestrator treats it as still in flight;
     * - a QA job's task id is recorded so resume queues the QA job again;
     * - coordinator and planning jobs are dispatched again by the crew resume.
     */
    private function skipCrewJobForHaltedTeam(object $job, CrewExecution $execution, ?CrewExecutionStatus $status): void
    {
        $teamId = (string) $execution->team_id;

        if ($status?->isActive()) {
            $execution->update(['status' => CrewExecutionStatus::Paused]);
            HaltTeamAgentsAction::recordPausedCrewExecution($teamId, (string) $execution->id);
        }

        if ($job instanceof ExecuteCrewTaskJob) {
            CrewTaskExecution::withoutGlobalScopes()
                ->where('id', $job->taskExecutionId)
                ->where('crew_execution_id', $execution->id)
                ->where('status', CrewTaskStatus::Assigned->value)
                ->update(['status' => CrewTaskStatus::Pending->value]);

            return;
        }

        if ($job instanceof ValidateCrewTaskJob) {
            HaltTeamAgentsAction::recordSkippedValidation($teamId, $job->taskExecutionId);
        }
    }
}
