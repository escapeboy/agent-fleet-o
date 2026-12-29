<?php

namespace App\Domain\Crew\Actions;

use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Services\NotificationService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class NotifyCrewExecutionFailedAction
{
    public function __construct(private readonly NotificationService $notifications) {}

    /** Tell the crew creator and the team owner/admins. Never fails the caller. */
    public function execute(CrewExecution $execution): void
    {
        try {
            $teamId = (string) $execution->getAttribute('team_id');
            $crewId = (string) $execution->getAttribute('crew_id');
            $team = Team::withoutGlobalScopes()->find($teamId);

            if (! $team) {
                return;
            }

            $crew = Crew::withoutGlobalScopes()->find($crewId);
            $creatorId = $crew?->getAttribute('user_id');

            $userIds = $team->users()
                ->wherePivotIn('role', [TeamRole::Owner->value, TeamRole::Admin->value])
                ->pluck('users.id')
                ->push($team->getAttribute('owner_id'));

            if ($creatorId && $team->users()->whereKey($creatorId)->exists()) {
                $userIds->push($creatorId);
            }

            $url = "/crews/{$crewId}";
            $metadata = $execution->getAttribute('error_metadata');
            $reason = is_array($metadata) ? ($metadata['reason'] ?? null) : null;
            $body = 'Crew "'.$crew?->getAttribute('name').'" failed: '
                .Str::limit((string) $execution->getAttribute('error_message'), 200);

            foreach ($userIds->filter()->unique() as $userId) {
                // One recipient's error must not cost the others their alert.
                try {
                    $this->notifications->notify(
                        userId: (string) $userId,
                        teamId: $teamId,
                        type: 'crew.execution.failed',
                        title: 'Crew Execution Failed',
                        body: $body,
                        actionUrl: $url,
                        data: [
                            'crew_execution_id' => $execution->id,
                            'url' => $url,
                            ...($reason === null ? [] : ['reason' => $reason]),
                        ],
                    );
                } catch (\Throwable $e) {
                    $this->logFailure($execution, $e, (string) $userId);
                }
            }
        } catch (\Throwable $e) {
            $this->logFailure($execution, $e);
        }
    }

    private function logFailure(CrewExecution $execution, \Throwable $e, ?string $userId = null): void
    {
        Log::warning('NotifyCrewExecutionFailedAction: notification failed', [
            'crew_execution_id' => $execution->id,
            'user_id' => $userId,
            'error' => $e->getMessage(),
        ]);
    }
}
