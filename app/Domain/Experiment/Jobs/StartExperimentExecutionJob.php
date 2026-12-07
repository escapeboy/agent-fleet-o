<?php

namespace App\Domain\Experiment\Jobs;

use App\Domain\Experiment\Actions\TransitionExperimentAction;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Pipeline\PlaybookExecutor;
use App\Domain\Workflow\Services\WorkflowGraphExecutor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Starts playbook/workflow execution for an experiment that entered Executing,
 * or re-enters the loop for an experiment that entered Iterating.
 *
 * Runs on the queue so that executor failures do not turn an already-committed
 * state transition into a failed request.
 */
class StartExperimentExecutionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** WorkflowGraphExecutor::execute dispatches step jobs and is not idempotent. */
    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(
        public readonly string $experimentId,
        public readonly ?string $teamId = null,
    ) {
        $this->onQueue('experiments');

        // Dispatched from inside the transition's DB transaction: wait for the
        // commit so the worker never reads the pre-transition status (and never
        // runs at all if the transition rolls back).
        $this->afterCommit();
    }

    public function handle(): void
    {
        $experiment = Experiment::withoutGlobalScopes()->find($this->experimentId);

        if (! $experiment) {
            Log::warning('StartExperimentExecutionJob: Experiment not found', [
                'experiment_id' => $this->experimentId,
            ]);

            return;
        }

        if ($experiment->status === ExperimentStatus::Executing) {
            $this->startExecution($experiment);

            return;
        }

        if ($experiment->status === ExperimentStatus::Iterating) {
            $this->startIteration($experiment);

            return;
        }

        Log::info('StartExperimentExecutionJob: state guard', [
            'experiment_id' => $experiment->id,
            'expected' => [ExperimentStatus::Executing->value, ExperimentStatus::Iterating->value],
            'actual' => $experiment->status->value,
        ]);
    }

    public function failed(Throwable $e): void
    {
        $experiment = Experiment::withoutGlobalScopes()->find($this->experimentId);

        Log::error('StartExperimentExecutionJob: failed', [
            'experiment_id' => $this->experimentId,
            'status' => $experiment?->status->value,
            'error' => $e->getMessage(),
        ]);

        // The executor no longer runs inside the transition, so an exception no
        // longer rolls the experiment back: mark it failed instead of leaving it
        // stuck in Executing (execution_failed → executing is the retry path).
        if ($experiment?->status !== ExperimentStatus::Executing) {
            return;
        }

        try {
            app(TransitionExperimentAction::class)->execute(
                experiment: $experiment,
                toState: ExperimentStatus::ExecutionFailed,
                reason: substr("Execution start failed: {$e->getMessage()}", 0, 250),
            );
        } catch (Throwable $transitionError) {
            Log::error('StartExperimentExecutionJob: Failed to transition to execution_failed', [
                'experiment_id' => $this->experimentId,
                'error' => $transitionError->getMessage(),
            ]);
        }
    }

    private function startExecution(Experiment $experiment): void
    {
        if (! $experiment->playbookSteps()->exists()) {
            return;
        }

        if ($experiment->hasWorkflow()) {
            Log::info('StartExperimentExecutionJob: Dispatching WorkflowGraphExecutor', [
                'experiment_id' => $experiment->id,
                'workflow_id' => $experiment->workflow_id,
                'steps_count' => $experiment->playbookSteps()->count(),
            ]);

            app(WorkflowGraphExecutor::class)->execute($experiment);

            return;
        }

        Log::info('StartExperimentExecutionJob: Dispatching PlaybookExecutor (legacy)', [
            'experiment_id' => $experiment->id,
            'steps_count' => $experiment->playbookSteps()->count(),
        ]);

        app(PlaybookExecutor::class)->execute($experiment);
    }

    /**
     * Iterating: workflow experiments re-execute, non-workflow re-plan.
     */
    private function startIteration(Experiment $experiment): void
    {
        if ($experiment->hasWorkflow()) {
            Log::info('StartExperimentExecutionJob: Iterating → re-executing workflow', [
                'experiment_id' => $experiment->id,
                'iteration' => $experiment->current_iteration,
            ]);

            // Reset steps and transition atomically: a rejected transition must not
            // leave the previous iteration's step outputs wiped.
            DB::transaction(function () use ($experiment): void {
                $experiment->playbookSteps()->update([
                    'status' => 'pending',
                    'output' => null,
                    'error_message' => null,
                    'duration_ms' => null,
                    'cost_credits' => null,
                    'started_at' => null,
                    'completed_at' => null,
                ]);

                app(TransitionExperimentAction::class)->execute(
                    experiment: $experiment,
                    toState: ExperimentStatus::Executing,
                    reason: "Iteration {$experiment->current_iteration}: re-executing workflow",
                );
            });

            return;
        }

        Log::info('StartExperimentExecutionJob: Iterating → transitioning to planning', [
            'experiment_id' => $experiment->id,
            'iteration' => $experiment->current_iteration,
        ]);

        app(TransitionExperimentAction::class)->execute(
            experiment: $experiment,
            toState: ExperimentStatus::Planning,
            reason: "Iteration {$experiment->current_iteration}: re-entering planning",
        );
    }
}
