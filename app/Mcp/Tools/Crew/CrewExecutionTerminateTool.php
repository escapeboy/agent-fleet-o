<?php

namespace App\Mcp\Tools\Crew;

use App\Domain\Crew\Actions\TerminateCrewExecutionAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('destructive')]
class CrewExecutionTerminateTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'crew_execution_terminate';

    protected string $description = 'Terminate a crew execution (planning, executing or paused). Termination is final: the run cannot be resumed. Calls already in flight finish and are charged. No new step starts, but a planning, QA or synthesis step already in progress can still make its remaining AI calls.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'execution_id' => $schema->string()
                ->description('The crew execution UUID to terminate')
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
        if ($user && Team::withoutGlobalScopes()->find($teamId)?->memberRole($user) === TeamRole::Viewer) {
            return $this->permissionDeniedError('Viewers cannot terminate crew executions.');
        }

        $execution = CrewExecution::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->find($validated['execution_id']);

        if (! $execution) {
            return $this->notFoundError('crew execution');
        }

        try {
            app(TerminateCrewExecutionAction::class)->execute($execution);
        } catch (InvalidCrewExecutionStateException $e) {
            return $this->failedPreconditionError($e->getMessage());
        }

        return Response::text(json_encode([
            'success' => true,
            'execution_id' => $execution->id,
            'status' => CrewExecutionStatus::Terminated->value,
            'note' => 'Execution terminated. Calls already in flight will finish and are charged.',
        ]));
    }
}
