<?php

namespace App\Domain\Project\Actions;

use App\Domain\Credential\Services\SecretRedactor;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Enums\ProjectStatus;
use App\Domain\Project\Models\Project;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Stops a continuous project that reached its limit of consecutive failed runs and tells its owner once.
 */
class StopProjectAfterFailuresAction
{
    private const ERROR_MAX_LENGTH = 200;

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly SecretRedactor $redactor,
    ) {}

    public function execute(Project $project, int $failures): void
    {
        // The locked check makes the notice go out once when both stop paths meet.
        $previous = DB::transaction(function () use ($project): ?ProjectStatus {
            $stored = Project::withoutGlobalScopes()->lockForUpdate()->find($project->id);

            // The failures were counted before the lock: a restart since then has made them void.
            if (! $stored || $this->restartedSince($project, $stored)) {
                return null;
            }

            // getAttribute(): PHPStan reads column types from the migration, not the casts.
            $status = $stored->getAttribute('status');

            if ($status !== ProjectStatus::Failed) {
                $stored->update(['status' => ProjectStatus::Failed]);
            }

            $project->setAttribute('status', ProjectStatus::Failed);
            $project->syncOriginalAttribute('status');

            return $status;
        });

        if ($previous !== ProjectStatus::Active && $previous !== ProjectStatus::Paused) {
            return;
        }

        DB::afterCommit(function () use ($project, $failures): void {
            try {
                $this->notifyOwner($project, $failures);
            } catch (Throwable $e) {
                Log::warning("Project {$project->id}: failed to send the stopped notice", [
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    private function restartedSince(Project $project, Project $stored): bool
    {
        return $stored->getAttribute('started_at')?->getTimestamp() !== $project->getAttribute('started_at')?->getTimestamp();
    }

    /** A redaction error must not cost the owner the notice. */
    private function redact(string $error): string
    {
        try {
            return $this->redactor->redactString($error)->text;
        } catch (Throwable $e) {
            report($e);

            return SecretRedactor::FAILED;
        }
    }

    private function notifyOwner(Project $project, int $failures): void
    {
        $team = Team::find($project->team_id);

        if (! $team) {
            return;
        }

        $userId = $project->user_id === $team->owner_id || $team->users()->whereKey($project->user_id)->exists()
            ? $project->user_id
            : $team->owner_id;

        $body = "Project \"{$project->title}\" was stopped after {$failures} consecutive failed runs. "
            .'Its schedule will not run again until you restart it.';

        $error = $project->runs()
            ->reorder()
            ->where('status', ProjectRunStatus::Failed)
            ->latest('created_at')
            ->first()
            ?->getAttribute('error_message');

        if ($error) {
            $body .= ' Last error: '.mb_substr($this->redact($error), 0, self::ERROR_MAX_LENGTH);
        }

        $url = "/projects/{$project->id}";

        $this->notifications->notify(
            userId: $userId,
            teamId: $team->id,
            type: 'project.schedule.stopped',
            title: 'Project Stopped After Repeated Failures',
            body: $body,
            actionUrl: $url,
            data: [
                'project_id' => $project->id,
                'consecutive_failures' => $failures,
                'url' => $url,
            ],
        );
    }
}
