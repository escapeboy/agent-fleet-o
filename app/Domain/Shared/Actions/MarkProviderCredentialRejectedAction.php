<?php

namespace App\Domain\Shared\Actions;

use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\TeamProviderCredential;
use App\Domain\Shared\Notifications\ProviderKeyRejectedNotification;
use App\Domain\Shared\Services\NotificationService;
use App\Infrastructure\AI\Exceptions\ProviderKeyRejectedException;
use App\Models\User;
use Illuminate\Support\Collection;

class MarkProviderCredentialRejectedAction
{
    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * Mark a team's own provider key as rejected (HTTP 401) and alert the team's
     * owners/admins once. Returns true when this call set the mark.
     */
    public function execute(string $credentialId, string $provider): bool
    {
        // Atomic claim: only the call that flips rejected_at from null sends alerts.
        // Generic reason only — the provider's message can echo part of the key.
        $claimed = TeamProviderCredential::whereKey($credentialId)
            ->whereNull('rejected_at')
            ->update([
                'rejected_at' => now(),
                'rejected_reason' => 'The provider rejected this key (HTTP 401) on '.now()->toDateString().'.',
            ]);

        if ($claimed !== 1) {
            return false;
        }

        $credential = TeamProviderCredential::find($credentialId);
        $team = $credential ? Team::find($credential->team_id) : null;

        if (! $credential || ! $team) {
            return true;
        }

        $label = ProviderKeyRejectedException::label($provider);
        $url = route('team.settings');

        foreach ($this->recipients($team) as $user) {
            $this->notifications->notify(
                userId: (string) $user->id,
                teamId: (string) $team->id,
                type: 'provider_key.rejected',
                title: "{$label} API key rejected",
                body: "{$label} rejected your team's API key (HTTP 401). Agent runs using {$label} will fail until you replace the key in Team Settings › AI Provider Keys.",
                actionUrl: $url,
                data: ['provider' => $provider, 'credential_id' => $credential->id],
            );

            if ($user->prefersChannel('provider_key.rejected', 'mail')) {
                $user->notify(new ProviderKeyRejectedNotification($credential));
            }
        }

        return true;
    }

    /**
     * @return Collection<int, User>
     */
    private function recipients(Team $team): Collection
    {
        /** @var Collection<int, User> $users */
        $users = $team->users()->wherePivotIn('role', ['owner', 'admin'])->get();

        $owner = $team->owner;
        if ($owner instanceof User) {
            $users->prepend($owner);
        }

        return $users->unique('id')->values();
    }
}
