<?php

namespace Tests\Feature\Http;

use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class McpToolOAuthControllerTest extends TestCase
{
    use RefreshDatabase;

    private const MCP_URL = 'https://mcp.example.com/mcp';

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        // The OAuth flow is exercised against faked example.com hosts. Pin SSRF host
        // validation off so they need no DNS (the cloud container forces it on).
        config(['services.ssrf.validate_host' => false]);

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'T',
            'slug' => 't-'.uniqid(),
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->user);
    }

    private function makeTool(array $attributes = []): Tool
    {
        return Tool::factory()->create(array_merge([
            'team_id' => $this->team->id,
            'type' => ToolType::McpHttp,
            'transport_config' => ['url' => self::MCP_URL],
            'credentials' => [],
        ], $attributes));
    }

    private function fakeOAuthServer(): void
    {
        Http::fake(function (Request $request) {
            $key = strtoupper($request->method()).' '.strtok($request->url(), '?');

            return match ($key) {
                'POST '.self::MCP_URL => Http::response('', 401, [
                    'WWW-Authenticate' => 'Bearer resource_metadata="https://mcp.example.com/.well-known/oauth-protected-resource/mcp"',
                ]),
                'GET https://mcp.example.com/.well-known/oauth-protected-resource/mcp' => Http::response([
                    'authorization_servers' => ['https://auth.example.com'],
                ]),
                'GET https://auth.example.com/.well-known/oauth-authorization-server' => Http::response([
                    'authorization_endpoint' => 'https://auth.example.com/authorize',
                    'token_endpoint' => 'https://auth.example.com/token',
                    'registration_endpoint' => 'https://auth.example.com/register',
                    'code_challenge_methods_supported' => ['S256'],
                ]),
                'POST https://auth.example.com/register' => Http::response(['client_id' => 'dyn-client'], 201),
                'POST https://auth.example.com/token' => Http::response([
                    'access_token' => 'at-1',
                    'refresh_token' => 'rt-1',
                    'expires_in' => 3600,
                ]),
                default => Http::response('', 404),
            };
        });
    }

    public function test_connect_redirects_to_the_authorization_endpoint_and_caches_the_state(): void
    {
        $this->fakeOAuthServer();
        $tool = $this->makeTool();

        $response = $this->get(route('tools.oauth.connect', $tool));

        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://auth.example.com/authorize?', $location);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('dyn-client', $query['client_id']);
        $state = Cache::get('mcp_oauth_state:'.$query['state']);
        $this->assertSame($tool->id, $state['tool_id']);
        $this->assertSame($this->team->id, $state['team_id']);
        $this->assertSame($this->user->id, $state['user_id']);
    }

    public function test_connect_returns_404_for_another_teams_tool(): void
    {
        $otherTool = Tool::factory()->create([
            'type' => ToolType::McpHttp,
            'transport_config' => ['url' => self::MCP_URL],
        ]);

        $this->get(route('tools.oauth.connect', $otherTool))->assertNotFound();
    }

    public function test_connect_redirects_back_with_an_error_for_a_non_http_tool(): void
    {
        Http::fake();
        $tool = $this->makeTool(['type' => ToolType::McpStdio, 'transport_config' => ['command' => 'echo']]);

        $this->get(route('tools.oauth.connect', $tool))
            ->assertRedirect(route('tools.show', $tool))
            ->assertSessionHas('error');

        Http::assertNothingSent();
    }

    public function test_connect_turns_discovery_failures_into_a_sanitised_error(): void
    {
        Http::fake(['*' => Http::response('', 404)]);
        $tool = $this->makeTool();

        $this->get(route('tools.oauth.connect', $tool))
            ->assertRedirect(route('tools.show', $tool))
            ->assertSessionHas('error', fn (string $error) => str_contains($error, 'OAuth connection failed'));
    }

    public function test_callback_with_a_valid_state_stores_the_tokens(): void
    {
        $this->fakeOAuthServer();
        $tool = $this->makeTool(['credentials' => ['oauth' => ['client_id' => 'dyn-client']]]);
        $this->putState('valid-state', $tool, $this->team->id);

        $this->get(route('tools.oauth.callback', ['code' => 'the-code', 'state' => 'valid-state']))
            ->assertRedirect(route('tools.show', $tool))
            ->assertSessionHas('message', 'OAuth connected.');

        $oauth = $tool->fresh()->credentials['oauth'];
        $this->assertSame('at-1', $oauth['access_token']);
        $this->assertSame('connected', $oauth['status']);
        $this->assertNull(Cache::get('mcp_oauth_state:valid-state'));
    }

    public function test_callback_rejects_a_state_of_another_team(): void
    {
        $this->fakeOAuthServer();
        $otherTeam = Team::create([
            'name' => 'Other',
            'slug' => 'o-'.uniqid(),
            'owner_id' => User::factory()->create()->id,
            'settings' => [],
        ]);
        $otherTool = Tool::factory()->create([
            'team_id' => $otherTeam->id,
            'type' => ToolType::McpHttp,
            'transport_config' => ['url' => self::MCP_URL],
            'credentials' => ['oauth' => ['client_id' => 'dyn-client']],
        ]);
        $this->putState('foreign-state', $otherTool, $otherTeam->id);

        $this->get(route('tools.oauth.callback', ['code' => 'the-code', 'state' => 'foreign-state']))
            ->assertRedirect(route('tools.index'))
            ->assertSessionHas('error');

        $this->assertArrayNotHasKey('access_token', Tool::withoutGlobalScopes()->find($otherTool->id)->credentials['oauth']);
        Http::assertNothingSent();
    }

    public function test_callback_sanitises_a_provider_error(): void
    {
        $this->get(route('tools.oauth.callback', [
            'error' => 'access_denied',
            'error_description' => '<script>alert(1)</script>User denied',
        ]))
            ->assertRedirect(route('tools.index'))
            ->assertSessionHas('error', fn (string $error) => ! str_contains($error, '<script>') && str_contains($error, 'User denied'));
    }

    public function test_callback_requires_code_and_state(): void
    {
        $this->get(route('tools.oauth.callback'))
            ->assertRedirect(route('tools.index'))
            ->assertSessionHas('error', 'Missing authorization code or state parameter.');
    }

    private function putState(string $state, Tool $tool, string $teamId): void
    {
        Cache::put('mcp_oauth_state:'.$state, [
            'tool_id' => $tool->id,
            'team_id' => $teamId,
            'user_id' => $this->user->id,
            'code_verifier' => 'verifier',
            'redirect_uri' => route('tools.oauth.callback'),
            'authorization_endpoint' => 'https://auth.example.com/authorize',
            'token_endpoint' => 'https://auth.example.com/token',
            'resource' => self::MCP_URL,
        ], now()->addMinutes(10));
    }
}
