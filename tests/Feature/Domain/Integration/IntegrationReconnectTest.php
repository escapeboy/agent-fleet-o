<?php

namespace Tests\Feature\Domain\Integration;

use App\Domain\Credential\Models\Credential;
use App\Domain\Integration\Actions\OAuthCallbackAction;
use App\Domain\Integration\Actions\OAuthConnectAction;
use App\Domain\Integration\Enums\IntegrationStatus;
use App\Domain\Integration\Models\Integration;
use App\Domain\Shared\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IntegrationReconnectTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        config(['integrations.oauth.github.client_id' => 'cid']);

        $this->team = Team::factory()->create();
    }

    private function existing(): Integration
    {
        $credential = Credential::factory()->create([
            'team_id' => $this->team->id,
            'secret_data' => [
                'access_token' => 'old-token',
                'refresh_token' => 'old-refresh',
                'token_expires_at' => now()->subDay()->toIso8601String(),
                'scope' => 'old',
                'kept' => 'yes',
            ],
            'expires_at' => now()->subDay(),
        ]);

        /** @var Integration $integration */
        $integration = Integration::factory()->create([
            'team_id' => $this->team->id,
            'driver' => 'github',
            'name' => 'My GitHub',
            'credential_id' => $credential->id,
            'status' => IntegrationStatus::RequiresReauth,
            'error_count' => 4,
            'last_ping_status' => 'error',
            'last_ping_message' => 'Bad credentials',
            'last_pinged_at' => now(),
            'config' => ['repo' => 'x'],
            'meta' => ['account' => ['label' => '@old'], 'other' => 1, 'oauth' => ['granted_scopes' => ['repo']]],
        ]);

        return $integration;
    }

    /** @param array<string, mixed> $tokenResponse */
    private function complete(array $tokenResponse, ?string $integrationId, int $userStatus = 200): Integration
    {
        Http::fake([
            'github.com/login/oauth/access_token' => Http::response($tokenResponse),
            'api.github.com/user' => Http::response(['login' => 'someone'], $userStatus),
        ]);

        $url = app(OAuthConnectAction::class)->execute(
            teamId: $this->team->id,
            driver: 'github',
            name: 'My GitHub',
            integrationId: $integrationId,
        );
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return app(OAuthCallbackAction::class)->execute('github', 'code', (string) $query['state'], $this->team->id);
    }

    public function test_reconnect_updates_the_same_integration_and_credential(): void
    {
        $integration = $this->existing();

        $result = $this->complete(
            ['access_token' => 'new-token', 'scope' => 'repo,read:org,read:user'],
            $integration->id,
        );

        $this->assertSame($integration->id, $result->id);
        $this->assertSame(1, Integration::withoutGlobalScopes()->count());
        $this->assertSame(1, Credential::withoutGlobalScopes()->count());

        $fresh = Integration::withoutGlobalScopes()->findOrFail($integration->id);
        $this->assertSame($integration->credential_id, $fresh->credential_id);
        $this->assertSame(IntegrationStatus::Active, $fresh->status);
        $this->assertSame(0, $fresh->error_count);
        $this->assertNull($fresh->last_ping_status);
        $this->assertNull($fresh->last_ping_message);
        $this->assertNull($fresh->last_pinged_at);
        $this->assertSame(['repo' => 'x'], $fresh->config);
        $this->assertArrayNotHasKey('account', (array) $fresh->meta);
        $this->assertSame(1, $fresh->meta['other']);
        $this->assertSame(['repo', 'read:org', 'read:user'], $fresh->meta['oauth']['granted_scopes']);

        $credential = Credential::withoutGlobalScopes()->findOrFail($integration->credential_id);
        $this->assertSame('new-token', $credential->secret_data['access_token']);
        $this->assertSame('yes', $credential->secret_data['kept']);
        $this->assertArrayNotHasKey('refresh_token', $credential->secret_data);
        $this->assertArrayNotHasKey('token_expires_at', $credential->secret_data);
        $this->assertArrayNotHasKey('scope', $credential->secret_data);
        $this->assertNull($credential->expires_at);
    }

    public function test_reconnect_without_scope_removes_old_granted_scopes_and_sets_expiry(): void
    {
        $integration = $this->existing();

        $this->complete(['access_token' => 'new-token', 'expires_in' => 3600], $integration->id);

        $fresh = Integration::withoutGlobalScopes()->findOrFail($integration->id);
        $this->assertArrayNotHasKey('granted_scopes', (array) ($fresh->meta['oauth'] ?? []));
        $this->assertNotNull(Credential::withoutGlobalScopes()->findOrFail($integration->credential_id)->expires_at);
    }

    public function test_reconnect_creates_a_credential_when_none_exists(): void
    {
        /** @var Integration $integration */
        $integration = Integration::factory()->create([
            'team_id' => $this->team->id,
            'driver' => 'github',
            'credential_id' => null,
        ]);

        $this->complete(['access_token' => 'new-token'], $integration->id);

        $fresh = Integration::withoutGlobalScopes()->findOrFail($integration->id);
        $this->assertNotNull($fresh->credential_id);
        $this->assertSame(1, Integration::withoutGlobalScopes()->count());
    }

    public function test_reconnect_with_rejected_credentials_changes_nothing(): void
    {
        $integration = $this->existing();

        try {
            $this->complete(['access_token' => 'bad-token'], $integration->id, 401);
            $this->fail('Expected validation to fail.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('validation failed', $e->getMessage());
        }

        $this->assertSame(IntegrationStatus::RequiresReauth, $integration->fresh()->status);
        $this->assertSame(
            'old-token',
            Credential::withoutGlobalScopes()->findOrFail($integration->credential_id)->secret_data['access_token'],
        );
    }

    public function test_reconnect_rejects_another_teams_or_deleted_integration(): void
    {
        /** @var Integration $foreign */
        $foreign = Integration::factory()->create(['driver' => 'github']);
        $deleted = $this->existing();
        $deleted->delete();

        foreach ([$foreign->id, $deleted->id] as $id) {
            try {
                $this->complete(['access_token' => 'new-token'], $id);
                $this->fail('Expected the integration not to be found.');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('not found', $e->getMessage());
            }
        }
    }

    public function test_new_connection_stores_granted_scopes(): void
    {
        $result = $this->complete(['access_token' => 'new-token', 'scope' => 'repo read:user'], null);

        $fresh = Integration::withoutGlobalScopes()->findOrFail($result->id);
        $this->assertSame(['repo', 'read:user'], $fresh->meta['oauth']['granted_scopes']);
    }
}
