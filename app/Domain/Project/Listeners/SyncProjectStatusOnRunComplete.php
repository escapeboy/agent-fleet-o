<?php

namespace App\Domain\Project\Listeners;

use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Events\ExperimentTransitioned;
use App\Domain\Project\Actions\PauseProjectAction;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Enums\ProjectStatus;
use App\Domain\Project\Enums\ProjectType;
use App\Domain\Project\Jobs\DeliverWorkflowResultsJob;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Project\Notifications\ProjectRunFailedNotification;
use App\Domain\Project\Services\RunOutputCollector;
use Illuminate\Support\Facades\Log;

class SyncProjectStatusOnRunComplete
{
    public function __construct(
        private PauseProjectAction $pauseAction,
    ) {}

    public function handle(ExperimentTransitioned $event): void
    {
        if ($event->fromState === ExperimentStatus::Expired && $event->toState === ExperimentStatus::AwaitingApproval) {
            $this->handleRunReopened($event);

            return;
        }

        if (! $event->toState->isTerminal() && ! $event->toState->isFailed()) {
            return;
        }

        // Find the ProjectRun that wraps this experiment
        $run = ProjectRun::where('experiment_id', $event->experiment->id)->first();

        if (! $run) {
            return;
        }

        $project = $run->project;

        if ($event->toState === ExperimentStatus::Completed) {
            $this->handleRunCompleted($run, $project);
        } elseif ($event->toState->isFailed() || $event->toState === ExperimentStatus::Killed) {
            $this->handleRunFailed($run, $project, $event);
        } elseif ($event->toState === ExperimentStatus::Discarded) {
            $this->handleRunSkipped($run, $project, $event);
        } elseif ($event->toState === ExperimentStatus::Expired) {
            $this->handleRunCancelled($run, $project, $event);
        }
    }

    /**
     * Undo the cancellation recorded on expiry. The spend is taken back out of
     * the project total; completion or another expiry records it again. A project
     * restarted after the expiry already dropped that spend from its total.
     */
    private function handleRunReopened(ExperimentTransitioned $event): void
    {
        $run = ProjectRun::where('experiment_id', $event->experiment->id)->first();

        if (! $run) {
            return;
        }

        // getAttribute(): PHPStan reads column types from the migration, not the casts.
        if ($run->getAttribute('status') === ProjectRunStatus::Cancelled) {
            $project = $run->project;
            $projectStartedAt = $project->getAttribute('started_at');
            $cancelledAt = $run->getAttribute('completed_at');
            $restartedSince = $projectStartedAt !== null && $cancelledAt !== null && $projectStartedAt->gt($cancelledAt);

            if (! $restartedSince) {
                $project->update([
                    'total_spend_credits' => max(0, (int) $project->getAttribute('total_spend_credits') - (int) $run->getAttribute('spend_credits')),
                ]);
            }
        }

        $run->update([
            'status' => ProjectRunStatus::Running,
            'completed_at' => null,
            'error_message' => null,
            'spend_credits' => 0,
        ]);
    }

    private function handleRunCompleted(ProjectRun $run, $project): void
    {
        // Always collect output summary for completed runs
        $outputSummary = null;
        if ($run->experiment_id) {
            $outputSummary = app(RunOutputCollector::class)->collect($run->experiment_id);
        }

        $run->update([
            'status' => ProjectRunStatus::Completed,
            'completed_at' => now(),
            'spend_credits' => $run->experiment->budget_spent_credits ?? 0,
            'output_summary' => $outputSummary,
        ]);

        $updateData = [
            'successful_runs' => $project->successful_runs + 1,
            'total_spend_credits' => $project->total_spend_credits + ($run->experiment->budget_spent_credits ?? 0),
            'last_run_at' => now(),
        ];

        // A successful run recovers a failed continuous project back to active.
        if ($project->isContinuous() && $project->status === ProjectStatus::Failed) {
            $updateData['status'] = ProjectStatus::Active;
        }

        $project->update($updateData);

        // One-shot projects complete when their run completes
        if ($project->type === ProjectType::OneShot) {
            $project->update([
                'status' => ProjectStatus::Completed,
                'completed_at' => now(),
            ]);
        }

        // Check milestones
        $this->evaluateMilestones($project, $run);

        // Deliver workflow results via configured channel (email, Slack, etc.)
        if (! empty($project->delivery_config)) {
            DeliverWorkflowResultsJob::dispatch($run->id);
        }

        Log::info("Project {$project->id} run #{$run->run_number} completed");
    }

