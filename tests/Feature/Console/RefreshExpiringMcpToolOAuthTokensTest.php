<?php

namespace Tests\Feature\Console;

use App\Domain\Tool\Enums\ToolStatus;
use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RefreshExpiringMcpToolOAuthTokensTest extends TestCase
{
    use RefreshDatabase;

    private const GOOD_TOKEN_URL = 'https://auth.example.com/token';

    private const BAD_TOKEN_URL = 'https://broken.example.com/token';

    protected function setUp(): void
    {
        parent::setUp();

        // The OAuth flow is exercised against faked example.com hosts. Pin SSRF host
        // validation off so they need no DNS (the cloud container forces it on).
        config(['services.ssrf.validate_host' => false]);

        Http::fake(function (Request $request) {
            return match ($request->url()) {
                self::GOOD_TOKEN_URL => Http::response([
                    'access_token' => 'at-new-'.$request['refresh_token'],
                    'refresh_token' => 'rt-new',
                    'expires_in' => 3600,
                ]),
                self::BAD_TOKEN_URL => Http::response(['error' => 'invalid_grant'], 400),
                default => Http::response('', 404),
            };
        });
    }

    private function makeTool(\DateTimeInterface $expiresAt, string $oauthStatus = 'connected', string $tokenUrl = self::GOOD_TOKEN_URL, ToolStatus $status = ToolStatus::Active): Tool
    {
        return Tool::factory()->create([
            'type' => ToolType::McpHttp,
            'status' => $status,
            'transport_config' => ['url' => 'https://mcp.example.com/mcp'],
            'credentials' => ['oauth' => [
                'client_id' => 'c1',
                'access_token' => 'at-old',
                'refresh_token' => 'rt-old',
                'expires_at' => $expiresAt->format(DATE_ATOM),
                'token_endpoint' => $tokenUrl,
                'status' => $oauthStatus,
            ]],
        ]);
    }

    private function oauthOf(Tool $tool): array
    {
        return Tool::withoutGlobalScopes()->find($tool->id)->credentials['oauth'];
    }

    public function test_refreshes_tools_expiring_within_ten_minutes_and_skips_others(): void
    {
        $expiring = $this->makeTool(now()->addMinutes(5));
        $notExpiring = $this->makeTool(now()->addHour());
        $needsReconnect = $this->makeTool(now()->addMinutes(5), 'needs_reconnect');
        $disabled = $this->makeTool(now()->addMinutes(5), status: ToolStatus::Disabled);

        $this->artisan('integrations:refresh-tokens')
            ->expectsOutputToContain('Refreshed 1 MCP tool OAuth token(s), 0 failed.')
            ->assertSuccessful();

        $this->assertSame('at-new-rt-old', $this->oauthOf($expiring)['access_token']);
        $this->assertSame('rt-new', $this->oauthOf($expiring)['refresh_token']);
        $this->assertSame('at-old', $this->oauthOf($notExpiring)['access_token']);
        $this->assertSame('at-old', $this->oauthOf($needsReconnect)['access_token']);
        $this->assertSame('at-old', $this->oauthOf($disabled)['access_token']);
        Http::assertSentCount(1);
    }

    public function test_marks_a_tool_needs_reconnect_when_its_refresh_fails(): void
    {
        $broken = $this->makeTool(now()->addMinutes(2), tokenUrl: self::BAD_TOKEN_URL);

        $this->artisan('integrations:refresh-tokens')->assertSuccessful();

        $oauth = $this->oauthOf($broken);
        $this->assertSame('needs_reconnect', $oauth['status']);
        $this->assertStringContainsString('invalid_grant', $oauth['last_error']);
    }
}
