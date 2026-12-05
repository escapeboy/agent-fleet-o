<?php

namespace Tests\Feature\Mcp;

use App\Infrastructure\AI\Services\ClaudeCodeUsageMeter;
use App\Mcp\Servers\AgentFleetServer;
use App\Mcp\Tools\Shared\LocalAgentUsageGetTool;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use ReflectionProperty;
use Tests\TestCase;

class LocalAgentUsageGetToolTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->now = CarbonImmutable::parse('2026-01-01 00:00:00', 'UTC');
        CarbonImmutable::setTestNow($this->now);
        config(['app.deployment_mode' => 'self_hosted', 'cloud.mode' => false]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function callTool(array $args = []): Response
    {
        return (new LocalAgentUsageGetTool)->handle(new Request($args));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->content(), true);
    }

    private function recordUsage(): void
    {
        $meter = app(ClaudeCodeUsageMeter::class);
        $meter->record('claude-code', [
            ['rate_limit_type' => 'five_hour', 'status' => 'allowed_warning', 'resets_at' => $this->now->addHours(2)->getTimestamp(), 'utilization' => 0.81],
        ], $this->now);
        $meter->record('claude-code-vps', [
            ['rate_limit_type' => 'seven_day', 'status' => 'allowed', 'resets_at' => null, 'utilization' => null],
        ], $this->now);
    }

    public function test_returns_cached_windows_for_all_agents(): void
    {
        $this->actingAs(User::factory()->create(['is_super_admin' => false]));
        $this->recordUsage();

        $response = $this->callTool();

        $this->assertFalse($response->isError(), (string) $response->content());
        $data = $this->decode($response);
        $this->assertSame(['claude-code', 'claude-code-vps'], array_keys($data['agents']));
        $this->assertSame([
            'rate_limit_type' => 'five_hour',
            'status' => 'allowed_warning',
            'resets_at' => $this->now->addHours(2)->toIso8601String(),
            'utilization' => 0.81,
            'observed_at' => $this->now->toIso8601String(),
        ], $data['agents']['claude-code'][0]);
        $this->assertNull($data['agents']['claude-code-vps'][0]['resets_at']);
        $this->assertArrayHasKey('note', $data);
    }

    public function test_filters_by_agent_key(): void
    {
        $this->actingAs(User::factory()->create(['is_super_admin' => false]));
        $this->recordUsage();

        $data = $this->decode($this->callTool(['agent_key' => 'claude-code-vps']));

        $this->assertSame(['claude-code-vps'], array_keys($data['agents']));
        $this->assertSame('seven_day', $data['agents']['claude-code-vps'][0]['rate_limit_type']);
    }

    public function test_returns_empty_list_when_nothing_is_cached(): void
    {
        $this->actingAs(User::factory()->create(['is_super_admin' => false]));

        $response = $this->callTool();

        $this->assertFalse($response->isError());
        $this->assertSame([], $this->decode($response)['agents']);
    }

    public function test_non_super_admin_is_denied_in_cloud_mode(): void
    {
        config(['app.deployment_mode' => 'cloud']);
        $this->actingAs(User::factory()->create(['is_super_admin' => false]));
        $this->recordUsage();

        $this->assertTrue($this->callTool()->isError());
    }

    public function test_super_admin_can_read_in_cloud_mode(): void
    {
        config(['app.deployment_mode' => 'cloud']);
        $this->actingAs(User::factory()->create(['is_super_admin' => true]));
        $this->recordUsage();

        $response = $this->callTool();

        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertArrayHasKey('claude-code', $this->decode($response)['agents']);
    }

    public function test_tool_is_registered_on_the_server(): void
    {
        $tools = (new ReflectionProperty(AgentFleetServer::class, 'tools'))->getDefaultValue();

        $this->assertContains(LocalAgentUsageGetTool::class, $tools);
    }
}
