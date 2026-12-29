<?php

namespace App\Domain\Approval\Services;

use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Shared\Models\Team;
use App\Models\User;

/**
 * Fresh passkey check, tied to one action proposal, required before a
 * high-risk proposal is approved from the web inbox. Only applies to users
 * who have registered a passkey.
 */
class PasskeyStepUp
{
    public const SESSION_KEY = 'approval_passkey_step_up';

    public const TTL_SECONDS = 300;

    public function userHasPasskey(User $user): bool
    {
        return $user->webauthnKeys()->exists();
    }

    public function requiresFor(User $user, ActionProposal $proposal): bool
    {
        return $this->isHighRisk($proposal) && $this->userHasPasskey($user);
    }

    /**
     * Whether any member who could decide the proposal would need the step-up.
     * For channels where the decider is not known in advance.
     */
    public function mayBeRequiredFor(ActionProposal $proposal): bool
    {
        if (! $this->isHighRisk($proposal)) {
            return false;
        }

        $team = Team::withoutGlobalScopes()->find($proposal->team_id);

        return $team !== null && $team->users()
            ->wherePivot('role', '!=', 'viewer')
            ->get()
            ->contains(fn ($user) => $user instanceof User && $this->userHasPasskey($user));
    }

    private function isHighRisk(ActionProposal $proposal): bool
    {
        return in_array((string) $proposal->risk_level, ['high', 'critical'], true);
    }

    public function markConfirmed(User $user, ActionProposal $proposal): void
    {
        session()->put(self::SESSION_KEY, [
            'proposal_id' => (string) $proposal->id,
            'user_id' => (string) $user->id,
            'at' => now()->timestamp,
        ]);
    }

    public function isConfirmed(User $user, ActionProposal $proposal): bool
    {
        $data = session()->get(self::SESSION_KEY);

        return is_array($data)
            && ($data['proposal_id'] ?? null) === (string) $proposal->id
            && ($data['user_id'] ?? null) === (string) $user->id
            && (now()->timestamp - (int) ($data['at'] ?? 0)) <= self::TTL_SECONDS;
    }

    public function consume(User $user, ActionProposal $proposal): bool
    {
        $confirmed = $this->isConfirmed($user, $proposal);
        if ($confirmed) {
            session()->forget(self::SESSION_KEY);
        }

        return $confirmed;
    }
}
