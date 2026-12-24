<?php

namespace App\Domain\Webhook\Listeners;

use App\Domain\Approval\Enums\ApprovalMode;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Webhook\Actions\SendWebhookAction;
use App\Domain\Webhook\Enums\WebhookEvent;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends approval.pending when an approval request or an action proposal starts
 * waiting for a person. Called by NotifyApproversOfPendingApprovalAction, so it
 * follows the same paths as the in-app notification (auto-approved requests skip it).
 * Also sends approval.expiring with the reminder for a request about to expire.
 *
 * The payload never carries the callback secret, the raw context, the proposal
 * payload or form data.
 */
class SendWebhookOnApprovalRequested
{
    public const URL = '/approvals';

    public function __construct(
        private readonly SendWebhookAction $sendWebhook,
    ) {}

    public function forApprovalRequest(ApprovalRequest $approval, string $title, string $summary): void
    {
        try {
            $this->send(
                (string) $approval->getAttribute('team_id'),
                $this->approvalPayload($approval, $title, $summary),
                WebhookEvent::ApprovalPending,
            );
        } catch (Throwable $e) {
            // A webhook failure must never block an approval.
            report($e);
        }
    }

    /**
     * Sends approval.expiring; expires_at is the deadline the request is really lost at.
     */
    public function forExpiringApproval(ApprovalRequest $approval, string $title, string $summary, DateTimeInterface $deadline): void
    {
        try {
            $this->send(
                (string) $approval->getAttribute('team_id'),
                [...$this->approvalPayload($approval, $title, $summary), 'expires_at' => $this->iso($deadline)],
                WebhookEvent::ApprovalExpiring,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function approvalPayload(ApprovalRequest $approval, string $title, string $summary): array
    {
        $context = $approval->getAttribute('context');
        $context = is_array($context) ? $context : [];
        $type = $context['type'] ?? $context['node_type'] ?? null;

        return [
            'kind' => 'approval_request',
            'id' => $approval->id,
            'status' => $this->enumValue($approval->getAttribute('status')),
            'approval_type' => is_string($type) && $type !== '' ? $type : 'approval',
            'title' => $title,
            'summary' => $summary,
            'experiment_id' => $approval->getAttribute('experiment_id'),
            'workflow_node_id' => $approval->getAttribute('workflow_node_id'),
            'credential_id' => $approval->getAttribute('credential_id'),
            // Several creators leave these to the column defaults, so the
            // freshly created model does not hold them in memory.
            'mode' => $this->enumValue($approval->getAttribute('mode') ?? ApprovalMode::InLoop),
            'required_approvals' => $approval->getAttribute('required_approvals') ?? 1,
            'expires_at' => $this->iso($approval->getAttribute('expires_at')),
            'created_at' => $this->iso($approval->getAttribute('created_at')),
            'url' => self::URL,
        ];
    }

    public function forActionProposal(ActionProposal $proposal): void
    {
        try {
            $this->send((string) $proposal->getAttribute('team_id'), [
                'kind' => 'action_proposal',
                'id' => $proposal->id,
                'status' => $this->enumValue($proposal->getAttribute('status')),
                'target_type' => $proposal->getAttribute('target_type'),
                'risk_level' => $proposal->getAttribute('risk_level'),
                'summary' => Str::limit((string) $proposal->getAttribute('summary'), 160),
                'actor_agent_id' => $proposal->getAttribute('actor_agent_id'),
                'expires_at' => $this->iso($proposal->getAttribute('expires_at')),
                'created_at' => $this->iso($proposal->getAttribute('created_at')),
                'url' => self::URL,
            ], WebhookEvent::ApprovalPending);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The approval may be created inside a transaction; do not announce it
     * unless it commits.
     *
     * @param  array<string, mixed>  $data
     */
    private function send(string $teamId, array $data, WebhookEvent $event): void
    {
        DB::afterCommit(function () use ($teamId, $data, $event): void {
            try {
                $this->sendWebhook->execute(
                    event: $event->value,
                    data: $data,
                    teamId: $teamId,
                );
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    private function iso(mixed $value): ?string
    {
        return $value instanceof DateTimeInterface ? $value->format(DATE_ATOM) : null;
    }

    private function enumValue(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
