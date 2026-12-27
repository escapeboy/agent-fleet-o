<?php

namespace App\Livewire\Approvals;

use App\Domain\Approval\Actions\ApproveAction;
use App\Domain\Approval\Actions\ApproveActionProposalAction;
use App\Domain\Approval\Actions\RejectAction;
use App\Domain\Approval\Actions\RejectActionProposalAction;
use App\Domain\Approval\Actions\ReopenExpiredApprovalAction;
use App\Domain\Approval\Enums\ActionProposalStatus;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Approval\Services\PasskeyStepUp;
use App\Domain\Tool\Services\ToolApprovalGate;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use PDOException;
use RuntimeException;
use Throwable;

class ApprovalInboxPage extends Component
{
    use WithPagination;

    #[Url]
    public string $activeView = 'approvals'; // approvals | actions

    #[Url]
    public string $statusTab = 'pending';

    public ?string $expandedProposalId = null;

    public ?string $rejectingProposalId = null;

    public ?string $editingArgumentsProposalId = null;

    public string $editedArgumentsJson = '';

    public string $proposalRejectionReason = '';

    public ?string $rejectingId = null;

    public string $rejectionReason = '';

    public ?string $editingChatbotApprovalId = null;

    public string $editedChatbotContent = '';

    private const BULK_LIMIT = 50;

    /** @var array<mixed> */
    public array $selectedApprovalIds = [];

    /** @var array<mixed> */
    public array $selectedProposalIds = [];

    public ?string $bulkDecision = null; // approve | reject

    public string $bulkRejectionReason = '';

    /** @var array{counts: array<string, int>, lines: list<array{label: string, outcome: string, message: string}>, capped: bool}|null */
    #[Locked]
    public ?array $bulkResults = null;

    public function updatedStatusTab(): void
    {
        $this->clearSelection();
        $this->resetPage();
        $this->resetPage('actionsPage');
    }

    public function updatedActiveView(): void
    {
        $this->clearSelection();
        $this->resetPage();
        $this->resetPage('actionsPage');
    }

    /**
     * Fires for both paginators ('page' and 'actionsPage'), so items that
     * left the screen are never decided.
     */
    public function updatedPaginators(): void
    {
        $this->clearSelection();
    }

    public function openBulkConfirm(string $decision): void
    {
        Gate::authorize('edit-content');

        if (! in_array($decision, ['approve', 'reject'], true) || $this->selectedIds()['total'] === 0) {
            return;
        }

        $this->bulkDecision = $decision;
        $this->bulkRejectionReason = '';
        $this->bulkResults = null;
    }

    public function cancelBulkDecision(): void
    {
        $this->bulkDecision = null;
        $this->bulkRejectionReason = '';
    }

    public function clearSelection(): void
    {
        $this->selectedApprovalIds = [];
        $this->selectedProposalIds = [];
        $this->cancelBulkDecision();
    }

    public function bulkApprove(): void
    {
        Gate::authorize('edit-content');

        $this->decideSelected('approve');
    }

    public function bulkReject(): void
    {
        Gate::authorize('edit-content');

        $this->decideSelected('reject');
    }

    /**
     * Decides the selected items one by one through the single-item actions.
     * No outer transaction: one failure must not undo the others.
     */
    private function decideSelected(string $decision): void
    {
        $selected = $this->selectedIds();

        if ($this->bulkDecision !== $decision || $selected['total'] === 0) {
            return;
        }

        $reason = trim($this->bulkRejectionReason) !== ''
            ? $this->bulkRejectionReason
            : 'Rejected by operator';

        $results = [
            'counts' => ['approved' => 0, 'rejected' => 0, 'voted' => 0, 'skipped' => 0, 'failed' => 0],
            'lines' => [],
            'capped' => $selected['total'] > count($selected['approvals']) + count($selected['proposals']),
        ];

        foreach (['approvals', 'proposals'] as $type) {
            foreach ($selected[$type] as $id) {
                $label = 'Selected item';
                $pendingItem = null;
                try {
                    // The explicit team filter matters: TeamScope also admits rows without a team.
                    $query = $type === 'approvals' ? ApprovalRequest::query() : ActionProposal::query();
                    $item = $query->where('team_id', auth()->user()->current_team_id)->find($id);

                    if ($item === null) {
                        [$outcome, $message] = ['failed', 'no longer available'];
                    } else {
                        $label = $this->bulkLabel($item);
                        $pendingItem = $item->getRawOriginal('status') === 'pending' ? $item : null;
                        [$outcome, $message] = $item instanceof ApprovalRequest
                            ? $this->decideApproval($item, $decision, $reason)
                            : $this->decideProposal($item, $decision, $reason);
                    }
                } catch (Throwable $e) {
                    [$outcome, $message] = $this->outcomeAfterException($e, $pendingItem, $decision);
                }

                $results['counts'][$outcome]++;
                if (in_array($outcome, ['approved', 'rejected'], true)) {
                    $this->forgetDecided($id);
                }
                if ($message !== '') {
                    $results['lines'][] = ['label' => $label, 'outcome' => $outcome, 'message' => $message];
                }
            }
        }

        $this->clearSelection();
        $this->expandedProposalId = null;
        $this->bulkResults = $results;
    }

