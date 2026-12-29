<?php

namespace App\Domain\Approval\Actions;

use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Jobs\SendActionProposalChatLinksJob;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Services\NotificationService;
use App\Domain\Webhook\Listeners\SendWebhookOnApprovalRequested;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends the 'approval.requested' notification (in-app, push and email, following
 * each user's preferences) to a team's approvers when a new approval is waiting.
 * Viewer-role members are skipped. A failure here never blocks the approval.
 */
class NotifyApproversOfPendingApprovalAction
{
    public const TYPE = 'approval.requested';

    public const ACTION_URL = '/approvals';

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly SendWebhookOnApprovalRequested $webhooks,
    ) {}

    public function forApprovalRequest(ApprovalRequest $approval): void
    {
        try {
            $teamId = $approval->getAttribute('team_id');
            if ($approval->getAttribute('status') !== ApprovalStatus::Pending || ! is_string($teamId) || $teamId === '') {
                return;
            }

            $context = $approval->getAttribute('context');
            [$title, $body] = $this->describeApprovalRequest(is_array($context) ? $context : []);

            $this->webhooks->forApprovalRequest($approval, $title, $body);

            $this->notifications->notifyTeam(
                teamId: $teamId,
                type: self::TYPE,
                title: $title,
                body: $body,
                actionUrl: self::ACTION_URL,
                data: ['approval_id' => $approval->id, 'url' => self::ACTION_URL],
                excludeUserIds: $this->viewerIds($teamId),
            );
        } catch (Throwable $e) {
            Log::warning('NotifyApproversOfPendingApprovalAction: failed to notify approvers', [
                'approval_id' => $approval->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function forExpiringApproval(ApprovalRequest $approval, CarbonInterface $deadline): void
    {
        try {
            $teamId = $approval->getAttribute('team_id');
            if (! is_string($teamId) || $teamId === '') {
                return;
            }

            $context = $approval->getAttribute('context');
            [$title, $description] = $this->describeApprovalRequest(
                is_array($context) ? $context : [],
                'An approval is still waiting in the inbox.',
            );

            $this->webhooks->forExpiringApproval($approval, $title, $description, $deadline);

            $suffix = ' Expires in '.$deadline->diffForHumans(now(), [
                'syntax' => CarbonInterface::DIFF_ABSOLUTE,
                'parts' => 2,
            ]).'.';
            // Leave room for the '...' that Str::limit appends.
            $body = Str::limit($description, 157 - mb_strlen($suffix)).$suffix;

            $voterIds = DB::table('approval_votes')
                ->where('approval_request_id', $approval->id)
                ->whereNotNull('user_id')
                ->pluck('user_id')
                ->map(fn ($id) => (string) $id)
                ->all();

            $this->notifications->notifyTeam(
                teamId: $teamId,
                type: self::TYPE,
                title: 'Approval expires soon',
                body: $body,
                actionUrl: self::ACTION_URL,
                data: [
                    'approval_id' => $approval->id,
                    'url' => self::ACTION_URL,
                    'reminder' => true,
                    'expires_at' => $deadline->toIso8601String(),
                ],
                excludeUserIds: array_values(array_unique([...$this->viewerIds($teamId), ...$voterIds])),
            );
        } catch (Throwable $e) {
            Log::warning('NotifyApproversOfPendingApprovalAction: failed to remind approvers', [
                'approval_id' => $approval->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function forActionProposal(ActionProposal $proposal): void
    {
        if (! $proposal->isPending() || ! $proposal->team_id) {
            return;
        }

        $this->postToChat($proposal);

        try {
            $this->webhooks->forActionProposal($proposal);

            $exclude = $this->viewerIds((string) $proposal->team_id);
            if ($proposal->actor_user_id) {
                $exclude[] = (string) $proposal->actor_user_id;
            }

            $this->notifications->notifyTeam(
                teamId: (string) $proposal->team_id,
                type: self::TYPE,
                title: 'Action waiting for approval',
                body: Str::limit((string) $proposal->summary, 160),
                actionUrl: self::ACTION_URL,
                data: ['action_proposal_id' => $proposal->id, 'url' => self::ACTION_URL],
                excludeUserIds: array_values(array_unique($exclude)),
            );
        } catch (Throwable $e) {
            Log::warning('NotifyApproversOfPendingApprovalAction: failed to notify approvers', [
                'action_proposal_id' => $proposal->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Opt-in per team: post the proposal to the team's chat connectors. Guarded
     * on its own so it cannot affect the webhook or the notifications.
     */
    private function postToChat(ActionProposal $proposal): void
    {
        $logFailure = fn (Throwable $e) => Log::warning('NotifyApproversOfPendingApprovalAction: failed to post to chat', [
            'action_proposal_id' => $proposal->id,
            'error' => $e->getMessage(),
        ]);

        try {
            $team = Team::withoutGlobalScopes()->find($proposal->team_id);
            if (($team?->settings['approval_chat_links'] ?? false) !== true) {
                return;
            }

            DB::afterCommit(function () use ($proposal, $logFailure): void {
                try {
                    SendActionProposalChatLinksJob::dispatch($proposal->id);
                } catch (Throwable $e) {
                    $logFailure($e);
                }
            });
        } catch (Throwable $e) {
            $logFailure($e);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{0: string, 1: string}
     */
    private function describeApprovalRequest(array $context, string $fallback = 'A new approval is waiting in the inbox.'): array
    {
        $type = $context['type'] ?? $context['node_type'] ?? null;
        $experiment = $this->str($context['experiment_title'] ?? null);

        return match ($type) {
            'clarification' => [
                'Agent needs clarification',
                Str::limit($this->str($context['question'] ?? null) ?? 'An agent is waiting for your answer.', 160),
            ],
            'credential_review' => [
                'Credential waiting for review',
                Str::limit('Review credential: '.($this->str($context['credential_name'] ?? null) ?? 'unnamed'), 160),
            ],
            'human_task' => [
                'Human task waiting',
                Str::limit($this->str($context['node_label'] ?? null) ?? ($experiment ?? 'A workflow is waiting for you.'), 160),
            ],
            default => [
                'Approval requested',
                Str::limit($experiment ?? $fallback, 160),
            ],
        };
    }

    private function str(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return list<string>
     */
    private function viewerIds(string $teamId): array
    {
        return DB::table('team_user')
            ->where('team_id', $teamId)
            ->where('role', 'viewer')
            ->pluck('user_id')
            ->map(fn ($id) => (string) $id)
            ->values()
            ->all();
    }
}
