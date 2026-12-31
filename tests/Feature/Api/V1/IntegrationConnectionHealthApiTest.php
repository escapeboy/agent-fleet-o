<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Credential\Models\Credential;
use App\Domain\Integration\Models\Integration;

class IntegrationConnectionHealthApiTest extends ApiTestCase
{
    private function integration(): Integration
    {
        $credential = Credential::factory()->create([
            'team_id' => $this->team->id,
            'secret_data' => [
                'access_token' => 'secret-token-value',
                'token_expires_at' => now()->subDay()->toIso8601String(),
            ],
        ]);

        /** @var Integration $integration */
        $integration = Integration::factory()->create([
            'team_id' => $this->team->id,
            'driver' => 'github',
            'credential_id' => $credential->id,
        ]);

        return $integration;
    }

    public function test_index_and_show_return_connection_health_without_secrets(): void
    {
        $integration = $this->integration();
        $this->actingAsApiUser();

        $index = $this->getJson('/api/v1/integrations')
            ->assertOk()
            ->assertJsonPath('data.0.connection_health.state', 'reconnect_required')
            ->assertJsonPath('data.0.connection_health.missing_scopes', []);

        $show = $this->getJson("/api/v1/integrations/{$integration->id}")
            ->assertOk()
            ->assertJsonPath('data.connection_health.state', 'reconnect_required');

        $this->assertStringNotContainsString('secret-token-value', (string) $index->getContent());
        $this->assertStringNotContainsString('secret-token-value', (string) $show->getContent());
    }
}
