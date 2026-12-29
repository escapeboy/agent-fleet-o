<?php

namespace App\Http\Controllers;

use App\Domain\Approval\Actions\ApproveActionProposalAction;
use App\Domain\Approval\Actions\RejectActionProposalAction;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Services\ApprovalLinkSigner;
use App\Domain\Approval\Services\PasskeyStepUp;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use PDOException;
use RuntimeException;

/**
 * Confirmation page behind the signed Approve / Reject links for action
 * proposals posted to a team's chat. The signature only proves the link came
 * from us; the decision itself needs a logged-in, non-viewer team member.
 * Approvals that need a passkey step-up can only be given in the inbox.
 */
class ActionProposalChatLinkController extends Controller
{
    public function show(Request $request, string $proposal, string $decision): View
    {
        [$actionProposal, $user] = $this->authorizeLink($request, $proposal, $decision);

        return $this->render($actionProposal, $decision, $this->state($actionProposal, $user, $decision));
    }

    public function decide(Request $request, string $proposal, string $decision): View
    {
        [$actionProposal, $user] = $this->authorizeLink($request, $proposal, $decision);

        $state = $this->state($actionProposal, $user, $decision);
        if ($state !== 'confirm') {
            return $this->render($actionProposal, $decision, $state);
        }

        // The decision actions compare the proposal's team with the user's
        // active team. This copy is never saved.
        $decider = clone $user;
        $decider->current_team_id = $actionProposal->team_id;

        try {
            if ($decision === 'approve') {
                app(ApproveActionProposalAction::class)->execute($actionProposal, $decider, 'Approved from chat link');
            } else {
                app(RejectActionProposalAction::class)->execute($actionProposal, $decider, 'Rejected from chat link');
            }
        } catch (PDOException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            $actionProposal->refresh();

            return $actionProposal->isPending()
                ? $this->render($actionProposal, $decision, 'error', $e->getMessage())
                : $this->render($actionProposal, $decision, 'decided');
        }

        return $this->render($actionProposal->refresh(), $decision, 'done');
    }

    private function state(ActionProposal $proposal, User $user, string $decision): string
    {
        if ($proposal->isExpired()) {
            return 'expired';
        }

        if (! $proposal->isPending()) {
            return 'decided';
        }

        if ($decision === 'approve' && app(PasskeyStepUp::class)->requiresFor($user, $proposal)) {
            return 'passkey';
        }

        return 'confirm';
    }

    private function render(ActionProposal $proposal, string $decision, string $state, ?string $error = null): View
    {
        return view('approvals.proposal-chat-link', [
            'proposal' => $proposal,
            'decision' => $decision,
            'state' => $state,
            'error' => $error,
        ]);
    }

    /**
     * @return array{0: ActionProposal, 1: User}
     */
    private function authorizeLink(Request $request, string $proposalId, string $decision): array
    {
        abort_unless(in_array($decision, ApprovalLinkSigner::DECISIONS, true), 404);

        $proposal = ActionProposal::withoutGlobalScopes()->findOrFail($proposalId);
        abort_unless((bool) $proposal->team_id, 404);

        $team = Team::withoutGlobalScopes()->findOrFail($proposal->team_id);

        $user = $request->user();
        abort_unless($user instanceof User, 403);
        abort_unless($user->belongsToTeam($team), 403);
        // Checked directly: the generic edit-content gate is always true.
        abort_unless($user->teamRole($team)?->canEdit() === true, 403);

        // Narrow tenant scoping to the proposal's (membership-checked) team so
        // the decision actions find the row even when the user's UI-active
        // team is a different one.
        app()->instance('currentTeam', $team);

        return [$proposal, $user];
    }
}