    /**
     * The actions run listeners and queue jobs after the decision is committed,
     * so an exception does not prove that the item is still undecided.
     *
     * @param  ApprovalRequest|ActionProposal|null  $pendingItem  the item, when it was pending before the attempt
     * @return array{string, string} outcome and message
     */
    private function outcomeAfterException(Throwable $e, ApprovalRequest|ActionProposal|null $pendingItem, string $decision): array
    {
        if ($pendingItem !== null && rescue(fn (): bool => $this->isDecidedByCurrentUser($pendingItem), false)) {
            report($e);

            return [$decision === 'approve' ? 'approved' : 'rejected', 'decision saved, but a follow-up step failed'];
        }

        // PDOException extends RuntimeException, but database messages are not for display.
        $isDomainError = ($e instanceof InvalidArgumentException || $e instanceof RuntimeException) && ! $e instanceof PDOException;
        if ($isDomainError && $e->getMessage() !== '') {
            return ['failed', $e->getMessage()];
        }

        report($e);

        return ['failed', 'could not be processed'];
    }

    private function isDecidedByCurrentUser(ApprovalRequest|ActionProposal $item): bool
    {
        return $item->newQueryWithoutScopes()
            ->whereKey($item->getKey())
            ->where('status', '!=', 'pending')
            ->where($item instanceof ApprovalRequest ? 'reviewed_by' : 'decided_by_user_id', auth()->id())
            ->exists();
    }

    /**
     * Drops a decided item from the selection and closes any form still open
     * for it, so neither can be submitted against an item that is not pending.
     */
    private function forgetDecided(string $id): void
    {
        $isOther = fn (mixed $selectedId): bool => $selectedId !== $id;
        $this->selectedApprovalIds = array_values(array_filter($this->selectedApprovalIds, $isOther));
        $this->selectedProposalIds = array_values(array_filter($this->selectedProposalIds, $isOther));

        if ($this->selectedIds()['total'] === 0) {
            $this->cancelBulkDecision();
        }
        if ($this->rejectingId === $id) {
            $this->cancelReject();
        }
        if ($this->rejectingProposalId === $id) {
            $this->cancelProposalReject();
        }
        if ($this->editingArgumentsProposalId === $id) {
            $this->cancelArgumentEdit();
        }
        if ($this->editingChatbotApprovalId === $id) {
            $this->cancelEditChatbot();
        }
    }

    /**
     * @return array{string, string} outcome and message
     */
    private function decideApproval(ApprovalRequest $approval, string $decision, string $reason): array
    {
        if ($approval->isHumanTask() || $approval->isClarification()) {
            return ['skipped', 'answer it through its form'];
        }

        if ($decision === 'reject') {
            app(RejectAction::class)->execute($approval, auth()->id(), $reason);

            return ['rejected', ''];
        }

        app(ApproveAction::class)->execute($approval, auth()->id());

        // getAttribute(): PHPStan reads the column type from the migration, not the enum cast.
        return $approval->getAttribute('status') === ApprovalStatus::Pending
            ? ['voted', 'vote recorded, waiting for more approvals']
            : ['approved', ''];
    }

    /**
     * @return array{string, string} outcome and message
     */
    private function decideProposal(ActionProposal $proposal, string $decision, string $reason): array
    {
        if ($decision === 'reject') {
            app(RejectActionProposalAction::class)->execute($proposal, auth()->user(), $reason);

            return ['rejected', ''];
        }

        if (app(PasskeyStepUp::class)->requiresFor(auth()->user(), $proposal)) {
            return ['skipped', 'needs a passkey, approve it individually'];
        }

        app(ApproveActionProposalAction::class)->execute($proposal, auth()->user());

        return ['approved', ''];
    }

