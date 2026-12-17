<?php

namespace Tests\Feature\Domain\Tool;

use App\Domain\Agent\Models\Agent;
use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\ToolTranslator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ToolTranslatorAgentEgressTest extends TestCase
{
    use RefreshDatabase;

    private const MCP_URL = 'https://mcp.example.com/mcp';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.ssrf.validate_host' => false]);
        config(['agent.browser_sandbox_url' => 'http://browser_sidecar:8090']);
        config(['agent.browser_sandbox_secret' => 'test-secret']);
        config(['agent.browser_sandbox_mode' => 'sidecar']);

        foreach (['browser.plan_gate', 'browser.max_steps_gate', 'browser.timeout_gate'] as $binding) {
            if ($this->app->bound($binding)) {
                $this->app->offsetUnset($binding);
            }
        }

        Http::fake([
            'http://browser_sidecar:8090/run' => Http::response([
                'status' => 'success', 'output' => 'done', 'steps_taken' => 1,
                'duration_ms' => 100, 'screenshots' => [], 'urls_visited' => [],
            ], 200),
            self::MCP_URL => Http::response([
                'jsonrpc' => '2.0',
                'id' => 1,
                'result' => ['content' => [['type' => 'text', 'text' => 'mcp-ok']]],
            ]),
        ]);
    }

    private function agent(?array $allowlist): Agent
    {
        $config = $allowlist === null ? [] : ['egress_allowlist' => $allowlist];

        return Agent::factory()->create(['config' => $config]);
    }

    private function mcpTool(): Tool
    {
        return Tool::factory()->create([
            'type' => ToolType::McpHttp,
            'transport_config' => ['url' => self::MCP_URL],
            'tool_definitions' => [[
                'name' => 'search',
                'description' => 'Search',
                'input_schema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]],
            ]],
        ]);
    }

    private function browserTool(?array $domains = null): Tool
    {
        return Tool::factory()->create([
            'type' => ToolType::BuiltIn,
            'transport_config' => ['kind' => 'browser'],
            'network_policy' => $domains === null ? null : ['allowed_domains' => $domains],
        ]);
    }

    private function callMcp(?Agent $agent): string
    {
        $tools = app(ToolTranslator::class)->toPrismTools($this->mcpTool(), [], null, null, $agent);

        return (string) $tools[0]->handle('hello');
    }

    public function test_mcp_call_to_a_host_outside_the_list_is_blocked_before_any_request(): void
    {
        $result = $this->callMcp($this->agent(['api.other.com']));

        $this->assertStringStartsWith('Error: blocked by egress policy', $result);
        $this->assertStringContainsString('mcp.example.com', $result);
        Http::assertNothingSent();
    }

    public function test_empty_list_denies_all_mcp_calls(): void
    {
        $this->assertStringStartsWith('Error: blocked by egress policy', $this->callMcp($this->agent([])));
        Http::assertNothingSent();
    }

    public function test_mcp_call_passes_when_host_is_allowed_or_no_policy(): void
    {
        $this->assertSame('mcp-ok', $this->callMcp($this->agent(['mcp.example.com'])));
        $this->assertSame('mcp-ok', $this->callMcp($this->agent(['*.example.com'])));
        $this->assertSame('mcp-ok', $this->callMcp($this->agent(null)));
        $this->assertSame('mcp-ok', $this->callMcp(null));
    }

    public function test_browser_start_url_outside_the_list_is_blocked(): void
    {
        $tools = app(ToolTranslator::class)->toPrismTools($this->browserTool(), [], null, null, $this->agent(['good.example.com']));

        $result = (string) $tools[0]->handle(task: 'look', start_url: 'https://evil.example.org/page');

        $this->assertStringStartsWith('Error: blocked by egress policy', $result);
        Http::assertNothingSent();
    }

    public function test_browser_gets_agent_list_as_allowed_domains(): void
    {
        $tools = app(ToolTranslator::class)->toPrismTools($this->browserTool(), [], null, null, $this->agent(['good.example.com', '*.corp.io']));

        $tools[0]->handle(task: 'look', start_url: 'https://good.example.com/');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/run')
            && ($request->data()['allowed_domains'] ?? null) === ['good.example.com', '*.corp.io']);
    }

    public function test_tool_allowed_domains_are_narrowed_by_the_agent_list(): void
    {
        $tool = $this->browserTool(['good.example.com', 'other.example.com', '*.corp.io', '*.evil.io']);
        $tools = app(ToolTranslator::class)->toPrismTools($tool, [], null, null, $this->agent(['good.example.com', '*.corp.io']));

        $tools[0]->handle(task: 'look');

        Http::assertSent(fn ($request) => ($request->data()['allowed_domains'] ?? null) === ['good.example.com', '*.corp.io']);
    }

    public function test_no_overlap_or_empty_list_returns_an_error_without_a_request(): void
    {
        $tool = $this->browserTool(['other.example.com']);
        $tools = app(ToolTranslator::class)->toPrismTools($tool, [], null, null, $this->agent(['good.example.com']));
        $this->assertStringStartsWith('Error: blocked by egress policy', (string) $tools[0]->handle(task: 'look'));

        $tools = app(ToolTranslator::class)->toPrismTools($this->browserTool(), [], null, null, $this->agent([]));
        $this->assertStringStartsWith('Error: blocked by egress policy', (string) $tools[0]->handle(task: 'look'));

        Http::assertNothingSent();
    }

    public function test_browser_without_policy_is_unchanged(): void
    {
        $tools = app(ToolTranslator::class)->toPrismTools($this->browserTool(), [], null, null, $this->agent(null));

        $tools[0]->handle(task: 'look', start_url: 'https://anything.example.net/');

        Http::assertSent(fn ($request) => ! array_key_exists('allowed_domains', $request->data()));
    }
}
