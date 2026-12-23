<?php

namespace App\Mcp\Tools\Agent;

use App\Domain\Agent\Actions\CloneAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
class AgentCloneTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'agent_clone';

    protected string $description = 'Clone an existing agent with a new name. Copies its configuration, tools (with approval and permission settings), skills, toolsets, knowledge bases, agent-specific hooks and active policy. The copy is created disabled with fresh runtime state; its heartbeat, chat protocol and MCP endpoint are off.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'agent_id' => $schema->string()->description('The agent ID to clone.')->required(),
            'name' => $schema->string()->description('New name for the cloned agent.')->required(),
        ];
    }

    public function handle(Request $request): Response
    {
        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? auth()->user()?->current_team_id;
        if (! $teamId) {
            return $this->permissionDeniedError('No current team.');
        }

        $validated = $request->validate([
            'agent_id' => 'required|string',
            'name' => 'required|string|max:255',
        ]);

        $agent = Agent::withoutGlobalScopes()->where('team_id', $teamId)->find($validated['agent_id']);
        if (! $agent) {
            return $this->notFoundError('agent');
        }

        $clone = app(CloneAgentAction::class)->execute($agent, $validated['name'], auth()->id());

        return Response::text(json_encode([
            'success' => true,
            'id' => $clone->id,
            'name' => $clone->name,
            'status' => $clone->status->value,
            'cloned_from' => $agent->id,
        ]));
    }
}
