<?php

namespace App\Domain\Integration\Services;

use App\Domain\Credential\Models\Credential;
use App\Domain\Integration\DTOs\ConnectionHealth;
use App\Domain\Integration\Enums\ConnectionHealthState;
use App\Domain\Integration\Enums\IntegrationStatus;
use App\Domain\Integration\Models\Integration;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Derive the health of an OAuth2 connection from stored data, without calling the provider.
 */
class ConnectionHealthResolver
{
    public function resolve(Integration $integration): ConnectionHealth
    {
        if (config("integrations.drivers.{$integration->driver}.auth") !== 'oauth2') {
            return new ConnectionHealth(ConnectionHealthState::Ok);
        }

        $expiresAt = null;
        $hasRefreshToken = false;

        try {
            /** @var Credential|null $credential */
            $credential = $integration->credential;
            $secret = (array) ($credential->secret_data ?? []);
            $hasRefreshToken = ! empty($secret['refresh_token']);
            $expiresAt = $this->parseDate($secret['token_expires_at'] ?? null);
        } catch (\Throwable $e) {
            // One unreadable credential must not break the list page; expiry stays unknown.
            report($e);
        }

        $expires = $expiresAt !== null && ! $hasRefreshToken;

        if ($integration->status === IntegrationStatus::RequiresReauth || ($expires && $expiresAt->isPast())) {
            return new ConnectionHealth(ConnectionHealthState::ReconnectRequired, $expiresAt);
        }

        $missing = $this->missingScopes($integration);

        if ($missing !== []) {
            return new ConnectionHealth(ConnectionHealthState::MissingPermissions, $expiresAt, $missing);
        }

        $warningDays = (int) config('integrations.health.expiring_soon_days', 7);

        if ($expires && $expiresAt->lessThanOrEqualTo(now()->addDays($warningDays))) {
            return new ConnectionHealth(ConnectionHealthState::ExpiringSoon, $expiresAt);
        }

        return new ConnectionHealth(ConnectionHealthState::Ok, $expiresAt);
    }

    private function parseDate(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function missingScopes(Integration $integration): array
    {
        $oauth = (array) config("integrations.oauth.{$integration->driver}", []);
        $granted = (array) ($integration->meta['oauth']['granted_scopes'] ?? []);

        if (empty($oauth['verify_scopes']) || $granted === []) {
            return [];
        }

        return array_values(array_diff((array) ($oauth['scopes'] ?? []), $granted));
    }
}
