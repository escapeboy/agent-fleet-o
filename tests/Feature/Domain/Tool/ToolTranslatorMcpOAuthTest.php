<?php

namespace Tests\Feature\Domain\Tool;

use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\ToolTranslator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ToolTranslatorMcpOAuthTest extends TestCase
{
    use RefreshDatabase;

    private const MCP_URL = 'https://mcp.example.com/mcp';

    private const TOKEN_URL = 'https://auth.example.com/token';

    private bool $refreshFails = false;

    protected function setUp(): void
    {
        parent::setUp();

        // The OAuth flow is exercised against faked example.com hosts. Pin SSRF host
        // validation off so they need no DNS (the cloud container forces it on).
        config(['services.ssrf.validate_host' => false]);

        Http::fake(function (Request $request) {
            if ($request->url() === self::TOKEN_URL) {
                if ($this->refreshFails) {
                    return Http::response(['error' => 'invalid_grant'], 400);
                }

                return Http::response(['access_token' => 'at-new', 'refresh_token' => 'rt-new', 'expires_in' => 3600]);
            }

            if ($request->url() === self::MCP_URL) {
                return Http::response([
                    'jsonrpc' => '2.0',
                    'id' => 1,
                    'result' => ['content' => [['type' => 'text', 'text' => 'ok']]],
                ]);
            }

            return Http::response('', 404);
        });
    }

    private function makeTool(array $credentials, array $transportConfig = []): Tool
    {
        return Tool::factory()->create([
            'type' => ToolType::McpHttp,
            'transport_config' => array_merge(['url' => self::MCP_URL], $transportConfig),
            'credentials' => $credentials,
            'tool_definitions' => [[
                'name' => 'search',
                'description' => 'Search',
                'input_schema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]],
            ]],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function oauth(\DateTimeInterface $expiresAt, string $status = 'connected'): array
    {
        return [
            'client_id' => 'c1',
            'access_token' => 'at-old',
            'refresh_token' => 'rt-old',
            'expires_at' => $expiresAt->format(DATE_ATOM),
            'token_endpoint' => self::TOKEN_URL,
            'status' => $status,
            'last_error' => $status === 'needs_reconnect' ? 'Token refresh failed: HTTP 400 (invalid_grant)' : null,
        ];
    }

    private function invokeTool(Tool $tool): string
    {
        $tools = app(ToolTranslator::class)->toPrismTools($tool);
        $this->assertCount(1, $tools);

        return (string) $tools[0]->handle('hello');
    }

    /**
     * @return list<string>
     */
    private function mcpAuthorizationHeaders(): array
    {
        return Http::recorded()
            ->filter(fn (array $pair) => $pair[0]->url() === self::MCP_URL)
            ->map(fn (array $pair) => $pair[0]->header('Authorization')[0] ?? '')
            ->values()
            ->all();
    }

    public function test_oauth_access_token_is_sent_as_bearer_and_overrides_other_auth(): void
    {
        $tool = $this->makeTool(
            ['api_key' => 'static-key', 'oauth' => $this->oauth(now()->addHour())],
            ['headers' => ['Authorization' => 'Bearer config-header', 'X-Extra' => 'yes']],
        );

        $this->assertSame('ok', $this->invokeTool($tool));

        $headers = $this->mcpAuthorizationHeaders();
        $this->assertNotEmpty($headers);
        $this->assertSame(['Bearer at-old'], array_values(array_unique($headers)));
        Http::assertSent(fn (Request $r) => $r->url() === self::MCP_URL && $r->header('X-Extra') === ['yes']);
        Http::assertNotSent(fn (Request $r) => $r->url() === self::TOKEN_URL);
    }

    public function test_expiring_access_token_is_refreshed_before_the_call(): void
    {
        $tool = $this->makeTool(['oauth' => $this->oauth(now()->addSeconds(30))]);

        $this->assertSame('ok', $this->invokeTool($tool));

        Http::assertSent(fn (Request $r) => $r->url() === self::TOKEN_URL && $r['grant_type'] === 'refresh_token');
        $this->assertSame(['Bearer at-new'], array_values(array_unique($this->mcpAuthorizationHeaders())));
        $this->assertSame('at-new', $tool->fresh()->credentials['oauth']['access_token']);
    }

    public function test_tool_needing_reconnection_returns_a_clear_error_without_calling_the_server(): void
    {
        $tool = $this->makeTool(['oauth' => $this->oauth(now()->addHour(), 'needs_reconnect')]);

        $result = $this->invokeTool($tool);

        $this->assertStringContainsString('needs to be re-connected via OAuth', $result);
        $this->assertStringContainsString('invalid_grant', $result);
        $this->assertSame([], $this->mcpAuthorizationHeaders());
    }

    public function test_failed_refresh_returns_the_reconnect_error(): void
    {
        $this->refreshFails = true;

        $tool = $this->makeTool(['oauth' => $this->oauth(now()->subMinute())]);

        $result = $this->invokeTool($tool);

        $this->assertStringContainsString('needs to be re-connected via OAuth', $result);
        $this->assertSame('needs_reconnect', $tool->fresh()->credentials['oauth']['status']);
        $this->assertSame([], $this->mcpAuthorizationHeaders());
    }

    public function test_tool_without_oauth_keeps_the_api_key_bearer(): void
    {
        $tool = $this->makeTool(['api_key' => 'static-key']);

        $this->assertSame('ok', $this->invokeTool($tool));

        $this->assertSame(['Bearer static-key'], array_values(array_unique($this->mcpAuthorizationHeaders())));
    }
}
