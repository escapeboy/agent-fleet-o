<?php

namespace App\Mcp\Tools\Agent;

use App\Domain\Agent\Models\AgentHook;
use App\Domain\Shared\Scopes\TeamScope;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
class AgentHookToggleTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'agent_hook_toggle';

    protected string $description = 'Enable or disable an agent lifecycle hook.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'hook_id' => $schema->string()
                ->description('Hook UUID')
                ->required(),
            'enabled' => $schema->boolean()
                ->description('Set to true to enable, false to disable')
                ->required(),
        ];
    }

    public function handle(Request $request): Response
    {
        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? auth()->user()?->current_team_id;
        if (! $teamId) {
            return $this->permissionDeniedError('No current team.');
        }

        $validated = $request->validate([
            'hook_id' => 'required|string|uuid',
            'enabled' => 'required|boolean',
        ]);

        $hook = AgentHook::withoutGlobalScope(TeamScope::class)->where('team_id', $teamId)->find($validated['hook_id']);
        if (! $hook instanceof AgentHook) {
            return $this->notFoundError('hook');
        }

        $hook->update(['enabled' => (bool) $validated['enabled']]);

        $state = $hook->enabled ? 'enabled' : 'disabled';

        return Response::text("Hook '{$hook->name}' {$state}");
    }
}
