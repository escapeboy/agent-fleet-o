<?php

namespace App\Domain\Webhook\Listeners;

use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Webhook\Actions\SendWebhookAction;
use App\Domain\Webhook\Enums\WebhookEvent;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends crew.execution.completed / failed when a crew run reaches that status.
 *
 * Wired to the CrewExecution `updated` model event. Writers that bypass model
 * events (FailCrewExecutionForBudgetAction) call send() themselves.
 */
class SendWebhookOnCrewExecutionEnded
{
    public function __construct(
        private readonly SendWebhookAction $sendWebhook,
    ) {}

    public function handle(CrewExecution $execution): void
    {
        if (! $execution->wasChanged('status')) {
            return;
        }

        $status = $execution->getAttribute('status');
        if ($status !== CrewExecutionStatus::Completed && $status !== CrewExecutionStatus::Failed) {
            return;
        }

        // Completed to Failed is allowed: a step after completion can fail the run,
        // and receivers need the final state.
        $previous = $execution->getOriginal('status');
        if ($previous === $status || $previous === CrewExecutionStatus::Terminated) {
            return;
        }

        $this->send($execution);
    }

    /**
     * Announce the current Completed or Failed status of the run. Never fails the caller.
     */
    public function send(CrewExecution $execution): void
    {
        try {
            $teamId = (string) $execution->getAttribute('team_id');

            // SendWebhookAction does not filter by team when the team id is empty.
            if ($teamId === '') {
                return;
            }

            $event = $execution->getAttribute('status') === CrewExecutionStatus::Failed
                ? WebhookEvent::CrewExecutionFailed
                : WebhookEvent::CrewExecutionCompleted;

            $data = $this->executionData($execution);

            // Do not announce a status change unless it commits.
            DB::afterCommit(function () use ($event, $data, $teamId): void {
                try {
                    $this->sendWebhook->execute(event: $event->value, data: $data, teamId: $teamId);
                } catch (Throwable $e) {
                    report($e);
                }
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function executionData(CrewExecution $execution): array
    {
        $status = $execution->getAttribute('status');
        $failed = $status === CrewExecutionStatus::Failed;
        $error = $execution->getAttribute('error_message');
        $metadata = $execution->getAttribute('error_metadata');
        $reason = is_array($metadata) ? ($metadata['reason'] ?? null) : null;

        return [
            'id' => $execution->id,
            'crew_id' => $execution->getAttribute('crew_id'),
            'crew_name' => Crew::withoutGlobalScopes()->whereKey($execution->getAttribute('crew_id'))->value('name'),
            'experiment_id' => $execution->getAttribute('experiment_id'),
            'status' => $status->value,
            'quality_score' => $execution->getAttribute('quality_score'),
            'total_cost_credits' => $execution->getAttribute('total_cost_credits'),
            'duration_ms' => $execution->getAttribute('duration_ms'),
            'started_at' => $execution->getAttribute('started_at')?->toIso8601String(),
            'completed_at' => $execution->getAttribute('completed_at')?->toIso8601String(),
            'error_message' => $failed && $error !== null ? mb_substr((string) $error, 0, 500) : null,
            'reason' => $failed && is_string($reason) ? $reason : null,
        ];
    }
}
