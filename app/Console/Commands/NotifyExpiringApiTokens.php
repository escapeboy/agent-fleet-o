<?php

namespace App\Console\Commands;

use App\Domain\Shared\Notifications\ApiTokenExpiringNotification;
use App\Domain\Shared\Services\NotificationService;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Warns token owners once, up to 7 days before a recently used API token expires.
 * A rotated token is a new row, so it can get its own notice later.
 */
class NotifyExpiringApiTokens extends Command
{
    protected $signature = 'api-tokens:notify-expiring';

    protected $description = 'Warn users (in app and by email) when a recently used API token expires within 7 days';

    public function handle(NotificationService $notifications): int
    {
        $sent = 0;

        PersonalAccessToken::query()
            ->where('tokenable_type', (new User)->getMorphClass())
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', now()->addDays(7))
            ->whereNull('expiry_notified_at')
            ->where('last_used_at', '>=', now()->subDays(30))
            ->chunkById(200, function (Collection $tokens) use ($notifications, &$sent): void {
                foreach ($tokens as $token) {
                    /** @var PersonalAccessToken $token */
                    if ($this->notifyToken($token, $notifications)) {
                        $sent++;
                    }
                }
            });

        $this->info("Sent {$sent} API token expiry notice(s).");

        return self::SUCCESS;
    }

    private function notifyToken(PersonalAccessToken $token, NotificationService $notifications): bool
    {
        // Claim the token atomically so concurrent or repeated runs notify only once.
        $claimed = PersonalAccessToken::query()
            ->whereKey($token->getKey())
            ->whereNull('expiry_notified_at')
            ->update(['expiry_notified_at' => now()]);

        if ($claimed !== 1) {
            return false;
        }

        $user = User::find($token->tokenable_id);

        if (! $user instanceof User || $token->expires_at === null) {
            return false;
        }

        $teamId = $this->teamId($user, $token);
        $name = (string) $token->name;
        $date = $token->expires_at->format('M j, Y');
        $url = route('team.settings');

        if ($teamId !== null) {
            $notifications->notify(
                userId: (string) $user->id,
                teamId: $teamId,
                type: 'api_token.expiring',
                title: "API token \"{$name}\" expires soon",
                body: "Your API token \"{$name}\" expires on {$date}. Rotate it in Team Settings › API Tokens to keep your integrations working.",
                actionUrl: $url,
                data: ['token_id' => $token->getKey(), 'expires_at' => $token->expires_at->toIso8601String()],
            );
        }

        if ($user->prefersChannel('api_token.expiring', 'mail')) {
            $user->notify(new ApiTokenExpiringNotification($name, $token->expires_at));
        }

        return true;
    }

    private function teamId(User $user, PersonalAccessToken $token): ?string
    {
        foreach ((array) $token->abilities as $ability) {
            if (is_string($ability) && str_starts_with($ability, 'team:')) {
                $id = substr($ability, 5);

                if ($id !== '' && $user->teams()->whereKey($id)->exists()) {
                    return $id;
                }
            }
        }

        return $user->current_team_id !== null ? (string) $user->current_team_id : null;
    }
}
