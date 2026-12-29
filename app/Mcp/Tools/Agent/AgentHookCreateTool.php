<?php

namespace App\Mcp\Tools\Agent;

use App\Domain\Agent\Enums\AgentHookPosition;
use App\Domain\Agent\Enums\AgentHookType;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentHook;
use App\Domain\Shared\Scopes\TeamScope;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
class AgentHookCreateTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'agent_hook_create';

    protected string $description = 'Create a lifecycle hook on an agent. Hooks run at specific execution points (pre_execute, post_execute, pre_reasoning, post_reasoning, on_tool_call, on_error). Set agent_id to null for team-wide hooks.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()
                ->description('Hook display name')
                ->required(),
            'agent_id' => $schema->string()
                ->description('Agent UUID. Omit it to make the hook team-wide, applying to all agents'),
            'position' => $schema->string()
                ->description('Lifecycle position: pre_execute, post_execute, pre_reasoning, post_reasoning, on_tool_call, on_error')
                ->enum(array_map(fn ($c) => $c->value, AgentHookPosition::cases()))
                ->required(),
            'type' => $schema->string()
                ->description('Hook type: prompt_injection, output_transform, guardrail, notification, context_enrichment')
                ->enum(array_map(fn ($c) => $c->value, AgentHookType::cases()))
                ->required(),
            'config' => $schema->object()
                ->description('Type-specific config. prompt_injection: {text, target}. output_transform: {transform, prefix/suffix/search/replace}. guardrail: {rules: [{field, operator, value, message}]} and, for on_tool_call guardrails, input-conditioned argument predicates {arg_predicates: [{arg, op (gt/gte/lt/lte/eq/neq/contains/matches), value, transform? (length/lower/upper/abs/int/float), action? (block|require_approval), reason?, tool?}]} (requires agent.tool_governance.argument_predicates). notification: {channel, message}. context_enrichment: {source, target, content}.')
                ->required(),
            'priority' => $schema->number()
                ->description('Execution priority (lower = runs first, default 100)')
                ->default(100),
        ];
    }

    public function handle(Request $request): Response
    {
        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? auth()->user()?->current_team_id;
        if (! $teamId) {
            return $this->permissionDeniedError('No current team.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'agent_id' => 'nullable|string|uuid',
            'position' => ['required', Rule::enum(AgentHookPosition::class)],
            'type' => ['required', Rule::enum(AgentHookType::class)],
            'config' => ['present', 'array', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_array($value) && $value !== [] && array_is_list($value)) {
                    $fail('The config must be an object, not a list.');
                }
            }],
            'priority' => 'nullable|integer|min:0|max:999',
        ]);

        $agentId = trim((string) ($validated['agent_id'] ?? '')) ?: null;
        if ($agentId !== null && ! Agent::withoutGlobalScope(TeamScope::class)->where('team_id', $teamId)->whereKey($agentId)->exists()) {
            return $this->notFoundError('agent');
        }

        $hook = AgentHook::create([
            'team_id' => $teamId,
            'agent_id' => $agentId,
            'name' => $validated['name'],
            'position' => $validated['position'],
            'type' => $validated['type'],
            'config' => $validated['config'],
            'priority' => (int) ($validated['priority'] ?? 100),
            'enabled' => true,
        ]);

        return Response::text("Hook '{$hook->name}' created (ID: {$hook->id})");
    }
}
