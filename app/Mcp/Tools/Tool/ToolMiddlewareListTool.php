<?php

namespace App\Mcp\Tools\Tool;

use App\Domain\Shared\Scopes\TeamScope;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Models\ToolMiddlewareConfig;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool as McpTool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
#[AssistantTool('read')]
class ToolMiddlewareListTool extends McpTool
{
    use HasStructuredErrors;

    protected string $name = 'tool_middleware_list';

    protected string $description = 'List middleware configurations for a tool. Shows both built-in (always active) and custom middleware.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'tool_id' => $schema->string()
                ->description('Tool UUID')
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
            'tool_id' => 'required|string|uuid',
        ]);

        // Platform tools (no team) stay readable by every team.
        $tool = Tool::withoutGlobalScope(TeamScope::class)
            ->where(function ($q) use ($teamId) {
                $q->where('team_id', $teamId)
                    ->orWhereNull('team_id');
            })
            ->find($validated['tool_id']);
        if (! $tool instanceof Tool) {
            return $this->notFoundError('tool');
        }

        $configs = ToolMiddlewareConfig::where('tool_id', $tool->id)
            ->orderBy('priority')
            ->get()
            ->map(fn (ToolMiddlewareConfig $c) => [
                'id' => $c->id,
                'label' => $c->label,
                'middleware_class' => $c->middleware_class,
                'config' => $c->config,
                'priority' => $c->priority,
                'enabled' => $c->enabled,
            ]);

        $builtIn = [
            ['label' => 'Rate Limit', 'class' => 'ToolRateLimit', 'always_active' => true],
            ['label' => 'Input Validation', 'class' => 'ToolInputValidation', 'always_active' => true],
            ['label' => 'Audit Log', 'class' => 'ToolAuditLog', 'always_active' => true],
        ];

        return Response::text(json_encode([
            'built_in' => $builtIn,
            'custom' => $configs,
        ], JSON_PRETTY_PRINT));
    }
}
