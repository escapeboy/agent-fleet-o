<?php

namespace App\Domain\Experiment\Listeners;

use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Experiment\Actions\TransitionExperimentAction;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Enums\ExperimentTrack;
use App\Domain\Experiment\Events\ExperimentTransitioned;
use App\Domain\Experiment\Jobs\StartExperimentExecutionJob;
use App\Domain\Experiment\Pipeline\CollectMetrics;
use App\Domain\Experiment\Pipeline\CreateOutboundProposals;
use App\Domain\Experiment\Pipeline\ExecuteOutbound;
use App\Domain\Experiment\Pipeline\RunBuildingStage;
use App\Domain\Experiment\Pipeline\RunEvaluationStage;
use App\Domain\Experiment\Pipeline\RunPlanningStage;
use App\Domain\Experiment\Pipeline\RunScoringStage;
use Illuminate\Support\Facades\Log;

class DispatchNextStageJob
{
    /**
     * Map: new experiment state => job class to dispatch.
     * States not in this map are human gates (awaiting_approval) or terminal.
     */
    private const STATE_JOB_MAP = [
        'scoring' => RunScoringStage::class,
        'planning' => RunPlanningStage::class,
        'building' => RunBuildingStage::class,
        'awaiting_approval' => CreateOutboundProposals::class,
        'executing' => ExecuteOutbound::class,
        'collecting_metrics' => CollectMetrics::class,
        'evaluating' => RunEvaluationStage::class,
    ];

    public function handle(ExperimentTransitioned $event): void
    {
        $newState = $event->toState->value;
        $experiment = $event->experiment;

        // A reopened approval: the proposals and the request already exist.
        if ($event->fromState === ExperimentStatus::Expired && $event->toState === ExperimentStatus::AwaitingApproval) {
            Log::info('DispatchNextStageJob: Expired approval reopened, nothing to dispatch', [
                'experiment_id' => $experiment->id,
            ]);

            return;
        }

        // An agent paused to ask a question: there is nothing to propose yet.
        if ($event->fromState === ExperimentStatus::Executing
            && $event->toState === ExperimentStatus::AwaitingApproval
            && ApprovalRequest::withoutGlobalScopes()
                ->where('experiment_id', $experiment->id)
                ->where('team_id', $experiment->team_id)
                ->where('status', ApprovalStatus::Pending)
                ->where('context->type', 'clarification')
                ->exists()) {
            Log::info('DispatchNextStageJob: Experiment awaiting a clarification, nothing to dispatch', [
                'experiment_id' => $experiment->id,
            ]);

            return;
        }

        // AwaitingChildren: no job to dispatch — waiting for child experiments to complete
        if ($newState === 'awaiting_children') {
            Log::info('DispatchNextStageJob: Experiment awaiting children', [
                'experiment_id' => $experiment->id,
                'children_count' => $experiment->children()->count(),
            ]);

            return;
        }

        // Debug-track experiments deliver their fix as a pull request during the
        // building stage; there is nothing to execute afterwards. A stale
        // workflow_graph they may carry (e.g. a legacy Sentry Auto-Fix node) would
        // fail in the executing stage and wrongly mark the run execution_failed.
        // Short-circuit to Completed — the draft PR + human GitHub review is the gate.
        if ($newState === 'executing' && $experiment->track === ExperimentTrack::Debug) {
            Log::info('DispatchNextStageJob: Debug experiment short-circuits executing → completed', [
                'experiment_id' => $experiment->id,
            ]);

            app(TransitionExperimentAction::class)->execute(
                experiment: $experiment,
                toState: ExperimentStatus::Completed,
                reason: 'Debug fix delivered as pull request; nothing to execute',
            );

            return;
        }

        // Workflow/Playbook mode: if experiment enters Executing and has playbook steps,
        // use graph executor for workflow experiments or flat executor for legacy playbooks.
        // Iterating: workflow experiments re-execute, non-workflow re-plan.
        // Both run in a queued job so that their failures never turn an
        // already-committed transition into a failed request.
        if ($newState === 'iterating'
            || ($newState === 'executing' && $experiment->playbookSteps()->exists())) {
            Log::info('DispatchNextStageJob: Dispatching StartExperimentExecutionJob', [
                'experiment_id' => $experiment->id,
                'to_state' => $newState,
                'iteration' => $experiment->current_iteration,
            ]);

            StartExperimentExecutionJob::dispatch($experiment->id, $experiment->team_id);

            return;
        }

        $jobClass = self::STATE_JOB_MAP[$newState] ?? null;

        if (! $jobClass) {
            Log::debug('DispatchNextStageJob: No job mapped for state', [
                'experiment_id' => $experiment->id,
                'to_state' => $newState,
            ]);

            return;
        }

        Log::info('DispatchNextStageJob: Dispatching', [
            'experiment_id' => $experiment->id,
            'to_state' => $newState,
            'job' => class_basename($jobClass),
        ]);

        $jobClass::dispatch($experiment->id, $experiment->team_id);
    }
}
