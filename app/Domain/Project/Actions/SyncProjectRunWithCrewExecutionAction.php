<?php

namespace App\Domain\Project\Actions;

use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Listeners\NotifyAssistantOnProjectComplete;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Webhook\Listeners\SendWebhookOnProjectRunComplete;
use Illuminate\Support\Facades\DB;

/**
 * Brings a project run in line with the crew execution that carries it. Safe to call repeatedly.
 */
class SyncProjectRunWithCrewExecutionAction
{
    public function __construct(private readonly FinalizeProjectRunAction $finalize) {}

    /**
     * False when no project run belongs to the execution, or the sync failed.
     * Never throws: a sync problem must not fail a crew run.
     */
    public function execute(CrewExecution $execution): bool
    {
        try {
            $link = ProjectRun::withoutGlobalScopes()->where('crew_execution_id', $execution->id)->first();

            if (! $link) {
                return false;
            }

            $ended = DB::transaction(fn (): ?ProjectRun => $this->sync($link, (string) $execution->id));

            if ($ended) {
                $this->announce($ended);
            }

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /** Returns the run when this call ended it. */
    private function sync(ProjectRun $link, string $executionId): ?ProjectRun
    {
        // Project before run: the same lock order as the trigger.
        $project = Project::withoutGlobalScopes()->lockForUpdate()->find($link->project_id);
        $run = ProjectRun::withoutGlobalScopes()->lockForUpdate()->find($link->id);
        $execution = CrewExecution::withoutGlobalScopes()->find($executionId);

        if (! $project || ! $run || ! $execution) {
            return null;
        }

        $run->setRelation('project', $project);

        // getAttribute(): PHPStan reads column types from the migration, not the casts.
        $runStatus = $run->getAttribute('status');
        $status = $execution->getAttribute('status');
        $spend = (int) $execution->getAttribute('total_cost_credits');

        if ($runStatus->isActive()) {
            if ($status === CrewExecutionStatus::Completed) {
                $this->finalize->complete($run, $spend, $this->outputText($execution->getAttribute('final_output')));

                return $run;
            }

            if ($status === CrewExecutionStatus::Failed || $status === CrewExecutionStatus::Terminated) {
                $error = $execution->getAttribute('error_message') ?: "Crew execution {$status->value}.";
                $this->finalize->fail($run, $spend, (string) $error);

                return $run;
            }

            return null;
        }

        if (in_array($runStatus, [ProjectRunStatus::Completed, ProjectRunStatus::Failed], true)) {
            if (in_array($status, [CrewExecutionStatus::Planning, CrewExecutionStatus::Executing], true)) {
                $this->reopen($project, $run);
            } elseif ($status->isTerminal()) {
                $this->addLateSpend($project, $run, $spend);
            }
        }

        return null;
    }

    /** Record credits charged after the run ended, by calls that were still in flight. */
    private function addLateSpend(Project $project, ProjectRun $run, int $spend): void
    {
        $late = $spend - (int) $run->getAttribute('spend_credits');

        if ($late <= 0) {
            return;
        }

        if (! $this->restartedSince($project, $run)) {
            $project->update([
                'total_spend_credits' => (int) $project->getAttribute('total_spend_credits') + $late,
            ]);
        }

        $run->update(['spend_credits' => $spend]);
    }

    /** A project restarted after the run ended has already dropped the run from its totals. */
    private function restartedSince(Project $project, ProjectRun $run): bool
    {
        $startedAt = $project->getAttribute('started_at');
        $endedAt = $run->getAttribute('completed_at');

        return $startedAt !== null && $endedAt !== null && $startedAt->gt($endedAt);
    }

    /** Take the recorded result back out of the project. */
    private function reopen(Project $project, ProjectRun $run): void
    {
        if (! $this->restartedSince($project, $run)) {
            $counter = $run->getAttribute('status') === ProjectRunStatus::Completed ? 'successful_runs' : 'failed_runs';

            $project->update([
                $counter => max(0, (int) $project->getAttribute($counter) - 1),
                'total_spend_credits' => max(0, (int) $project->getAttribute('total_spend_credits') - (int) $run->getAttribute('spend_credits')),
            ]);
        }

        $run->update([
            'status' => ProjectRunStatus::Running,
            'completed_at' => null,
            'error_message' => null,
            'spend_credits' => 0,
        ]);
    }

    /** Tell the outside world that a crew run ended, or could not start. */
    public function announce(ProjectRun $run): void
    {
        rescue(function () use ($run): void {
            activity()
                ->performedOn($run->project)
                ->withProperties([
                    'run_id' => $run->id,
                    'run_number' => $run->run_number,
                    'crew_execution_id' => $run->crew_execution_id,
                    'trigger' => $run->trigger,
                    'spend_credits' => $run->spend_credits,
                ])
                ->log($run->getAttribute('status') === ProjectRunStatus::Completed ? 'project.run.completed' : 'project.run.failed');
        });
        rescue(fn () => app(SendWebhookOnProjectRunComplete::class)->handleRun($run));
        rescue(fn () => app(NotifyAssistantOnProjectComplete::class)->handleRun($run));
    }

    private function outputText(mixed $output): ?string
    {
        if (! is_array($output) || $output === []) {
            return null;
        }

        $text = $output['result'] ?? $output['response'] ?? $output['content'] ?? $output['text'] ?? null;

        return is_string($text) ? $text : (string) json_encode($output, JSON_PRETTY_PRINT);
    }
}
