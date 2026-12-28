<?php

namespace App\Mcp\Tools\Tool;

use App\Domain\Shared\Scopes\TeamScope;
use App\Domain\Tool\Contracts\ToolExecutionMiddlewareInterface;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Models\ToolMiddlewareConfig;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool as McpTool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
class ToolMiddlewareConfigTool extends McpTool
{
    use HasStructuredErrors;

    protected string $name = 'tool_middleware_config';

    protected string $description = 'Add or update stored middleware settings for a tool owned by the team. The class must implement the tool execution middleware interface.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'tool_id' => $schema->string()
                ->description('Tool UUID')
                ->required(),
            'middleware_class' => $schema->string()
                ->description('Fully qualified class name of the middleware')
                ->required(),
            'label' => $schema->string()
                ->description('Display label for this middleware')
                ->required(),
            'config' => $schema->object()
                ->description('Middleware-specific configuration (empty on create, kept on update when omitted)'),
            'priority' => $schema->number()
                ->description('Execution priority, lower runs first (100 on create, kept on update when omitted)'),
            'enabled' => $schema->boolean()
                ->description('Whether middleware is active (true on create, kept on update when omitted)'),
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
            'middleware_class' => ['required', 'string', 'max:255', 'regex:/^\\\\?[A-Za-z_]\w*(\\\\[A-Za-z_]\w*)*\z/'],
            'label' => 'required|string|max:255',
            'config' => ['nullable', 'array', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_array($value) && $value !== [] && array_is_list($value)) {
                    $fail('The config must be an object, not a list.');
                }
            }],
            'priority' => 'nullable|integer|min:0|max:999',
            'enabled' => 'nullable|boolean',
        ]);

        $tool = Tool::withoutGlobalScope(TeamScope::class)->where('team_id', $teamId)->find($validated['tool_id']);
        if (! $tool instanceof Tool) {
            return $this->notFoundError('tool');
        }

        $class = ltrim($validated['middleware_class'], '\\');
        if (! class_exists($class) || ! is_a($class, ToolExecutionMiddlewareInterface::class, true)) {
            return $this->invalidArgumentError('middleware_class must be an existing class that implements the tool execution middleware interface.');
        }

        $config = ToolMiddlewareConfig::firstOrNew([
            'tool_id' => $tool->id,
            'middleware_class' => $class,
        ]);

        if (! $config->exists) {
            $config->fill(['config' => [], 'priority' => 100, 'enabled' => true]);
        }

        // Only values that were sent replace the defaults or the saved ones.
        $config->fill(array_filter(
            [
                'config' => $validated['config'] ?? null,
                'priority' => isset($validated['priority']) ? (int) $validated['priority'] : null,
                'enabled' => isset($validated['enabled']) ? (bool) $validated['enabled'] : null,
            ],
            fn (mixed $value): bool => $value !== null,
        ));
        $config->label = $validated['label'];
        $config->save();

        return Response::text("Middleware '{$config->label}' configured for tool '{$tool->name}' (ID: {$config->id})");
    }
}
