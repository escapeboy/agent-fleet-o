<?php

namespace App\Domain\Webhook\Listeners;

use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Webhook\Actions\SendWebhookAction;
use App\Domain\Webhook\Enums\WebhookEvent;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends approval.pending when an approval request or an action proposal starts
 * waiting for a person. Called by NotifyApproversOfPendingApprovalAction, so it
 * follows the same paths as the in-app notification (auto-approved requests skip it).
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
            $context = $approval->getAttribute('context');
            $context = is_array($context) ? $context : [];
            $type = $context['type'] ?? $context['node_type'] ?? null;

            $this->sendWebhook->execute(
                event: WebhookEvent::ApprovalPending->value,
                data: [
                    'kind' => 'approval_request',
                    'id' => $approval->id,
                    'status' => $this->enumValue($approval->getAttribute('status')),
                    'approval_type' => is_string($type) && $type !== '' ? $type : 'approval',
                    'title' => $title,
                    'summary' => $summary,
                    'experiment_id' => $approval->getAttribute('experiment_id'),
                    'workflow_node_id' => $approval->getAttribute('workflow_node_id'),
                    'credential_id' => $approval->getAttribute('credential_id'),
                    'mode' => $this->enumValue($approval->getAttribute('mode')),
                    'required_approvals' => $approval->getAttribute('required_approvals'),
                    'expires_at' => $this->iso($approval->getAttribute('expires_at')),
                    'created_at' => $this->iso($approval->getAttribute('created_at')),
                    'url' => self::URL,
                ],
                teamId: (string) $approval->getAttribute('team_id'),
            );
        } catch (Throwable $e) {
            // A webhook failure must never block an approval.
            report($e);
        }
    }

    public function forActionProposal(ActionProposal $proposal): void
    {
        try {
            $this->sendWebhook->execute(
                event: WebhookEvent::ApprovalPending->value,
                data: [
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
                ],
                teamId: (string) $proposal->getAttribute('team_id'),
            );
        } catch (Throwable $e) {
            report($e);
        }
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
