<?php

namespace App\Domain\Project\Actions;

use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Enums\ProjectStatus;
use App\Domain\Project\Enums\ProjectType;
use App\Domain\Project\Jobs\DeliverWorkflowResultsJob;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Project\Notifications\ProjectRunFailedNotification;
use Illuminate\Support\Facades\Log;

/**
 * Records the end of a project run on the run and its project, whatever executed it.
 */
class FinalizeProjectRunAction
{
    public function __construct(private readonly StopProjectAfterFailuresAction $stopAfterFailures) {}

    public function complete(ProjectRun $run, int $spend, ?string $summary): void
    {
        $this->recordCompletion($run, $run->project, $spend, $summary);
    }

    public function fail(ProjectRun $run, int $spend, string $error): void
    {
        $this->recordFailure($run, $run->project, $spend, $error);
    }

    private function recordCompletion(ProjectRun $run, $project, int $spend, ?string $summary): void
    {
        $run->update([
            'status' => ProjectRunStatus::Completed,
            'completed_at' => now(),
            'spend_credits' => $spend,
            'output_summary' => $summary,
        ]);

        $updateData = [
            'successful_runs' => $project->successful_runs + 1,
            'total_spend_credits' => $project->total_spend_credits + $spend,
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
            DeliverWorkflowResultsJob::dispatch($run->id)->afterCommit();
        }

        Log::info("Project {$project->id} run #{$run->run_number} completed");
    }

    private function recordFailure(ProjectRun $run, $project, int $spend, string $error): void
    {
        $run->update([
            'status' => ProjectRunStatus::Failed,
            'completed_at' => now(),
            'spend_credits' => $spend,
            'error_message' => $error,
        ]);

        $project->update([
            'failed_runs' => $project->failed_runs + 1,
            'total_spend_credits' => $project->total_spend_credits + $spend,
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
            $failures = $project->consecutiveFailures();
            if ($failures >= $maxFailures) {
                $this->stopAfterFailures->execute($project, $failures);
                Log::warning("Project {$project->id} failed after {$maxFailures} consecutive failures");
            }
        }

        Log::info("Project {$project->id} run #{$run->run_number} failed");
    }

    private function evaluateMilestones($project, ProjectRun $run): void
    {
        $pendingMilestones = $project->milestones()
            ->whereIn('status', ['pending', 'in_progress'])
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
