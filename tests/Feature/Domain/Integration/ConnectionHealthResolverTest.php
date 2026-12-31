<?php

namespace Tests\Feature\Domain\Integration;

use App\Domain\Credential\Models\Credential;
use App\Domain\Integration\Enums\ConnectionHealthState;
use App\Domain\Integration\Enums\IntegrationStatus;
use App\Domain\Integration\Models\Integration;
use App\Domain\Integration\Services\ConnectionHealthResolver;
use App\Domain\Shared\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConnectionHealthResolverTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $secret
     * @param  array<string, mixed>  $attributes
     */
    private function integration(array $secret, array $attributes = []): Integration
    {
        $team = Team::factory()->create();
        $credential = Credential::factory()->create(['team_id' => $team->id, 'secret_data' => $secret]);

        /** @var Integration $integration */
        $integration = Integration::factory()->create(array_merge([
            'team_id' => $team->id,
            'driver' => 'github',
            'credential_id' => $credential->id,
        ], $attributes));

        return $integration;
    }

    private function state(Integration $integration): ConnectionHealthState
    {
        return app(ConnectionHealthResolver::class)->resolve($integration)->state;
    }

    public function test_expiry_within_window_without_refresh_token_is_expiring_soon(): void
    {
        $expiresAt = now()->addDays(3)->startOfSecond();
        $integration = $this->integration(['access_token' => 'a', 'token_expires_at' => $expiresAt->toIso8601String()]);

        $health = app(ConnectionHealthResolver::class)->resolve($integration);

        $this->assertSame(ConnectionHealthState::ExpiringSoon, $health->state);
        $this->assertSame($expiresAt->toIso8601String(), $health->expiresAt?->toIso8601String());
        $this->assertStringNotContainsString('"a"', (string) json_encode($health->toArray()));
    }

    public function test_expiry_beyond_window_is_ok(): void
    {
        $integration = $this->integration(['access_token' => 'a', 'token_expires_at' => now()->addDays(8)->toIso8601String()]);

        $this->assertSame(ConnectionHealthState::Ok, $this->state($integration));
    }

    public function test_past_expiry_without_refresh_token_requires_reconnect(): void
    {
        $integration = $this->integration(['access_token' => 'a', 'token_expires_at' => now()->subDay()->toIso8601String()]);

        $this->assertSame(ConnectionHealthState::ReconnectRequired, $this->state($integration));
    }

    public function test_refresh_token_suppresses_expiry_states(): void
    {
        foreach ([now()->addDay(), now()->subDay()] as $expiry) {
            $integration = $this->integration([
                'access_token' => 'a',
                'refresh_token' => 'r',
                'token_expires_at' => $expiry->toIso8601String(),
            ]);

            $this->assertSame(ConnectionHealthState::Ok, $this->state($integration));
        }
    }

    public function test_requires_reauth_status_always_requires_reconnect(): void
    {
        $integration = $this->integration(
            ['access_token' => 'a', 'refresh_token' => 'r'],
            ['status' => IntegrationStatus::RequiresReauth],
        );

        $this->assertSame(ConnectionHealthState::ReconnectRequired, $this->state($integration));
    }

    public function test_missing_scopes_are_reported_against_current_config(): void
    {
        $integration = $this->integration(
            ['access_token' => 'a'],
            ['meta' => ['oauth' => ['granted_scopes' => ['repo', 'read:user']]]],
        );

        $health = app(ConnectionHealthResolver::class)->resolve($integration);

        $this->assertSame(ConnectionHealthState::MissingPermissions, $health->state);
        $this->assertSame(['read:org'], $health->missingScopes);
    }

    public function test_missing_scopes_win_over_expiring_soon_but_not_over_expired(): void
    {
        $meta = ['meta' => ['oauth' => ['granted_scopes' => ['repo']]]];

        $soon = $this->integration(['token_expires_at' => now()->addDay()->toIso8601String()], $meta);
        $expired = $this->integration(['token_expires_at' => now()->subDay()->toIso8601String()], $meta);

        $this->assertSame(ConnectionHealthState::MissingPermissions, $this->state($soon));
        $this->assertSame(ConnectionHealthState::ReconnectRequired, $this->state($expired));
    }

    public function test_scope_check_is_skipped_without_stored_scopes_or_opt_in(): void
    {
        $noScopes = $this->integration(['access_token' => 'a']);
        $notOptedIn = $this->integration(
            ['access_token' => 'a'],
            ['driver' => 'linear', 'meta' => ['oauth' => ['granted_scopes' => ['read']]]],
        );

        $this->assertSame(ConnectionHealthState::Ok, $this->state($noScopes));
        $this->assertSame(ConnectionHealthState::Ok, $this->state($notOptedIn));
    }

    public function test_non_oauth_driver_is_ok(): void
    {
        $integration = $this->integration(
            ['token_expires_at' => now()->subDay()->toIso8601String()],
            ['driver' => 'datadog'],
        );

        $this->assertSame(ConnectionHealthState::Ok, $this->state($integration));
    }

    public function test_unparseable_date_is_treated_as_unknown(): void
    {
        $integration = $this->integration(['access_token' => 'a', 'token_expires_at' => 'not-a-date']);

        $health = app(ConnectionHealthResolver::class)->resolve($integration);

        $this->assertSame(ConnectionHealthState::Ok, $health->state);
        $this->assertNull($health->expiresAt);
    }

    public function test_undecryptable_credential_does_not_throw(): void
    {
        $active = $this->integration(['access_token' => 'a']);
        $reauth = $this->integration(['access_token' => 'a'], ['status' => IntegrationStatus::RequiresReauth]);
        DB::table('credentials')->update(['secret_data' => 'garbage']);

        $this->assertSame(ConnectionHealthState::Ok, $this->state($active->fresh()));
        $this->assertSame(ConnectionHealthState::ReconnectRequired, $this->state($reauth->fresh()));
    }
}
