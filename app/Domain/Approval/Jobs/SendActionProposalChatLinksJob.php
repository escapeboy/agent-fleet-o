<?php

namespace App\Domain\Approval\Jobs;

use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Services\ApprovalChatMessenger;
use App\Domain\Approval\Services\ApprovalLinkSigner;
use App\Domain\Approval\Services\PasskeyStepUp;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Posts an action proposal waiting for a human to the team's chat connectors
 * with signed Approve / Reject links. Proposals that may need a passkey
 * step-up get an inbox link only. The payload and lineage are never sent.
 */
class SendActionProposalChatLinksJob implements ShouldQueue
{
    use Queueable;

    /** No retries: a retry would re-post to channels that already got the message. */
    public int $tries = 1;

    /** Same budget as SendApprovalChatLinksJob: every channel may time out. */
    public int $timeout = 85;

    public function __construct(
        public readonly string $actionProposalId,
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $proposal = ActionProposal::withoutGlobalScopes()->find($this->actionProposalId);

        if (! $proposal || ! $proposal->isPending() || $proposal->isExpired() || ! $proposal->team_id) {
            return;
        }

        $approveUrl = null;
        $rejectUrl = null;
        if (! app(PasskeyStepUp::class)->mayBeRequiredFor($proposal)) {
            $signer = app(ApprovalLinkSigner::class);
            $approveUrl = $signer->proposalUrl($proposal, 'approve');
            $rejectUrl = $signer->proposalUrl($proposal, 'reject');
        }

        $summary = Str::limit((string) $proposal->summary, 160);

        app(ApprovalChatMessenger::class)->send(
            teamId: (string) $proposal->team_id,
            itemId: (string) $proposal->id,
            logKey: 'action_proposal_id',
            title: "Action waiting for approval ({$proposal->risk_level} risk)",
            summary: $summary !== '' ? $summary : null,
            inboxUrl: route('approvals.index', ['activeView' => 'actions']),
            approveUrl: $approveUrl,
            rejectUrl: $rejectUrl,
        );
    }
}
