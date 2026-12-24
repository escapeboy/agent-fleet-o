<?php

namespace App\Domain\Approval\Actions;

use App\Domain\Approval\Enums\ApprovalMode;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Experiment\Models\Experiment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reminds a team's approvers, at most once per request, that a pending approval
 * is about to expire.
 */
class RemindApproversOfExpiringApprovalsAction
{
    /** Longest lead time before the deadline. */
    private const MAX_LEAD_SECONDS = 12 * 3600;

    /** Lead time as a share of the request's lifetime, for short windows. */
    private const LEAD_FRACTION = 0.25;

    public function __construct(
        private readonly NotifyApproversOfPendingApprovalAction $notify,
    ) {}

    public function execute(): int
    {
        $window = [now(), now()->addSeconds(self::MAX_LEAD_SECONDS)];
        $reminded = 0;

        ApprovalRequest::withoutGlobalScopes()
            ->where('status', ApprovalStatus::Pending->value)
            ->where('mode', ApprovalMode::InLoop->value)
            ->whereNull('expiry_reminded_at')
            ->whereNull('chatbot_message_id')
            ->where(function (Builder $query) use ($window): void {
                $query->whereBetween('expires_at', $window)
                    ->orWhere(function (Builder $query) use ($window): void {
                        $query->whereNotNull('workflow_node_id')
                            ->whereBetween('sla_deadline', $window);
                    });
            })
            ->with(['experiment' => fn ($query) => $query->withoutGlobalScopes()])
            ->chunkById(200, function ($approvals) use (&$reminded): void {
                foreach ($approvals as $approval) {
                    /** @var ApprovalRequest $approval */
                    $deadline = $approval->effectiveDeadline();

                    if ($deadline === null || ! $this->isDue($approval, $deadline) || ! $this->claim($approval)) {
                        continue;
                    }

                    $this->notify->forExpiringApproval($approval, $deadline);
                    $reminded++;
                }
            });

        return $reminded;
    }

    private function isDue(ApprovalRequest $approval, CarbonInterface $deadline): bool
    {
        if ($deadline->isPast()) {
            return false;
        }

        $experiment = $approval->getRelationValue('experiment');
        if ($experiment instanceof Experiment && $experiment->status->isTerminal()) {
            return false;
        }

        $lead = (float) self::MAX_LEAD_SECONDS;
        $createdAt = $approval->getAttribute('created_at');
        if ($createdAt instanceof CarbonInterface) {
            $lead = min($lead, $createdAt->diffInSeconds($deadline) * self::LEAD_FRACTION);
        }

        return now()->diffInSeconds($deadline) <= $lead;
    }

    /**
     * Only one of several overlapping runs wins, and a decision made at the
     * same moment is respected.
     */
    private function claim(ApprovalRequest $approval): bool
    {
        return ApprovalRequest::withoutGlobalScopes()
            ->whereKey($approval->id)
            ->where('status', ApprovalStatus::Pending->value)
            ->whereNull('expiry_reminded_at')
            ->update(['expiry_reminded_at' => now()]) === 1;
    }
}
