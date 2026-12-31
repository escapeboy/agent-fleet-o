<?php

namespace Tests\Feature\Mcp;

use App\Domain\Credential\Models\Credential;
use App\Domain\Integration\Models\Integration;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Integration\IntegrationListTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Request;
use Tests\TestCase;

class IntegrationListToolHealthTest extends TestCase
{
    use RefreshDatabase;

    private function integration(Team $team, string $token): Integration
    {
        $credential = Credential::factory()->create([
            'team_id' => $team->id,
            'secret_data' => [
                'access_token' => $token,
                'token_expires_at' => now()->addDay()->toIso8601String(),
            ],
        ]);

        /** @var Integration $integration */
        $integration = Integration::factory()->create([
            'team_id' => $team->id,
            'driver' => 'github',
            'credential_id' => $credential->id,
        ]);

        return $integration;
    }

    public function test_list_returns_connection_health_for_the_current_team_without_tokens(): void
    {
        $team = Team::factory()->create();
        $mine = $this->integration($team, 'secret-token-mine');
        $this->integration(Team::factory()->create(), 'secret-token-other');
        app()->instance('mcp.team_id', $team->id);

        $text = (string) app(IntegrationListTool::class)->handle(new Request([]))->content();
        $payload = json_decode($text, true);

        $this->assertSame(1, $payload['total']);
        $this->assertSame($mine->id, $payload['integrations'][0]['id']);
        $health = $payload['integrations'][0]['connection_health'];
        $this->assertSame('expiring_soon', $health['state']);
        $this->assertNotNull($health['expires_at']);
        $this->assertSame([], $health['missing_scopes']);
        $this->assertStringNotContainsString('secret-token', $text);
    }
}