    private function handleRunFailed(ProjectRun $run, $project, ExperimentTransitioned $event): void
    {
        $run->update([
            'status' => ProjectRunStatus::Failed,
            'completed_at' => now(),
            'spend_credits' => $run->experiment->budget_spent_credits ?? 0,
            'error_message' => "Experiment reached state: {$event->toState->value}",
        ]);

        $project->update([
            'failed_runs' => $project->failed_runs + 1,
            'total_spend_credits' => $project->total_spend_credits + ($run->experiment->budget_spent_credits ?? 0),
            'last_run_at' => now(),
        ]);

        // One-shot projects fail when their run fails
        if ($project->type === ProjectType::OneShot) {
            $project->update(['status' => ProjectStatus::Failed]);
        }

        // Notify on failure
        $notifyConfig = $project->notification_config;
        if ($notifyConfig['on_failure'] ?? true) {
            $project->user->notify(new ProjectRunFailedNotification($project, $run));
        }

        // Check consecutive failures for continuous projects
        if ($project->isContinuous()) {
            $maxFailures = $project->schedule->max_consecutive_failures ?? 3;
            if ($project->consecutiveFailures() >= $maxFailures) {
                $project->update(['status' => ProjectStatus::Failed]);
                Log::warning("Project {$project->id} failed after {$maxFailures} consecutive failures");
            }
        }

        Log::info("Project {$project->id} run #{$run->run_number} failed");
    }

    private function handleRunSkipped(ProjectRun $run, $project, ExperimentTransitioned $event): void
    {
        $run->update([
            'status' => ProjectRunStatus::Skipped,
            'completed_at' => now(),
            'spend_credits' => $run->experiment->budget_spent_credits ?? 0,
            'error_message' => 'Experiment discarded after scoring',
        ]);

        $project->update([
            'last_run_at' => now(),
            'total_spend_credits' => $project->total_spend_credits + ($run->experiment->budget_spent_credits ?? 0),
        ]);

        Log::info("Project {$project->id} run #{$run->run_number} skipped (experiment discarded)");
    }

    private function handleRunCancelled(ProjectRun $run, $project, ExperimentTransitioned $event): void
    {
        $run->update([
            'status' => ProjectRunStatus::Cancelled,
            'completed_at' => now(),
            'spend_credits' => $run->experiment->budget_spent_credits ?? 0,
            'error_message' => 'Experiment expired (approval timeout)',
        ]);

        $project->update([
            'last_run_at' => now(),
            'total_spend_credits' => $project->total_spend_credits + ($run->experiment->budget_spent_credits ?? 0),
        ]);

        Log::info("Project {$project->id} run #{$run->run_number} cancelled (experiment expired)");
    }

    private function evaluateMilestones($project, ProjectRun $run): void
    {
        $pendingMilestones = $project->milestones()
            ->where('status', 'pending')
            ->orWhere('status', 'in_progress')
            ->get();

        foreach ($pendingMilestones as $milestone) {
            $criteria = $milestone->criteria;
            if (! $criteria) {
                continue;
            }

            $completed = match ($criteria['type'] ?? null) {
                'run_count' => $project->successful_runs >= ($criteria['target'] ?? PHP_INT_MAX),
                'metric' => false, // Future: check metric aggregations
                default => false,
            };

            if ($completed) {
                $milestone->markComplete($run);
            }
        }
    }
}
