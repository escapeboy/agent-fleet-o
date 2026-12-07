<?php

namespace App\Mcp\Servers;

use App\Domain\Agent\Models\Agent;
use App\Mcp\Concerns\BootstrapsMcpAuth;
use App\Mcp\Concerns\SupportsDualProtocolFormat;
use App\Mcp\Tools\Agent\AgentEndpointRunTool;
use Laravel\Mcp\Server;

/**
 * Per-agent MCP endpoint served at `/mcp/agents/{agent}`.
 *
 * Exposes exactly one tool, `run_<agent-slug>`, for the agent that
 * ResolveMcpAgentEndpoint bound as `mcp.endpoint_agent`. Without that binding
 * the server lists no tools.
 */
class SingleAgentServer extends Server
{
    use BootstrapsMcpAuth;
    use SupportsDualProtocolFormat;

    protected string $name = 'FleetQ Agent';

    protected string $version = '1.0.0';

    protected string $instructions = 'This server exposes one FleetQ agent as a single tool.';

    /** @var array<string, array<string, bool>|string> */
    protected array $capabilities = [
        self::CAPABILITY_TOOLS => [
            'listChanged' => false,
        ],
    ];

    protected array $tools = [];

    protected function boot(): void
    {
        $this->bootDualProtocolFormat();
        $this->bootstrapMcpAuth();

        if (! app()->bound('mcp.endpoint_agent')) {
            return;
        }

        $agent = app('mcp.endpoint_agent');

        if (! $agent instanceof Agent) {
            return;
        }

        $this->tools = [app(AgentEndpointRunTool::class, ['agent' => $agent])];
        $this->instructions = "This server exposes one FleetQ agent, '{$agent->name}', as a single tool: "
            .AgentEndpointRunTool::toolNameFor($agent).'. Pass the task as "input"; the tool returns the agent\'s final output.';
    }
}
