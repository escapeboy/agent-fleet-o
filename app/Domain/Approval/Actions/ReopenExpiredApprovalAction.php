<?php

namespace App\Domain\Approval\Actions;

use App\Domain\Approval\Enums\ApprovalMode;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Audit\Services\OcsfMapper;
use App\Domain\Experiment\Actions\TransitionExperimentAction;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Outbound\Enums\OutboundProposalStatus;
use App\Domain\Outbound\Models\OutboundProposal;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Scopes\TeamScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * "Ask again": returns a run whose standard approval expired to the approval
 * step with a new pending request. The expired request stays as history.
 */
class ReopenExpiredApprovalAction
{
    /** Context types of the standard run approvals. */
    private const STANDARD_TYPES = [null, '', 'website_review'];

    public function __construct(
        private readonly CreateApprovalRequestAction $createApproval,
        private readonly TransitionExperimentAction $transition,
    ) {}

    public function execute(ApprovalRequest $approvalRequest, string $actorId): ApprovalRequest
    {
        return DB::transaction(function () use ($approvalRequest, $actorId): ApprovalRequest {
            // Same lock order as ApproveAction: the request, then the experiment.
            $old = ApprovalRequest::withoutGlobalScopes()
                ->whereKey($approvalRequest->id)
                ->lockForUpdate()
                ->first();

            // getAttribute(): PHPStan reads column types from the migration, not the casts.
            if (! $old || $old->getAttribute('status') !== ApprovalStatus::Expired) {
                throw new InvalidArgumentException('Only an expired approval can be asked again.');
            }

            $experiment = Experiment::withoutGlobalScopes()
                ->whereKey($old->experiment_id)
                ->lockForUpdate()
                ->first();

            $this->assertReopenable($old, $experiment);

            $context = array_diff_key(
                $this->context($old),
                array_flip(['ai_summary', 'ai_summary_error', 'auto_approved']),
            );
            $context['reopened_from_approval_id'] = $old->id;

            $new = $this->createApproval->execute(
                experiment: $experiment,
                outboundProposal: $old->outbound_proposal_id
                    ? OutboundProposal::withoutGlobalScopes()->find($old->outbound_proposal_id)
                    : null,
                context: $context,
                mode: $old->getAttribute('mode') ?? ApprovalMode::InLoop,
                interventionWindowSeconds: $old->getAttribute('intervention_window_seconds'),
                requiredApprovals: (int) $old->getAttribute('required_approvals'),
            );

            if ($old->callback_url) {
                $new->update([
                    'callback_url' => $old->callback_url,
                    'callback_secret' => $old->callback_secret,
                ]);
            }

            $this->reopenOutboundProposals($old, $experiment);

            $this->transition->execute(
                experiment: $experiment,
                toState: ExperimentStatus::AwaitingApproval,
                reason: 'Expired approval asked again',
                actorId: $actorId,
            );

            $ocsf = OcsfMapper::classify('approval.reopened');
            AuditEntry::withoutGlobalScopes()->create([
                'user_id' => $actorId,
                'team_id' => $experiment->team_id,
                'event' => 'approval.reopened',
                'ocsf_class_uid' => $ocsf['class_uid'],
                'ocsf_severity_id' => $ocsf['severity_id'],
                'subject_type' => ApprovalRequest::class,
                'subject_id' => $new->id,
                'properties' => [
                    'experiment_id' => $experiment->id,
                    'previous_approval_id' => $old->id,
                ],
                'created_at' => now(),
            ]);

            return $new;
        });
    }

