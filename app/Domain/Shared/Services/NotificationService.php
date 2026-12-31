<?php

namespace App\Domain\Shared\Services;

use App\Domain\Shared\Jobs\SendPushNotificationJob;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Domain\Shared\Notifications\AlertEmailNotification;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class NotificationService
{
    /**
     * Types that are emailed from here. They are raised only through this
     * service and have no mailer of their own. Never add a type that has its
     * own mailer: its users would get two emails.
     */
    public const EMAIL_TYPES = [
        'approval.requested',
        'approval.escalated',
        'human_task.sla_breached',
        'budget.exceeded',
        'agent.budget.warning',
        'agent.run_cap.reached',
        'agent.risk.high',
        'usage.alert',
        'member.budget.warning',
        'experiment.budget.warning',
        'crew.execution.failed',
        'project.schedule.stopped',
    ];

    /** Alert emails allowed per user and type within the window. */
    public const EMAIL_LIMIT = 10;

    public const EMAIL_LIMIT_WINDOW_SECONDS = 3600;

    /**
     * Create an in-app notification for a user and optionally dispatch a push
     * and an alert email. Respects the user's notification_preferences.
     *
     * Pass allowEmail: false when the type or text is free-form input.
     */
    public function notify(
        string $userId,
        string $teamId,
        string $type,
        string $title,
        string $body,
        ?string $actionUrl = null,
        ?array $data = null,
        bool $allowEmail = true,
    ): ?UserNotification {
        try {
            $user = User::find($userId);
        } catch (QueryException) {
            return null;
        }

        if (! $user) {
            return null;
        }

        $notification = null;

        if ($user->prefersChannel($type, 'in_app')) {
            $notification = UserNotification::create([
                'user_id' => $userId,
                'team_id' => $teamId,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'action_url' => $actionUrl,
                'data' => $data,
            ]);
        }

        if ($user->prefersChannel($type, 'push')) {
            SendPushNotificationJob::dispatch($userId, $title, $body, $actionUrl, $type);
        }

        if ($allowEmail) {
            $this->sendAlertEmail($user, $teamId, $type, $title, $body, $actionUrl);
        }

        return $notification;
    }

    /**
     * A failure here never breaks the caller or the other channels.
     */
    private function sendAlertEmail(User $user, string $teamId, string $type, string $title, string $body, ?string $actionUrl): void
    {
        try {
            if (! in_array($type, self::EMAIL_TYPES, true) || ! $user->prefersChannel($type, 'mail')) {
                return;
            }

            $team = Team::find($teamId);
            if (! $team || ($team->owner_id !== $user->id && ! $user->teams()->whereKey($team->id)->exists())) {
                return;
            }

            // The column is optional: a standalone install does not have it.
            if ($team->getAttributes()['is_demo'] ?? false) {
                return;
            }

            $sent = RateLimiter::attempt(
                "alert-email:{$user->id}:{$type}",
                self::EMAIL_LIMIT,
                fn () => $user->notify(new AlertEmailNotification($type, $title, $body, $actionUrl, (string) $team->name)),
                self::EMAIL_LIMIT_WINDOW_SECONDS,
            );

            if (! $sent) {
                Log::debug('NotificationService: alert email skipped by rate limit', [
                    'user_id' => $user->id,
                    'type' => $type,
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('NotificationService: failed to send alert email', [
                'user_id' => $user->id,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Notify all members of a team.
     */
    public function notifyTeam(
        string $teamId,
        string $type,
        string $title,
        string $body,
        ?string $actionUrl = null,
        ?array $data = null,
        array $excludeUserIds = [],
        bool $allowEmail = true,
    ): Collection {
        $users = User::whereHas('teams', fn ($q) => $q->where('teams.id', $teamId))
            ->when($excludeUserIds, fn ($q) => $q->whereNotIn('id', $excludeUserIds))
            ->get(['id', 'notification_preferences']);

        return $users->map(fn (User $user) => $this->notify(
            userId: $user->id,
            teamId: $teamId,
            type: $type,
            title: $title,
            body: $body,
            actionUrl: $actionUrl,
            data: $data,
            allowEmail: $allowEmail,
        ))->filter();
    }

    public function unreadCount(string $userId, string $teamId): int
    {
        return UserNotification::where('user_id', $userId)
            ->where('team_id', $teamId)
            ->whereNull('read_at')
            ->count();
    }

    public function markAllRead(string $userId, string $teamId): void
    {
        UserNotification::where('user_id', $userId)
            ->where('team_id', $teamId)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }
}
