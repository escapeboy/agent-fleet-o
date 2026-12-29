<?php

namespace App\Mcp\Tools\Crew;

use App\Domain\Crew\Actions\EnableCrewRunShareAction;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Models\CrewExecution;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('destructive')]
class CrewExecutionShareEnableTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'crew_execution_share_enable';

    protected string $description = 'Create a public read-only link to the report of a finished crew run. Anyone with the link can read the goal, task outputs, QA feedback and final result without signing in. The link expires, and creating a new one stops the old one.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'execution_id' => $schema->string()
                ->description('The finished crew execution UUID to share')
                ->required(),
            'expires_in_days' => $schema->integer()
                ->description('Days until the link expires, 1 to 90 (default 30)'),
            'show_costs' => $schema->boolean()
                ->description('Show credits spent on the public page (default false)'),
        ];
    }

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'execution_id' => 'required|string',
            'expires_in_days' => 'nullable|integer',
            'show_costs' => 'nullable|boolean',
        ]);

        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? auth()->user()?->current_team_id;
        if (! $teamId) {
            return $this->permissionDeniedError('No current team.');
        }

        $user = auth()->user();
        if (! $user) {
            return $this->permissionDeniedError('No authenticated user.');
        }

        $execution = CrewExecution::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->find($validated['execution_id']);

        if (! $execution) {
            return $this->notFoundError('crew execution');
        }

        try {
            $shared = app(EnableCrewRunShareAction::class)->execute(
                $execution,
                $user,
                (int) ($validated['expires_in_days'] ?? EnableCrewRunShareAction::DEFAULT_DAYS),
                (bool) ($validated['show_costs'] ?? false),
            );
        } catch (AuthorizationException $e) {
            return $this->permissionDeniedError($e->getMessage());
        } catch (InvalidCrewExecutionStateException $e) {
            return $this->failedPreconditionError($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return $this->invalidArgumentError($e->getMessage());
        }

        return Response::text(json_encode([
            'success' => true,
            'execution_id' => $shared->id,
            'url' => route('crews.share', $shared->getAttribute('share_token')),
            'expires_at' => $shared->getAttribute('share_expires_at')->toIso8601String(),
        ]));
    }
}
