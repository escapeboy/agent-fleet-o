<?php

namespace App\Domain\Approval\Jobs;

use App\Domain\Approval\Actions\CreatePermissionDenialProposalsAction;
use App\Domain\Approval\Actions\NotifyApproversOfPendingApprovalAction;
use App\Domain\Approval\Enums\ActionProposalStatus;
use App\Domain\Approval\Events\ActionProposalApproved;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Services\ActionProposalModelReviewer;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Audit\Services\OcsfMapper;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Services\ToolDefinitionPinner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Opt-in (team setting `approval_model_review`) second-model review of a
 * pending low/medium-risk action proposal. The model may approve it or hand
 * it to a human; it never rejects. High/critical risk, policy-governed and
 * owner/admin-only proposal types are never reviewed. Every decision is
 * written to the audit log and recorded in rubric_breakdown.model_review.
 */
class ReviewActionProposalJob implements ShouldQueue
{
    use Queueable;

    public const SETTING = 'approval_model_review';

    /** Proposal types whose approval is reserved for owners/admins. */
    public const EXCLUDED_TARGET_TYPES = [
        ToolDefinitionPinner::TARGET_TYPE,
        CreatePermissionDenialProposalsAction::TARGET_TYPE,
    ];

    public const REVIEWABLE_RISK_LEVELS = ['low', 'medium'];

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(
        public readonly string $actionProposalId,
    ) {
        $this->onQueue('ai-calls');
    }

    /**
     * Whether the proposal may be handed to the model reviewer. Shared by the
     * dispatcher and the job so both apply the same hard gates.
     */
    public static function isEligible(ActionProposal $proposal): bool
    {
        if (! $proposal->isPending() || $proposal->isExpired()) {
            return false;
        }

        if (! in_array(strtolower((string) $proposal->risk_level), self::REVIEWABLE_RISK_LEVELS, true)) {
            return false;
        }

        if (in_array((string) $proposal->target_type, self::EXCLUDED_TARGET_TYPES, true)) {
            return false;
        }

        if ($proposal->agent_policy_version_id !== null) {
            return false;
        }

        $team = $proposal->team_id ? Team::withoutGlobalScopes()->find($proposal->team_id) : null;

        return ($team?->settings[self::SETTING] ?? false) === true;
    }

    public function handle(ActionProposalModelReviewer $reviewer): void
    {
        $proposal = ActionProposal::withoutGlobalScopes()->find($this->actionProposalId);

        if (! $proposal) {
            return;
        }

        if (! self::isEligible($proposal)) {
            // No model review will happen (e.g. the team turned it off after
            // dispatch); a still-open proposal now waits for a human.
            $this->notifyIfStillWaiting($proposal);

            return;
        }

        try {
            $result = $reviewer->review($proposal);
        } catch (Throwable $e) {
            Log::warning('ReviewActionProposalJob failed', [
                'action_proposal_id' => $this->actionProposalId,
                'error' => $e->getMessage(),
            ]);

            if ($this->recordOnPendingProposal($proposal, [
                'error' => Str::limit($e->getMessage(), 500),
                'reviewed_at' => now()->toIso8601String(),
            ])) {
                $this->notifyApprovers($proposal);
            }

            return;
        }

        $review = [
            'decision' => $result['decision'],
            'reason' => $result['reason'],
            'provider' => $result['provider'],
            'model' => $result['model'],
            'reviewed_at' => now()->toIso8601String(),
        ];

        if ($result['decision'] === ActionProposalModelReviewer::APPROVE) {
            $breakdown = $proposal->rubric_breakdown ?? [];
            $breakdown['model_review'] = $review;

            // Conditional update: if a human decided first, or the approval
            // window closed during the model call, nothing changes.
            $updated = ActionProposal::withoutGlobalScopes()
                ->whereKey($proposal->id)
                ->where('status', ActionProposalStatus::Pending->value)
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->update([
                    'status' => ActionProposalStatus::Approved->value,
                    'decided_at' => now(),
                    'decision_reason' => Str::limit(
                        "Approved by model review ({$result['provider']}/{$result['model']}): {$result['reason']}",
                        1000,
                    ),
                    'rubric_breakdown' => $this->encodeBreakdown($breakdown),
                ]);

            if ($updated !== 1) {
                return;
            }

            $proposal->refresh();
            // Audit before dispatching so a failing listener/queue push cannot
            // leave an approved proposal without its audit entry.
            $this->audit($proposal, 'action_proposal.model_approved', $result);
            ActionProposalApproved::dispatch($proposal);

            return;
        }

        if ($this->recordOnPendingProposal($proposal, $review)) {
            $this->audit($proposal, 'action_proposal.model_escalated', $result);
            $this->notifyApprovers($proposal);
        }
    }

    /**
     * The job died (timeout, worker crash) before handing the proposal back:
     * tell the approvers so a still-open proposal is not left unseen.
     */
    public function failed(?Throwable $exception = null): void
    {
        $proposal = ActionProposal::withoutGlobalScopes()->find($this->actionProposalId);

        if ($proposal) {
            $this->notifyIfStillWaiting($proposal);
        }
    }

    private function notifyIfStillWaiting(ActionProposal $proposal): void
    {
        if ($proposal->isPending() && ! $proposal->isExpired()) {
            $this->notifyApprovers($proposal);
        }
    }

    /**
     * The proposal is now waiting for a human: tell the team's approvers.
     */
    private function notifyApprovers(ActionProposal $proposal): void
    {
        app(NotifyApproversOfPendingApprovalAction::class)->forActionProposal($proposal->refresh());
    }

    /**
     * Merge the model_review entry into rubric_breakdown while the proposal is
     * still pending. Never changes the status.
     *
     * @param  array<string, mixed>  $review
     */
    private function recordOnPendingProposal(ActionProposal $proposal, array $review): bool
    {
        $breakdown = $proposal->rubric_breakdown ?? [];
        $breakdown['model_review'] = $review;

        return ActionProposal::withoutGlobalScopes()
            ->whereKey($proposal->id)
            ->where('status', ActionProposalStatus::Pending->value)
            ->update(['rubric_breakdown' => $this->encodeBreakdown($breakdown)]) === 1;
    }

    /**
     * Invalid UTF-8 (e.g. in a gateway error message) is substituted rather
     * than turning the column value into `false`.
     *
     * @param  array<string, mixed>  $breakdown
     */
    private function encodeBreakdown(array $breakdown): string
    {
        return json_encode($breakdown, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array{decision: string, reason: string, provider: string, model: string}  $result
     */
    private function audit(ActionProposal $proposal, string $event, array $result): void
    {
        $ocsf = OcsfMapper::classify($event);

        AuditEntry::withoutGlobalScopes()->create([
            'team_id' => $proposal->team_id,
            'user_id' => null,
            'event' => $event,
            'ocsf_class_uid' => $ocsf['class_uid'],
            'ocsf_severity_id' => $ocsf['severity_id'],
            'subject_type' => ActionProposal::class,
            'subject_id' => $proposal->id,
            'properties' => [
                'decision' => $result['decision'],
                'reason' => $result['reason'],
                'provider' => $result['provider'],
                'model' => $result['model'],
                'risk_level' => $proposal->risk_level,
                'target_type' => $proposal->target_type,
                'rubric_score' => $proposal->rubric_score,
            ],
            'created_at' => now(),
        ]);
    }
}
