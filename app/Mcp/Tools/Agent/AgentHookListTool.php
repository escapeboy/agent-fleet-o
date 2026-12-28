<?php

namespace App\Mcp\Tools\Agent;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentHook;
use App\Domain\Shared\Scopes\TeamScope;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
#[AssistantTool('read')]
class AgentHookListTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'agent_hook_list';

    protected string $description = 'List lifecycle hooks for an agent. Returns both agent-specific and team-wide (class-level) hooks.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'agent_id' => $schema->string()
                ->description('Agent UUID to list hooks for')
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
            'agent_id' => 'required|string|uuid',
        ]);

        if (! Agent::withoutGlobalScope(TeamScope::class)->where('team_id', $teamId)->whereKey($validated['agent_id'])->exists()) {
            return $this->notFoundError('agent');
        }

        $hooks = AgentHook::withoutGlobalScope(TeamScope::class)
            ->where('team_id', $teamId)
            ->where(function ($q) use ($validated) {
                $q->where('agent_id', $validated['agent_id'])
                    ->orWhereNull('agent_id');
            })
            ->orderBy('position')
            ->orderBy('priority')
            ->get()
            ->map(fn (AgentHook $h) => [
                'id' => $h->id,
                'name' => $h->name,
                'position' => $h->position->value,
                'type' => $h->type->value,
                'config' => $h->config,
                'priority' => $h->priority,
                'enabled' => $h->enabled,
                'scope' => $h->isClassLevel() ? 'team' : 'agent',
            ]);

        return Response::text(json_encode($hooks, JSON_PRETTY_PRINT));
    }
}
