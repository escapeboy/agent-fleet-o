<?php

namespace App\Domain\Approval\Actions;

use App\Domain\Approval\Enums\ApprovalMode;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Jobs\SendApprovalChatLinksJob;
use App\Domain\Approval\Jobs\SummarizeApprovalJob;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Outbound\Models\OutboundProposal;
use App\Domain\Shared\Models\Team;
use App\Models\GlobalSetting;
use Illuminate\Support\Facades\DB;

class CreateApprovalRequestAction
{
    public function execute(
        Experiment $experiment,
        ?OutboundProposal $outboundProposal = null,
        array $context = [],
        ApprovalMode $mode = ApprovalMode::InLoop,
        ?int $interventionWindowSeconds = null,
        int $requiredApprovals = 1,
    ): ApprovalRequest {
        $team = $experiment->team_id ? Team::withoutGlobalScopes()->find($experiment->team_id) : null;
        $teamTimeout = $team?->settings['approval_timeout_hours'] ?? null;
        $defaultTimeout = $experiment->constraints['approval_timeout_hours']
            ?? $teamTimeout
            ?? GlobalSetting::get('approval_timeout_hours', 48);

        // on_loop: default intervention window is 1 hour if not specified
        $windowSeconds = $mode === ApprovalMode::OnLoop
            ? ($interventionWindowSeconds ?? 3600)
            : null;

        $approval = ApprovalRequest::withoutGlobalScopes()->create([
            'experiment_id' => $experiment->id,
            'team_id' => $experiment->team_id,
            'outbound_proposal_id' => $outboundProposal?->id,
            'status' => ApprovalStatus::Pending,
            'required_approvals' => max(1, $requiredApprovals),
            'mode' => $mode,
            'intervention_window_seconds' => $windowSeconds,
            'context' => array_merge($context, [
                'experiment_title' => $experiment->title,
                'experiment_thesis' => $experiment->thesis,
                'iteration' => $experiment->current_iteration,
            ]),
            'expires_at' => now()->addHours($defaultTimeout),
        ]);

        // Jobs and messages wait for the surrounding transaction, if any, so they
        // never see a missing row or announce a rolled-back one.

        // Opt-in per team: enrich the approval card with an LLM risk summary
        // off the request path. Failure inside the job never blocks approval.
        if (($team?->settings['approval_ai_summary'] ?? false) === true) {
            DB::afterCommit(fn () => SummarizeApprovalJob::dispatch($approval->id));
        }

        // Opt-in per team: post the approval to the team's own Slack/Telegram
        // channel with signed Approve/Reject links. Never blocks approval.
        if (($team?->settings['approval_chat_links'] ?? false) === true) {
            DB::afterCommit(fn () => SendApprovalChatLinksJob::dispatch($approval->id));
        }

        // Tell the team's approvers a new approval is waiting. Never blocks approval.
        // Experiments with constraints.auto_approve have their approval flipped to
        // Approved by the caller right after this, so nobody needs to be alerted.
        $autoApproved = ! empty($experiment->constraints['auto_approve'])
            || ! empty($context['auto_approved']);

        if (! $autoApproved) {
            DB::afterCommit(fn () => app(NotifyApproversOfPendingApprovalAction::class)->forApprovalRequest($approval));
        }

        return $approval;
    }
}
