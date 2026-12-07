<?php

namespace App\Http\Middleware;

use App\Domain\Agent\Models\Agent;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the agent behind a per-agent MCP endpoint (`/mcp/agents/{agent}`).
 *
 * The endpoint only exists for agents with `mcp_endpoint_enabled` on, and only
 * for callers in the agent's own team. Every other case (unknown id, another
 * team's agent, flag off, soft-deleted) is a plain 404, so the endpoint never
 * reveals whether an agent exists elsewhere.
 *
 * Must run after McpTeamBinding so `mcp.team_id` is already bound.
 */
class ResolveMcpAgentEndpoint
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->route('agent');

        if (! is_string($id) || ! Str::isUuid($id)) {
            abort(404);
        }

        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null)
            ?? $request->user()?->current_team_id;

        if (! $teamId) {
            abort(404);
        }

        $agent = Agent::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('mcp_endpoint_enabled', true)
            ->whereNull('deleted_at')
            ->find($id);

        if (! $agent instanceof Agent) {
            abort(404);
        }

        app()->instance('mcp.endpoint_agent', $agent);

        return $next($request);
    }
}
