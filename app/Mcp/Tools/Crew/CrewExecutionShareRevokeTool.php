<?php

namespace App\Mcp\Tools\Crew;

use App\Domain\Crew\Actions\RevokeCrewRunShareAction;
use App\Domain\Crew\Models\CrewExecution;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
class CrewExecutionShareRevokeTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'crew_execution_share_revoke';

    protected string $description = 'Turn off the public link to a crew run report. Safe to repeat.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'execution_id' => $schema->string()
                ->description('The crew execution UUID whose public link to revoke')
                ->required(),
        ];
    }

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'execution_id' => 'required|string',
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
            app(RevokeCrewRunShareAction::class)->execute($execution, $user);
        } catch (AuthorizationException $e) {
            return $this->permissionDeniedError($e->getMessage());
        }

        return Response::text(json_encode([
            'success' => true,
            'execution_id' => $execution->id,
        ]));
    }
}
