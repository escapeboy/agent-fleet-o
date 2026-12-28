<?php

namespace App\Mcp\Tools\Shared;

use App\Domain\Shared\Models\UserNotification;
use App\Domain\Shared\Services\NotificationPreferencesService;
use App\Domain\Shared\Services\NotificationService;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('read')]
class NotificationTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'notification_manage';

    protected string $description = 'List unread notifications, send in-app/push notifications, mark as read, or manage notification preferences.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()
                ->description('One of: list_unread | send | mark_read | mark_all_read | get_preferences | update_preferences')
                ->enum(['list_unread', 'send', 'mark_read', 'mark_all_read', 'get_preferences', 'update_preferences'])
                ->required(),
            'notification_id' => $schema->string()
                ->description('Required for mark_read. The notification UUID to mark as read.'),
            'title' => $schema->string()
                ->description('Required for send. Notification title.'),
            'body' => $schema->string()
                ->description('Required for send. Notification body text.'),
            'type' => $schema->string()
                ->description('For send. Notification type (e.g. agent_alert, budget_warning, info).'),
            'action_url' => $schema->string()
                ->description('For send. Optional URL the user can click to navigate.'),
            'user_id' => $schema->string()
                ->description('For send. Target user ID. If omitted, notifies all team members.'),
            'preferences' => $schema->object()
                ->description('For update_preferences. Map of notification_type => array of channels (in_app, mail, push). E.g. {"experiment.stuck": ["in_app","mail","push"]}. Types left out keep their saved value.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'action' => 'required|in:list_unread,send,mark_read,mark_all_read,get_preferences,update_preferences',
            'notification_id' => 'nullable|string',
            'title' => 'nullable|string|max:200',
            'body' => 'nullable|string|max:1000',
            'type' => 'nullable|string|max:50',
            'action_url' => 'nullable|url',
            'user_id' => 'nullable|string',
            'preferences' => 'nullable|array',
        ]);

        $user = auth()->user();
        $team = $user?->currentTeam;

        if (! $user || ! $team) {
            return $this->permissionDeniedError('No authenticated user or team context.');
        }

        $service = app(NotificationService::class);

        return match ($validated['action']) {
            'list_unread' => $this->listUnread($user->id, $team->id),
            'send' => $this->send($validated, $team->id, $user->id, $service),
            'mark_read' => $this->markRead($validated['notification_id'] ?? null, $user->id),
            'mark_all_read' => $this->markAllRead($user->id, $team->id, $service),
            'get_preferences' => $this->getPreferences($user),
            'update_preferences' => $this->updatePreferences($validated, $user),
        };
    }

    private function listUnread(string $userId, string $teamId): Response
    {
        $notifications = UserNotification::where('user_id', $userId)
            ->where('team_id', $teamId)
            ->whereNull('read_at')
            ->orderByDesc('created_at')
            ->limit(20)
            ->get(['id', 'type', 'title', 'body', 'action_url', 'created_at']);

        return Response::text(json_encode([
            'unread_count' => $notifications->count(),
            'notifications' => $notifications->map(fn ($n) => [
                'id' => $n->id,
                'type' => $n->type,
                'title' => $n->title,
                'body' => $n->body,
                'action_url' => $n->action_url,
                'created_at' => $n->created_at->toIso8601String(),
            ]),
        ]));
    }

    private function send(array $data, string $teamId, string $currentUserId, NotificationService $service): Response
    {
        if (empty($data['title']) || empty($data['body'])) {
            return $this->invalidArgumentError('title and body are required for send action.');
        }

        if (! empty($data['user_id'])) {
            $notification = $service->notify(
                userId: $data['user_id'],
                teamId: $teamId,
                type: $data['type'] ?? 'agent_info',
                title: $data['title'],
                body: $data['body'],
                actionUrl: $data['action_url'] ?? null,
                // Free-form input must not become a way to email arbitrary content.
                allowEmail: false,
            );

            return Response::text(json_encode([
                'success' => true,
                'notification_id' => $notification?->id,
            ]));
        }

        $notifications = $service->notifyTeam(
            teamId: $teamId,
            type: $data['type'] ?? 'agent_info',
            title: $data['title'],
            body: $data['body'],
            actionUrl: $data['action_url'] ?? null,
            allowEmail: false,
        );

        return Response::text(json_encode([
            'success' => true,
            'notified_count' => $notifications->count(),
        ]));
    }

    private function markRead(?string $notificationId, string $userId): Response
    {
        if (! $notificationId) {
            return $this->invalidArgumentError('notification_id is required for mark_read action.');
        }

        $notification = UserNotification::find($notificationId);
        if (! $notification || $notification->user_id !== $userId) {
            return $this->notFoundError('notification');
        }

        $notification->markAsRead();

        return Response::text(json_encode(['success' => true, 'notification_id' => $notificationId]));
    }

    private function markAllRead(string $userId, string $teamId, NotificationService $service): Response
    {
        $service->markAllRead($userId, $teamId);

        return Response::text(json_encode(['success' => true]));
    }

    private function getPreferences(User $user): Response
    {
        $prefs = app(NotificationPreferencesService::class)->getForUser($user);

        return Response::text(json_encode([
            'preferences' => $prefs,
            'available_channels' => NotificationPreferencesService::availableChannels(),
        ]));
    }

    private function updatePreferences(array $data, User $user): Response
    {
        if (empty($data['preferences'])) {
            return $this->invalidArgumentError('preferences object is required for update_preferences action.');
        }

        $preferences = (array) $data['preferences'];
        $available = NotificationPreferencesService::availableChannels();

        if (array_intersect_key($preferences, $available) === []) {
            return $this->invalidArgumentError(
                'No known notification type given. Valid types: '.implode(', ', array_keys($available)).'.',
            );
        }

        app(NotificationPreferencesService::class)->updateForUser($user, $preferences);

        return Response::text(json_encode([
            'success' => true,
            'preferences' => $user->getPreferences(),
            'ignored_types' => array_keys(array_diff_key($preferences, $available)),
        ]));
    }
}
