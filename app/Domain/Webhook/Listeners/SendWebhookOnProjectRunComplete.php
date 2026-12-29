<?php

namespace App\Domain\Webhook\Listeners;

use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Events\ExperimentTransitioned;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Webhook\Actions\SendWebhookAction;

class SendWebhookOnProjectRunComplete
{
    public function __construct(
        private SendWebhookAction $sendWebhook,
    ) {}

    public function handle(ExperimentTransitioned $event): void
    {
        // This side effect must not fail an already-committed transition.
        try {
            if (! $event->toState->isTerminal() && ! $event->toState->isFailed()) {
                return;
            }

            $run = ProjectRun::where('experiment_id', $event->experiment->id)->first();
            if (! $run) {
                return;
            }

            /** @var Project|null $project */
            $project = $run->project;
            if (! $project) {
                return;
            }

            $this->send($run, $project, $event->toState === ExperimentStatus::Completed, [
                'experiment_id' => $event->experiment->id,
                'cost_credits' => $event->experiment->budget_spent_credits,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Send the webhook of an ended run that has no experiment (a crew run). */
    public function handleRun(ProjectRun $run): void
    {
        try {
            /** @var Project|null $project */
            $project = $run->project;
            if (! $project) {
                return;
            }

            $this->send($run, $project, $run->getAttribute('status') === ProjectRunStatus::Completed, [
                'experiment_id' => null,
                'crew_execution_id' => $run->crew_execution_id,
                'cost_credits' => $run->spend_credits,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @param  array<string, mixed>  $source  what executed the run and what it cost */
    private function send(ProjectRun $run, Project $project, bool $isSuccess, array $source): void
    {
        /** @var string $teamId */
        $teamId = $project->team_id;

        $this->sendWebhook->execute(
            event: $isSuccess ? 'project.run.completed' : 'project.run.failed',
            data: [
                'id' => $run->id,
                'project_id' => $project->id,
                'project_title' => $project->title,
                'run_number' => $run->run_number,
                'status' => $isSuccess ? ProjectRunStatus::Completed->value : ProjectRunStatus::Failed->value,
                'trigger' => $run->trigger,
                ...$source,
            ],
            teamId: $teamId,
        );
    }
}