    private function bulkLabel(ApprovalRequest|ActionProposal $item): string
    {
        if ($item instanceof ActionProposal) {
            return (string) $item->getAttribute('summary');
        }

        $title = $item->experiment?->getAttribute('title');

        return (string) ($title ?: 'Approval '.Str::limit((string) $item->getKey(), 8, ''));
    }

    /**
     * The selection as sent by the browser, reduced to unique UUIDs and capped.
     *
     * @return array{approvals: list<string>, proposals: list<string>, total: int}
     */
    private function selectedIds(): array
    {
        $clean = fn (array $ids): array => array_values(array_unique(array_filter(
            $ids,
            fn ($id): bool => is_string($id) && Str::isUuid($id),
        )));

        $approvals = $clean($this->selectedApprovalIds);
        $proposals = $clean($this->selectedProposalIds);
        $total = count($approvals) + count($proposals);
        $approvals = array_slice($approvals, 0, self::BULK_LIMIT);

        return [
            'approvals' => $approvals,
            'proposals' => array_slice($proposals, 0, self::BULK_LIMIT - count($approvals)),
            'total' => $total,
        ];
    }

    public function approve(string $approvalId): void
    {
        Gate::authorize('edit-content');

        $approval = ApprovalRequest::findOrFail($approvalId);

        $action = app(ApproveAction::class);
        $action->execute($approval, auth()->id());

        $this->forgetDecided($approvalId);
        session()->flash('message', 'Approved successfully.');
    }

    public function askAgain(string $approvalId): void
    {
        Gate::authorize('edit-content');

        // The explicit team filter matters: TeamScope also admits rows without a team.
        $approval = ApprovalRequest::query()
            ->where('team_id', auth()->user()->current_team_id)
            ->findOrFail($approvalId);

        try {
            $new = app(ReopenExpiredApprovalAction::class)->execute($approval, auth()->id());
        } catch (InvalidArgumentException $e) {
            session()->flash('error', $e->getMessage());

            return;
        }

        session()->flash('message', 'Asked again. The new request expires '.$new->effectiveDeadline()?->diffForHumans().'.');
    }

    public function startEditChatbotResponse(string $approvalId): void
    {
        $approval = ApprovalRequest::findOrFail($approvalId);
        $this->editingChatbotApprovalId = $approvalId;
        $this->editedChatbotContent = $approval->chatbotMessage->draft_content ?? '';
    }

    public function approveWithEdit(string $approvalId): void
    {
        Gate::authorize('edit-content');

        $approval = ApprovalRequest::findOrFail($approvalId);
        $approval->update(['edited_content' => $this->editedChatbotContent]);

        $action = app(ApproveAction::class);
        $action->execute($approval, auth()->id());

        $this->editingChatbotApprovalId = null;
        $this->editedChatbotContent = '';

        $this->forgetDecided($approvalId);
        session()->flash('message', 'Approved with edits successfully.');
    }

    public function cancelEditChatbot(): void
    {
        $this->editingChatbotApprovalId = null;
        $this->editedChatbotContent = '';
    }

    public function openRejectModal(string $approvalId): void
    {
        $this->rejectingId = $approvalId;
        $this->rejectionReason = '';
    }

    public function confirmReject(): void
    {
        Gate::authorize('edit-content');

        if (! $this->rejectingId) {
            return;
        }

        $approval = ApprovalRequest::findOrFail($this->rejectingId);

        $action = app(RejectAction::class);
        $action->execute($approval, auth()->id(), $this->rejectionReason ?: 'Rejected by operator');

        $this->forgetDecided($this->rejectingId);
        $this->rejectingId = null;
        $this->rejectionReason = '';

        session()->flash('message', 'Rejected successfully.');
    }

    public function cancelReject(): void
    {
        $this->rejectingId = null;
        $this->rejectionReason = '';
    }

    public function toggleProposal(string $proposalId): void
    {
        $this->expandedProposalId = $this->expandedProposalId === $proposalId ? null : $proposalId;
    }

    public function approveProposal(string $proposalId): void
    {
        Gate::authorize('edit-content');

        $proposal = ActionProposal::findOrFail($proposalId);
        if ($this->needsPasskeyStepUp($proposal, false)) {
            return;
        }
        try {
            app(ApproveActionProposalAction::class)->execute($proposal, auth()->user());
        } catch (RuntimeException $e) {
            session()->flash('error', $e->getMessage());

            return;
        }
        $this->forgetDecided($proposalId);
        $this->expandedProposalId = null;
        session()->flash('message', 'Proposal approved.');
    }

