<?php

namespace App\Infrastructure\Auth;

use App\Models\User;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Creates Sanctum personal access tokens independently of the User model's HasApiTokens trait.
 *
 * Required because the User model uses Passport's HasApiTokens for MCP OAuth2 support,
 * but the REST API still issues Sanctum tokens for the /api/v1/ endpoints.
 */
class SanctumTokenIssuer
{
    /** Default lifetime for API/UI tokens when the user picks none. */
    public const DEFAULT_TTL_DAYS = 30;

    /** Upper bound for a chosen lifetime (guards against date overflow). */
    public const MAX_TTL_DAYS = 3650;

    /**
     * Expiry timestamp for a lifetime in days; null means the token never expires.
     */
    public static function expiresAtFromDays(?int $days): ?CarbonInterface
    {
        return $days === null ? null : now()->addDays($days);
    }

    public static function create(
        Model $user,
        string $name,
        array $abilities = ['*'],
        ?DateTimeInterface $expiresAt = null,
    ): NewAccessToken {
        $prefix = config('sanctum.token_prefix', '');
        $entropy = Str::random(40);
        $plainText = $prefix.$entropy.substr(hash('crc32b', $entropy), 0, 8);

        $token = PersonalAccessToken::forceCreate([
            'tokenable_type' => $user->getMorphClass(),
            'tokenable_id' => $user->getKey(),
            'name' => $name,
            'token' => hash('sha256', $plainText),
            'abilities' => $abilities,
            'expires_at' => $expiresAt,
        ]);

        return new NewAccessToken($token, $token->getKey().'|'.$plainText);
    }

    /**
     * Issue a replacement for $old with the same name, abilities and lifetime,
     * then revoke $old. The new plaintext is only available on the return value.
     */
    public static function rotate(Model $user, PersonalAccessToken $old): NewAccessToken
    {
        return DB::transaction(function () use ($user, $old): NewAccessToken {
            $expiresAt = null;

            if ($old->expires_at !== null) {
                $created = $old->created_at ?? now();
                $seconds = max(0, (int) $old->expires_at->getTimestamp() - (int) $created->getTimestamp());
                $seconds = min(max($seconds, 86400), self::MAX_TTL_DAYS * 86400);
                $expiresAt = now()->addSeconds($seconds);
            }

            $token = self::create($user, (string) $old->name, (array) $old->abilities, $expiresAt);

            $old->delete();

            return $token;
        });
    }

    /**
     * Tokens with privileged abilities may only be rotated by owners/admins of
     * the current team (same rule as issuing them).
     */
    public static function canRotate(Model $user, PersonalAccessToken $token): bool
    {
        $privileged = array_intersect(['sentry-fixes', 'automation'], (array) $token->abilities);

        if ($privileged === []) {
            return true;
        }

        $team = $user instanceof User ? $user->currentTeam : null;

        return $team !== null && (bool) $team->memberRole($user)?->canManageTeam();
    }
}
