<?php

namespace Tests\Feature\Domain\Tool;

use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Actions\CheckToolConnectionAction;
use App\Domain\Tool\DTOs\ToolConnectionCheckResult;
use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\McpHttpClient;
use App\Domain\Tool\Services\ToolDefinitionPinner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class CheckToolConnectionActionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeTool(array $attributes = []): Tool
    {
        return Tool::factory()->create($attributes + [
            'team_id' => Team::factory()->create()->id,
            'type' => ToolType::McpHttp,
            'transport_config' => ['url' => 'https://mcp.example.com/mcp'],
        ]);
    }

    private function mockClient(): MockInterface
    {
        $mock = Mockery::mock(McpHttpClient::class);
        $this->app->instance(McpHttpClient::class, $mock);

        return $mock;
    }

    private function check(Tool $tool): ToolConnectionCheckResult
    {
        return app(CheckToolConnectionAction::class)->execute($tool);
    }

    public function test_success_stores_healthy_and_syncs_definitions(): void
    {
        $tool = $this->makeTool(['health_status' => 'unreachable', 'health_error' => 'old reason']);
        $this->mockClient()->shouldReceive('listTools')->once()
            ->andReturn([['name' => 'ping', 'description' => 'Ping']]);

        $result = $this->check($tool);

        $this->assertTrue($result->healthy);
        $this->assertNull($result->error);
        $this->assertSame(ToolDefinitionPinner::APPLIED, $result->definitionsOutcome);
        $tool->refresh();
        $this->assertSame('healthy', $tool->health_status);
        $this->assertNotNull($tool->last_health_check);
        $this->assertNull($tool->health_error);
        $this->assertSame('ping', $tool->tool_definitions[0]['name']);
        $this->assertArrayNotHasKey('health_error', $tool->toArray());
    }

    public function test_failure_stores_unreachable_and_keeps_the_hint(): void
    {
        $tool = $this->makeTool();
        $this->mockClient()->shouldReceive('listTools')->once()
            ->andThrow(new \RuntimeException('MCP SSE connect failed: HTTP 401 Hint: the server rejected the credentials.'));

        $result = $this->check($tool);

        $this->assertFalse($result->healthy);
        $tool->refresh();
        $this->assertSame('unreachable', $tool->health_status);
        $this->assertNotNull($tool->last_health_check);
        $this->assertStringContainsString('Hint: the server rejected the credentials.', (string) $tool->health_error);
        $this->assertSame($tool->health_error, $result->error);
    }

    public function test_missing_url_stores_a_reason_without_calling_the_client(): void
    {
        $tool = $this->makeTool(['transport_config' => []]);
        $this->mockClient()->shouldNotReceive('listTools');

        $this->check($tool);

        $tool->refresh();
        $this->assertSame('unreachable', $tool->health_status);
        $this->assertStringContainsString('No server URL', (string) $tool->health_error);
    }

    public function test_reason_never_contains_known_secrets(): void
    {
        $url = 'https://alice:urlpass123456@mcp.example.com/hooks/abc123def456ghi789/mcp?api_key=querysecret987';
        $tool = $this->makeTool([
            'transport_config' => ['url' => $url, 'headers' => ['X-Custom' => 'custom-header-secret', 'Authorization' => 'Bearer header-bearer-value']],
            'credentials' => ['api_key' => 'plain-api-key-value'],
        ]);
        $this->mockClient()->shouldReceive('listTools')->once()->andThrow(new \RuntimeException(
            "Failed for {$url}: custom-header-secret header-bearer-value plain-api-key-value querysecret987 urlpass123456",
        ));

        $this->check($tool);

        $reason = (string) $tool->refresh()->health_error;
        foreach (['urlpass123456', 'alice:', 'querysecret987', 'abc123def456ghi789', 'custom-header-secret', 'header-bearer-value', 'plain-api-key-value'] as $secret) {
            $this->assertStringNotContainsString($secret, $reason);
        }
        $this->assertStringContainsString('mcp.example.com', $reason);
    }

    public function test_long_html_reason_is_stripped_and_capped(): void
    {
        $tool = $this->makeTool();
        $this->mockClient()->shouldReceive('listTools')->once()
            ->andThrow(new \RuntimeException('<html><body><h1>Bad gateway</h1>'.str_repeat('x', 2000).'</body></html>'));

        $this->check($tool);

        $reason = (string) $tool->refresh()->health_error;
        $this->assertStringContainsString('Bad gateway', $reason);
        $this->assertStringNotContainsString('<h1>', $reason);
        $this->assertLessThanOrEqual(500, mb_strlen($reason));
    }

    public function test_sends_the_bearer_token_credential(): void
    {
        $tool = $this->makeTool(['credentials' => ['bearer_token' => 'bearer-token-value']]);
        $this->mockClient()->shouldReceive('listTools')->once()
            ->withArgs(fn (string $url, array $headers) => $headers === ['Authorization' => 'Bearer bearer-token-value'])
            ->andReturn([]);

        $this->assertTrue($this->check($tool)->healthy);
    }

    public function test_oauth_token_replaces_any_authorization_header(): void
    {
        $tool = $this->makeTool([
            'transport_config' => ['url' => 'https://mcp.example.com/mcp', 'headers' => ['authorization' => 'Bearer stale']],
            'credentials' => ['api_key' => 'plain-api-key-value', 'oauth' => [
                'access_token' => 'oauth-access-token',
                'expires_at' => now()->addHour()->format(DATE_ATOM),
                'status' => 'connected',
            ]],
        ]);
        $this->mockClient()->shouldReceive('listTools')->once()
            ->withArgs(fn (string $url, array $headers) => $headers === ['Authorization' => 'Bearer oauth-access-token'])
            ->andReturn([]);

        $this->assertTrue($this->check($tool)->healthy);
    }

    public function test_oauth_needing_reconnection_is_reported_without_a_call(): void
    {
        $tool = $this->makeTool(['credentials' => ['oauth' => [
            'access_token' => 'oauth-access-token',
            'status' => 'needs_reconnect',
            'last_error' => 'Token refresh failed: HTTP 400 (invalid_grant)',
        ]]]);
        $this->mockClient()->shouldNotReceive('listTools');

        $this->check($tool);

        $tool->refresh();
        $this->assertSame('unreachable', $tool->health_status);
        $this->assertStringContainsString('Token refresh failed: HTTP 400 (invalid_grant)', (string) $tool->health_error);
    }

    public function test_ssrf_guard_refuses_a_private_address_for_a_team_tool(): void
    {
        config(['services.ssrf.validate_host' => true]);
        $tool = $this->makeTool(['transport_config' => ['url' => 'http://10.0.0.5/mcp']]);
        $this->mockClient()->shouldNotReceive('listTools');

        $this->check($tool);

        $this->assertSame('unreachable', $tool->refresh()->health_status);
        $this->assertStringContainsString('not allowed', (string) $tool->health_error);
    }

    public function test_ssrf_guard_is_skipped_for_a_platform_tool(): void
    {
        config(['services.ssrf.validate_host' => true]);
        $tool = $this->makeTool([
            'team_id' => null,
            'is_platform' => true,
            'transport_config' => ['url' => 'http://10.0.0.5/mcp'],
        ]);
        $this->mockClient()->shouldReceive('listTools')->once()->andReturn([]);

        $this->assertTrue($this->check($tool)->healthy);
    }
}
