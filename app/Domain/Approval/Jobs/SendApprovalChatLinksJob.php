<?php

namespace App\Domain\Approval\Jobs;

use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Approval\Services\ApprovalChatMessenger;
use App\Domain\Approval\Services\ApprovalLinkSigner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Posts a new approval to the team's chat connectors with Approve / Reject
 * buttons or links that open signed confirmation links.
 */
class SendApprovalChatLinksJob implements ShouldQueue
{
    use Queueable;

    /** Per-request HTTP timeout; every channel is posted one after another. */
    public const REQUEST_TIMEOUT_SECONDS = ApprovalChatMessenger::REQUEST_TIMEOUT_SECONDS;

    /** Slack, Telegram, Discord, Microsoft Teams, Google Chat, WhatsApp. */
    public const CHANNEL_COUNT = 6;

    /**
     * No retries: a retry would re-post to every channel that already got the
     * message. Failures per channel are already caught and logged.
     */
    public int $tries = 1;

    /**
     * Must exceed CHANNEL_COUNT × REQUEST_TIMEOUT_SECONDS (72s) so slow webhooks
     * cannot get the job killed, and stay below the database queue's retry_after (90s).
     */
    public int $timeout = 85;

    public function __construct(
        public readonly string $approvalRequestId,
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $approval = ApprovalRequest::withoutGlobalScopes()->find($this->approvalRequestId);

        if (! $approval || $approval->getAttribute('status') !== ApprovalStatus::Pending) {
            return;
        }

        $teamId = $approval->getAttribute('team_id');
        if (! is_string($teamId) || $teamId === '') {
            return;
        }

        $signer = app(ApprovalLinkSigner::class);

        $context = $approval->getAttribute('context');
        $context = is_array($context) ? $context : [];
        $summary = $context['ai_summary']['summary'] ?? null;

        app(ApprovalChatMessenger::class)->send(
            teamId: $teamId,
            itemId: (string) $approval->id,
            logKey: 'approval_id',
            title: (string) ($context['experiment_title'] ?? 'Approval request'),
            summary: is_string($summary) && $summary !== '' ? $summary : null,
            inboxUrl: route('approvals.index'),
            approveUrl: $signer->url($approval, 'approve'),
            rejectUrl: $signer->url($approval, 'reject'),
        );
    }
}
