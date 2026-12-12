<?php

namespace Tests\Feature\Domain\Tool;

use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\McpOAuthClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class McpOAuthClientTest extends TestCase
{
    use RefreshDatabase;

    private const MCP_URL = 'https://mcp.example.com/mcp';

    private const AS_METADATA = [
        'issuer' => 'https://auth.example.com',
        'authorization_endpoint' => 'https://auth.example.com/authorize',
        'token_endpoint' => 'https://auth.example.com/token',
        'registration_endpoint' => 'https://auth.example.com/register',
        'code_challenge_methods_supported' => ['S256'],
    ];

    /** @var list<string> */
    private array $requested = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The OAuth flow is exercised against faked example.com hosts. Pin SSRF host
        // validation off so they need no DNS (the cloud container forces it on).
        config(['services.ssrf.validate_host' => false]);
    }

    private function makeTool(array $credentials = []): Tool
    {
        return Tool::factory()->create([
            'type' => ToolType::McpHttp,
            'transport_config' => ['url' => self::MCP_URL],
            'credentials' => $credentials,
        ]);
    }

    /**
     * @param  array<string, mixed>  $routes  "METHOD url" => response or callable returning one
     */
    private function fakeServer(array $routes): void
    {
        Http::fake(function (Request $request) use ($routes) {
            $key = strtoupper($request->method()).' '.strtok($request->url(), '?');
            $this->requested[] = $key;
            $response = $routes[$key] ?? null;

            if (is_callable($response)) {
                return $response($request);
            }

            return $response ?? Http::response('', 404);
        });
    }

    private function client(): McpOAuthClient
    {
        return app(McpOAuthClient::class);
    }

    public function test_discovery_follows_resource_metadata_from_www_authenticate_header(): void
    {
        $this->fakeServer([
            'POST '.self::MCP_URL => fn () => Http::response('', 401, [
                'WWW-Authenticate' => 'Bearer resource_metadata="https://mcp.example.com/custom/prm"',
            ]),
            'GET https://mcp.example.com/custom/prm' => fn () => Http::response([
                'resource' => self::MCP_URL,
                'authorization_servers' => ['https://auth.example.com'],
                'scopes_supported' => ['mcp:read', 'mcp:write'],
            ]),
            'GET https://auth.example.com/.well-known/oauth-authorization-server' => fn () => Http::response(self::AS_METADATA),
        ]);

        $metadata = $this->client()->discover($this->makeTool());

        $this->assertSame('https://auth.example.com', $metadata['issuer']);
        $this->assertSame('https://auth.example.com/authorize', $metadata['authorization_endpoint']);
        $this->assertSame('https://auth.example.com/token', $metadata['token_endpoint']);
        $this->assertSame('https://auth.example.com/register', $metadata['registration_endpoint']);
        $this->assertSame('mcp:read mcp:write', $metadata['scope']);
        $this->assertSame(self::MCP_URL, $metadata['resource']);
        $this->assertNotContains('GET https://mcp.example.com/.well-known/oauth-protected-resource', $this->requested);
    }

    public function test_discovery_falls_back_to_well_known_protected_resource_locations(): void
    {
        $this->fakeServer([
            'POST '.self::MCP_URL => fn () => Http::response('', 401),
            'GET https://mcp.example.com/.well-known/oauth-protected-resource' => fn () => Http::response([
                'authorization_servers' => ['https://auth.example.com/tenant'],
            ]),
            'GET https://auth.example.com/.well-known/openid-configuration/tenant' => fn () => Http::response(self::AS_METADATA),
        ]);

        $metadata = $this->client()->discover($this->makeTool());

        $this->assertSame('https://auth.example.com/tenant', $metadata['issuer']);
        $this->assertSame('https://auth.example.com/token', $metadata['token_endpoint']);
        $this->assertNull($metadata['scope']);
        $this->assertSame([
            'POST '.self::MCP_URL,
            'GET https://mcp.example.com/.well-known/oauth-protected-resource/mcp',
            'GET https://mcp.example.com/.well-known/oauth-protected-resource',
            'GET https://auth.example.com/.well-known/oauth-authorization-server/tenant',
            'GET https://auth.example.com/.well-known/openid-configuration/tenant',
        ], $this->requested);
    }

    public function test_discovery_uses_the_mcp_origin_without_protected_resource_metadata(): void
    {
        $this->fakeServer([
            'POST '.self::MCP_URL => fn () => Http::response('', 401),
            'GET https://mcp.example.com/.well-known/oauth-authorization-server' => fn () => Http::response([
                'authorization_endpoint' => 'https://mcp.example.com/authorize',
                'token_endpoint' => 'https://mcp.example.com/token',
            ]),
        ]);

        $metadata = $this->client()->discover($this->makeTool());

        $this->assertSame('https://mcp.example.com', $metadata['issuer']);
        $this->assertSame('https://mcp.example.com/authorize', $metadata['authorization_endpoint']);
        $this->assertNull($metadata['registration_endpoint']);
    }

    public function test_discovery_rejects_a_server_without_s256(): void
    {
        $this->fakeServer([
            'POST '.self::MCP_URL => fn () => Http::response('', 401),
            'GET https://mcp.example.com/.well-known/oauth-authorization-server' => fn () => Http::response(
                array_merge(self::AS_METADATA, ['code_challenge_methods_supported' => ['plain']]),
            ),
        ]);

        $this->expectExceptionMessage('S256');

        $this->client()->discover($this->makeTool());
    }

    public function test_discovery_rejects_plain_http_endpoints(): void
    {
        $this->fakeServer([
            'POST '.self::MCP_URL => fn () => Http::response('', 401),
            'GET https://mcp.example.com/.well-known/oauth-authorization-server' => fn () => Http::response(
                array_merge(self::AS_METADATA, ['token_endpoint' => 'http://auth.example.com/token']),
            ),
        ]);

        $this->expectExceptionMessage('https');

        $this->client()->discover($this->makeTool());
    }

    public function test_ensure_client_registers_dynamically_and_keeps_other_credentials(): void
    {
        $this->fakeServer([
            'POST https://auth.example.com/register' => function (Request $request) {
                $this->assertSame('none', $request['token_endpoint_auth_method']);
                $this->assertSame([route('tools.oauth.callback')], $request['redirect_uris']);

                return Http::response(['client_id' => 'dyn-client'], 201);
            },
        ]);

        $tool = $this->makeTool(['api_key' => 'keep-me']);
        $client = $this->client()->ensureClient($tool, self::AS_METADATA);

        $this->assertSame('dyn-client', $client['client_id']);
        $credentials = $tool->fresh()->credentials;
        $this->assertSame('dyn-client', $credentials['oauth']['client_id']);
        $this->assertSame('keep-me', $credentials['api_key']);
    }

    public function test_ensure_client_reuses_a_stored_client_id(): void
    {
        $this->fakeServer([]);

        $tool = $this->makeTool(['oauth' => ['client_id' => 'stored-client']]);
        $client = $this->client()->ensureClient($tool, self::AS_METADATA);

        $this->assertSame('stored-client', $client['client_id']);
        $this->assertSame([], $this->requested);
    }

    public function test_ensure_client_fails_clearly_without_registration_endpoint(): void
    {
        $metadata = self::AS_METADATA;
        $metadata['registration_endpoint'] = null;

        $this->expectExceptionMessage('dynamic client registration');

        $this->client()->ensureClient($this->makeTool(), $metadata);
    }

    public function test_begin_authorization_builds_a_pkce_url_and_caches_the_state(): void
    {
        $tool = $this->makeTool(['oauth' => ['client_id' => 'stored-client']]);
        $metadata = array_merge(self::AS_METADATA, ['scope' => 'mcp:read', 'resource' => self::MCP_URL]);

        $url = $this->client()->beginAuthorization($tool, (string) $tool->team_id, 'user-1', $metadata);

        $this->assertStringStartsWith('https://auth.example.com/authorize?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('stored-client', $query['client_id']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(self::MCP_URL, $query['resource']);
        $this->assertSame('mcp:read', $query['scope']);
        $this->assertSame(route('tools.oauth.callback'), $query['redirect_uri']);

        $state = Cache::get('mcp_oauth_state:'.$query['state']);
        $this->assertSame($tool->id, $state['tool_id']);
        $this->assertSame((string) $tool->team_id, $state['team_id']);
        $expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', $state['code_verifier'], true)), '+/', '-_'), '=');
        $this->assertSame($expectedChallenge, $query['code_challenge']);
    }

    public function test_exchange_code_stores_tokens_and_the_state_is_single_use(): void
    {
        $this->fakeServer([
            'POST https://auth.example.com/token' => function (Request $request) {
                $this->assertSame('authorization_code', $request['grant_type']);
                $this->assertSame('the-code', $request['code']);
                $this->assertSame('verifier', $request['code_verifier']);

                return Http::response(['access_token' => 'at-1', 'refresh_token' => 'rt-1', 'expires_in' => 3600]);
            },
        ]);

        $tool = $this->makeTool(['api_key' => 'keep-me', 'oauth' => ['client_id' => 'c1']]);
        $this->putState('s1', $tool);

        $this->client()->exchangeCode('s1', 'the-code', (string) $tool->team_id);

        $credentials = $tool->fresh()->credentials;
        $this->assertSame('at-1', $credentials['oauth']['access_token']);
        $this->assertSame('rt-1', $credentials['oauth']['refresh_token']);
        $this->assertSame('connected', $credentials['oauth']['status']);
        $this->assertSame('https://auth.example.com/token', $credentials['oauth']['token_endpoint']);
        $this->assertNotNull($credentials['oauth']['expires_at']);
        $this->assertSame('keep-me', $credentials['api_key']);

        $this->expectExceptionMessage('Invalid or expired OAuth state');
        $this->client()->exchangeCode('s1', 'the-code', (string) $tool->team_id);
    }

    public function test_exchange_code_rejects_a_state_of_another_team(): void
    {
        $this->fakeServer([]);
        $tool = $this->makeTool(['oauth' => ['client_id' => 'c1']]);
        $this->putState('s2', $tool);

        try {
            $this->client()->exchangeCode('s2', 'code', 'another-team-id');
            $this->fail('Expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('team', $e->getMessage());
        }

        $this->assertArrayNotHasKey('access_token', $tool->fresh()->credentials['oauth']);
        $this->assertSame([], $this->requested);
    }

    public function test_refresh_rotates_tokens(): void
    {
        $this->fakeServer([
            'POST https://auth.example.com/token' => function (Request $request) {
                $this->assertSame('refresh_token', $request['grant_type']);
                $this->assertSame('rt-old', $request['refresh_token']);

                return Http::response(['access_token' => 'at-new', 'refresh_token' => 'rt-new', 'expires_in' => 3600]);
            },
        ]);

        $tool = $this->makeTool(['oauth' => $this->connectedOauth(now()->addSeconds(10))]);

        $this->assertSame('at-new', $this->client()->validAccessToken($tool));
        $oauth = $tool->fresh()->credentials['oauth'];
        $this->assertSame('rt-new', $oauth['refresh_token']);
        $this->assertSame('connected', $oauth['status']);
    }

    public function test_valid_access_token_skips_refresh_when_not_expiring(): void
    {
        $this->fakeServer([]);
        $tool = $this->makeTool(['oauth' => $this->connectedOauth(now()->addHour())]);

        $this->assertSame('at-old', $this->client()->validAccessToken($tool));
        $this->assertSame([], $this->requested);
    }

    public function test_failed_refresh_marks_the_tool_as_needing_reconnection(): void
    {
        $this->fakeServer([
            'POST https://auth.example.com/token' => fn () => Http::response(['error' => 'invalid_grant'], 400),
        ]);

        $tool = $this->makeTool(['oauth' => $this->connectedOauth(now()->subMinute())]);

        $this->assertNull($this->client()->validAccessToken($tool));
        $oauth = $tool->fresh()->credentials['oauth'];
        $this->assertSame('needs_reconnect', $oauth['status']);
        $this->assertStringContainsString('invalid_grant', $oauth['last_error']);
    }

    /**
     * @return array<string, mixed>
     */
    private function connectedOauth(\DateTimeInterface $expiresAt): array
    {
        return [
            'client_id' => 'c1',
            'access_token' => 'at-old',
            'refresh_token' => 'rt-old',
            'expires_at' => $expiresAt->format(DATE_ATOM),
            'token_endpoint' => 'https://auth.example.com/token',
            'status' => 'connected',
        ];
    }

    private function putState(string $state, Tool $tool): void
    {
        Cache::put('mcp_oauth_state:'.$state, [
            'tool_id' => $tool->id,
            'team_id' => (string) $tool->team_id,
            'user_id' => 'user-1',
            'code_verifier' => 'verifier',
            'redirect_uri' => route('tools.oauth.callback'),
            'authorization_endpoint' => 'https://auth.example.com/authorize',
            'token_endpoint' => 'https://auth.example.com/token',
            'resource' => self::MCP_URL,
        ], now()->addMinutes(10));
    }
}
