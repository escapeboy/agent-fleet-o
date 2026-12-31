<?php

namespace App\Domain\Integration\Actions;

use App\Domain\Credential\Enums\CredentialStatus;
use App\Domain\Credential\Enums\CredentialType;
use App\Domain\Credential\Models\Credential;
use App\Domain\Integration\Enums\IntegrationStatus;
use App\Domain\Integration\Models\Integration;
use App\Domain\Integration\Services\IntegrationManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Replace the credentials of an existing integration after a new authorization.
 */
class ReconnectIntegrationAction
{
    public function __construct(
        private readonly IntegrationManager $manager,
    ) {}

    /**
     * @param  array<string, mixed>  $credentials
     *
     * @throws InvalidArgumentException When the integration is not found.
     * @throws RuntimeException When credential validation fails.
     */
    public function execute(string $integrationId, string $teamId, string $driver, array $credentials): Integration
    {
        /** @var Integration|null $integration */
        $integration = Integration::withoutGlobalScopes()
            ->whereKey($integrationId)
            ->where('team_id', $teamId)
            ->where('driver', $driver)
            ->whereNull('deleted_at')
            ->first();

        if (! $integration) {
            throw new InvalidArgumentException('Integration to reconnect was not found.');
        }

        $integrationDriver = $this->manager->driver($driver);

        if ($integrationDriver->authType()->requiresCredentials() && ! $integrationDriver->validateCredentials($credentials)) {
            throw new RuntimeException("Credential validation failed for driver '{$driver}'.");
        }

        return DB::transaction(function () use ($integration, $integrationDriver, $teamId, $driver, $credentials) {
            /** @var Credential|null $credential */
            $credential = $integration->credential_id
                ? Credential::withoutGlobalScopes()
                    ->whereKey($integration->credential_id)
                    ->where('team_id', $teamId)
                    ->whereNull('deleted_at')
                    ->first()
                : null;

            $expiresAt = $credentials['token_expires_at'] ?? null;

            if ($credential) {
                $secret = (array) ($credential->secret_data ?? []);
                unset($secret['access_token'], $secret['refresh_token'], $secret['token_expires_at'], $secret['scope']);

                $credential->update([
                    'secret_data' => array_merge($secret, $credentials),
                    'expires_at' => $expiresAt,
                ]);
            } else {
                $credential = Credential::withoutGlobalScopes()->create([
                    'team_id' => $teamId,
                    'name' => $integration->name.' ('.$integrationDriver->label().')',
                    'slug' => Str::slug($integration->name.'-'.$driver.'-'.Str::random(6)),
                    'credential_type' => CredentialType::ApiToken,
                    'status' => CredentialStatus::Active,
                    'secret_data' => $credentials,
                    'expires_at' => $expiresAt,
                ]);
            }

            $meta = (array) ($integration->meta ?? []);
            unset($meta['account']);

            $integration->update([
                'credential_id' => $credential->id,
                'status' => IntegrationStatus::Active,
                'error_count' => 0,
                'last_ping_status' => null,
                'last_ping_message' => null,
                'last_pinged_at' => null,
                'meta' => $meta,
            ]);

            return $integration;
        });
    }
}
