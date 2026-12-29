<?php

namespace App\Domain\Crew\Actions;

use App\Domain\Crew\Enums\CrewBudgetBlockReason;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Project\Actions\SyncProjectRunWithCrewExecutionAction;
use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Services\NotificationService;
use App\Domain\Webhook\Listeners\SendWebhookOnCrewExecutionEnded;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

class FailCrewExecutionForBudgetAction
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly SendWebhookOnCrewExecutionEnded $webhook,
    ) {}

    /**
     * End an unfinished run as Failed because the budget check dropped one of its jobs.
     * Returns false when the run had already ended, so jobs dropped together cause
     * one failure and one notice.
     *
     * @param  array<string, int>  $details
     */
    public function execute(CrewExecution $execution, CrewBudgetBlockReason $reason, array $details = []): bool
    {
        $startedAt = $execution->getAttribute('started_at');
        $metadata = $execution->getAttribute('error_metadata');
        $metadata = is_array($metadata) ? $metadata : [];

        $updated = CrewExecution::withoutGlobalScopes()
            ->whereKey($execution->id)
            ->whereIn('status', [
                CrewExecutionStatus::Planning->value,
                CrewExecutionStatus::Executing->value,
                CrewExecutionStatus::Paused->value,
            ])
            ->update([
                'status' => CrewExecutionStatus::Failed->value,
                'error_message' => $reason->errorMessage(),
                'completed_at' => now(),
                'duration_ms' => $startedAt instanceof CarbonInterface
                    ? (int) $startedAt->diffInMilliseconds(now())
                    : null,
                'error_metadata' => json_encode(array_merge($metadata, ['reason' => $reason->value], $details)),
            ]);

        if ($updated === 0) {
            return false;
        }

        $execution->refresh();

        // The query-builder update above fires no model event.
        $this->webhook->send($execution);

        activity()
            ->performedOn($execution)
            ->withProperties(['error' => $reason->errorMessage()])
            ->log('crew.execution_failed');

        app(SyncProjectRunWithCrewExecutionAction::class)->execute($execution);

        $this->notify($execution, $reason);

        return true;
    }

    /** Tell the crew creator and the team owner/admins. Never fails the caller. */
    private function notify(CrewExecution $execution, CrewBudgetBlockReason $reason): void
    {
        try {
            $teamId = (string) $execution->getAttribute('team_id');
            $crewId = (string) $execution->getAttribute('crew_id');
            $creatorId = Crew::withoutGlobalScopes()->whereKey($crewId)->value('user_id');

            $adminIds = Team::find($teamId)?->users()
                ->wherePivotIn('role', [TeamRole::Owner->value, TeamRole::Admin->value])
                ->pluck('users.id')
                ->all() ?? [];

            foreach (array_unique(array_filter([$creatorId, ...$adminIds])) as $userId) {
                $this->notifications->notify(
                    userId: (string) $userId,
                    teamId: $teamId,
                    type: 'budget.exceeded',
                    title: $reason->notificationTitle(),
                    body: $reason->errorMessage(),
                    actionUrl: "/crews/{$crewId}",
                    data: ['crew_execution_id' => $execution->id, 'reason' => $reason->value],
                );
            }
        } catch (\Throwable $e) {
            Log::warning('FailCrewExecutionForBudgetAction: notification failed', [
                'crew_execution_id' => $execution->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