    public function openArgumentEdit(string $proposalId): void
    {
        Gate::authorize('edit-content');

        $proposal = $this->editableProposal($proposalId);
        $this->editingArgumentsProposalId = $proposal->id;
        $this->editedArgumentsJson = (string) json_encode(
            (object) ($proposal->payload['arguments'] ?? []),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    public function cancelArgumentEdit(): void
    {
        $this->editingArgumentsProposalId = null;
        $this->editedArgumentsJson = '';
    }

    public function approveProposalWithEdits(): void
    {
        Gate::authorize('edit-content');

        if (! $this->editingArgumentsProposalId) {
            return;
        }

        $decoded = json_decode($this->editedArgumentsJson, true);
        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            $this->addError('editedArgumentsJson', 'Enter a JSON object of parameter names to values.');

            return;
        }

        $proposal = $this->editableProposal($this->editingArgumentsProposalId);
        if ($this->needsPasskeyStepUp($proposal, true)) {
            return;
        }
        try {
            app(ApproveActionProposalAction::class)->execute($proposal, auth()->user(), 'Approved with edited arguments', $decoded);
        } catch (RuntimeException $e) {
            session()->flash('error', $e->getMessage());

            return;
        }

        $this->forgetDecided($this->editingArgumentsProposalId);
        $this->cancelArgumentEdit();
        $this->expandedProposalId = null;
        session()->flash('message', 'Proposal approved with edited arguments.');
    }

    /**
     * True (and asks the browser for a passkey check) when a high-risk proposal
     * has no fresh passkey confirmation yet; a valid one is consumed here.
     */
    private function needsPasskeyStepUp(ActionProposal $proposal, bool $withEdits): bool
    {
        $stepUp = app(PasskeyStepUp::class);
        $user = auth()->user();

        if (! $stepUp->requiresFor($user, $proposal) || $stepUp->consume($user, $proposal)) {
            return false;
        }

        $this->dispatch('passkey-step-up-required', proposalId: (string) $proposal->id, withEdits: $withEdits);

        return true;
    }

    /**
     * Only an agent tool call of the caller's own team can have its arguments shown or edited.
     */
    private function editableProposal(string $proposalId): ActionProposal
    {
        return ActionProposal::withoutGlobalScopes()
            ->where('team_id', auth()->user()->current_team_id)
            ->where('target_type', ToolApprovalGate::TARGET_TYPE)
            ->findOrFail($proposalId);
    }

    public function openProposalReject(string $proposalId): void
    {
        $this->rejectingProposalId = $proposalId;
        $this->proposalRejectionReason = '';
    }

    public function confirmProposalReject(): void
    {
        Gate::authorize('edit-content');

        if (! $this->rejectingProposalId) {
            return;
        }

        $reason = trim($this->proposalRejectionReason) !== ''
            ? $this->proposalRejectionReason
            : 'Rejected by operator';

        $proposal = ActionProposal::findOrFail($this->rejectingProposalId);
        app(RejectActionProposalAction::class)->execute($proposal, auth()->user(), $reason);

        $this->forgetDecided($this->rejectingProposalId);
        $this->rejectingProposalId = null;
        $this->proposalRejectionReason = '';
        $this->expandedProposalId = null;
        session()->flash('message', 'Proposal rejected.');
    }

    public function cancelProposalReject(): void
    {
        $this->rejectingProposalId = null;
        $this->proposalRejectionReason = '';
    }

    public function render()
    {
        $query = ApprovalRequest::with(['experiment', 'outboundProposal', 'reviewer', 'worktreeExecution', 'chatbotMessage'])
            ->where('status', $this->statusTab)
            ->latest();

        $approvals = $query->paginate(20);
        if ($approvals->currentPage() > $approvals->lastPage()) {
            // The page emptied, e.g. all its items were just decided in bulk.
            $this->setPage($approvals->lastPage());
            $approvals = $query->paginate(20);
        }

        $counts = [
            'pending' => ApprovalRequest::where('status', ApprovalStatus::Pending)->count(),
            'approved' => ApprovalRequest::where('status', ApprovalStatus::Approved)->count(),
            'rejected' => ApprovalRequest::where('status', ApprovalStatus::Rejected)->count(),
            'expired' => ApprovalRequest::where('status', ApprovalStatus::Expired)->count(),
        ];

        $unifiedActions = $this->paginatedActions();
        if ($unifiedActions->currentPage() > $unifiedActions->lastPage()) {
            // The page emptied, e.g. its last item was just decided.
            $this->setPage($unifiedActions->lastPage(), 'actionsPage');
            $unifiedActions = $this->paginatedActions();
        }

        $outboundCounts = [
            'pending' => ApprovalRequest::whereNotNull('outbound_proposal_id')->where('status', ApprovalStatus::Pending)->count(),
            'approved' => ApprovalRequest::whereNotNull('outbound_proposal_id')->where('status', ApprovalStatus::Approved)->count(),
            'rejected' => ApprovalRequest::whereNotNull('outbound_proposal_id')->where('status', ApprovalStatus::Rejected)->count(),
            'expired' => ApprovalRequest::whereNotNull('outbound_proposal_id')->where('status', ApprovalStatus::Expired)->count(),
        ];

        $proposalCounts = [
            'pending' => ActionProposal::where('status', ActionProposalStatus::Pending->value)->count() + $outboundCounts['pending'],
            'approved' => ActionProposal::where('status', ActionProposalStatus::Approved->value)->count() + $outboundCounts['approved'],
            'rejected' => ActionProposal::where('status', ActionProposalStatus::Rejected->value)->count() + $outboundCounts['rejected'],
            'expired' => ActionProposal::where('status', ActionProposalStatus::Expired->value)->count() + $outboundCounts['expired'],
        ];

        $selected = $this->selectedIds();
        $passkeySkipCount = 0;
        if ($this->bulkDecision === 'approve' && $selected['proposals'] !== []) {
            $passkeySkipCount = ActionProposal::query()
                ->where('team_id', auth()->user()->current_team_id)
                ->where('status', ActionProposalStatus::Pending->value)
                ->whereIn('id', $selected['proposals'])
                ->get()
                ->filter(fn (ActionProposal $p): bool => app(PasskeyStepUp::class)->requiresFor(auth()->user(), $p))
                ->count();
        }

        // Only the active view renders, so only its rows are checked.
        $shownApprovals = $this->activeView === 'actions'
            ? $unifiedActions->getCollection()->where('_source', 'outbound_approval')->pluck('item')
            : $approvals->getCollection();

        return view('livewire.approvals.approval-inbox-page', [
            'reopenableIds' => app(ReopenExpiredApprovalAction::class)->reopenableIds($shownApprovals),
            'selectedCount' => $selected['total'],
            'passkeySkipCount' => $passkeySkipCount,
            'approvals' => $approvals,
            'counts' => $counts,
            'unifiedActions' => $unifiedActions,
            'proposalCounts' => $proposalCounts,
        ])->layout('layouts.app', ['header' => 'Approval Inbox']);
    }

    /**
     * One page of the "Real-World Actions" inbox: ActionProposals and outbound
     * ApprovalRequests for the selected status, newest first (read-side union;
     * no bridge tables, no shadow rows). Each row carries a `_source` flag that
     * the partial branches on.
     *
     * @return LengthAwarePaginator<int, mixed>
     */
    private function paginatedActions(): LengthAwarePaginator
    {
        // toBase() applies the model's global scopes, TeamScope included.
        $proposalKeys = ActionProposal::query()
            ->select(['id', 'created_at'])
            ->selectRaw("'action_proposal' as source")
            ->where('status', $this->statusTab)
            ->toBase();

        $approvalKeys = ApprovalRequest::query()
            ->select(['id', 'created_at'])
            ->selectRaw("'outbound_approval' as source")
            ->whereNotNull('outbound_proposal_id')
            ->where('status', $this->statusTab)
            ->toBase();

        // Source and id break timestamp ties, so no row repeats or goes missing between pages.
        $paginator = $proposalKeys->unionAll($approvalKeys)
            ->orderByDesc('created_at')
            ->orderBy('source')
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'actionsPage');

        $keys = collect($paginator->items());

        $proposals = ActionProposal::with(['actorUser', 'actorAgent', 'decidedByUser'])
            ->whereIn('id', $keys->where('source', 'action_proposal')->pluck('id'))
            ->get()
            ->keyBy('id');

        $approvals = ApprovalRequest::with(['outboundProposal', 'experiment', 'reviewer'])
            ->whereIn('id', $keys->where('source', 'outbound_approval')->pluck('id'))
            ->get()
            ->keyBy('id');

        $rows = [];
        foreach ($paginator->items() as $key) {
            $item = $key->source === 'action_proposal' ? $proposals->get($key->id) : $approvals->get($key->id);

            // Skip a row that disappeared between the two queries.
            if ($item !== null) {
                $rows[] = (object) ['_source' => $key->source, '_at' => $item->getAttribute('created_at'), 'item' => $item];
            }
        }

        return $paginator->setCollection(collect($rows));
    }
}