    /**
     * The ids among the given requests that can be asked again, with one query
     * for the whole list.
     *
     * @param  iterable<ApprovalRequest>  $approvals
     * @return list<string>
     */
    public function reopenableIds(iterable $approvals): array
    {
        $ids = collect($approvals)
            ->filter(fn (ApprovalRequest $a): bool => $a->getAttribute('status') === ApprovalStatus::Expired)
            ->map(fn (ApprovalRequest $a): string => (string) $a->id)
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return ApprovalRequest::withoutGlobalScopes()
            ->whereIn('approval_requests.id', $ids->all())
            ->where('approval_requests.status', ApprovalStatus::Expired)
            ->whereNull('approval_requests.credential_id')
            ->whereNull('approval_requests.chatbot_message_id')
            ->whereNull('approval_requests.workflow_node_id')
            ->whereDoesntHave('worktreeExecution', fn (Builder $q) => $q->withoutGlobalScope(TeamScope::class))
            ->whereHas('experiment', fn (Builder $q) => $q
                ->withoutGlobalScope(TeamScope::class)
                ->whereColumn('experiments.team_id', 'approval_requests.team_id')
                ->where('experiments.status', ExperimentStatus::Expired)
                ->whereNull('experiments.parent_experiment_id'))
            // No pending request and no newer request for the same run.
            ->whereNotExists(fn ($q) => $q->from('approval_requests as other')
                ->whereColumn('other.experiment_id', 'approval_requests.experiment_id')
                ->where(fn ($q) => $q
                    ->where('other.status', ApprovalStatus::Pending->value)
                    ->orWhereColumn('other.created_at', '>', 'approval_requests.created_at')
                    ->orWhere(fn ($q) => $q
                        ->whereColumn('other.created_at', 'approval_requests.created_at')
                        ->whereColumn('other.id', '>', 'approval_requests.id'))))
            ->whereNotExists(fn ($q) => $q->from('teams')
                ->whereColumn('teams.id', 'approval_requests.team_id')
                ->whereNotNull('teams.agents_halted_at'))
            ->get()
            ->filter(fn (ApprovalRequest $a): bool => $this->isStandardContext($a))
            ->map(fn (ApprovalRequest $a): string => (string) $a->id)
            ->values()
            ->all();
    }

    public function reopenableFor(Experiment $experiment): ?ApprovalRequest
    {
        $newest = $this->newestRequest($experiment->id);

        return $newest && $this->reopenableIds([$newest]) !== [] ? $newest : null;
    }

    private function assertReopenable(ApprovalRequest $old, ?Experiment $experiment): void
    {
        if (! $experiment || $experiment->team_id !== $old->getAttribute('team_id') || $experiment->status !== ExperimentStatus::Expired) {
            throw new InvalidArgumentException('Only an approval of an expired run can be asked again.');
        }

        if ($experiment->parent_experiment_id !== null) {
            throw new InvalidArgumentException('Approvals of child runs cannot be asked again.');
        }

        if (! $this->isStandardContext($old)
            || $old->workflow_node_id !== null
            || $old->isHumanTask()
            || $old->isCredentialReview()
            || $old->isChatbotResponse()
            || $old->isCodeExecution()) {
            throw new InvalidArgumentException('This kind of approval cannot be asked again.');
        }

        $hasPending = ApprovalRequest::withoutGlobalScopes()
            ->where('experiment_id', $experiment->id)
            ->where('status', ApprovalStatus::Pending)
            ->exists();

        if ($hasPending || $this->newestRequest($experiment->id)?->id !== $old->id) {
            throw new InvalidArgumentException('Only the latest approval of a run can be asked again, and only once.');
        }

        if (Team::isHaltedById($experiment->team_id)) {
            throw new InvalidArgumentException('The team emergency stop is active. Lift it before asking again.');
        }
    }

    private function newestRequest(string $experimentId): ?ApprovalRequest
    {
        return ApprovalRequest::withoutGlobalScopes()
            ->where('experiment_id', $experimentId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    private function isStandardContext(ApprovalRequest $approval): bool
    {
        return in_array($this->context($approval)['type'] ?? null, self::STANDARD_TYPES, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function context(ApprovalRequest $approval): array
    {
        return (array) $approval->getAttribute('context');
    }

    private function reopenOutboundProposals(ApprovalRequest $old, Experiment $experiment): void
    {
        $batchId = $this->context($old)['batch_id'] ?? null;

        if (! $batchId && ! $old->outbound_proposal_id) {
            return;
        }

        OutboundProposal::withoutGlobalScopes()
            ->where('experiment_id', $experiment->id)
            ->where('status', OutboundProposalStatus::Expired)
            ->when(
                $batchId,
                fn (Builder $q) => $q->where('batch_id', $batchId),
                fn (Builder $q) => $q->whereKey($old->outbound_proposal_id),
            )
            ->update(['status' => OutboundProposalStatus::PendingApproval]);
    }
}
