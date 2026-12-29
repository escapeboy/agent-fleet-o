<?php

namespace App\Mcp\Tools\Project;

use App\Domain\Project\Actions\TriggerProjectRunAction;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Models\Project;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class ProjectTriggerRunTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'project_trigger_run';

    protected string $description = 'Trigger a new run for a project. A project with a crew and no workflow runs that crew; otherwise an experiment is created and its pipeline started.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->string()
                ->description('The project UUID')
                ->required(),
        ];
    }

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'project_id' => 'required|string',
        ]);

        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? auth()->user()?->current_team_id;
        if (! $teamId) {
            return $this->permissionDeniedError('No current team.');
        }
        $project = Project::withoutGlobalScopes()->where('team_id', $teamId)->find($validated['project_id']);

        if (! $project) {
            return $this->notFoundError('project');
        }

        try {
            $run = app(TriggerProjectRunAction::class)->execute($project, 'mcp');

            return Response::text(json_encode([
                'success' => $run->getAttribute('status') !== ProjectRunStatus::Failed,
                'run_id' => $run->id,
                'status' => $run->status->value,
                'crew_execution_id' => $run->crew_execution_id,
                'error_message' => $run->error_message,
            ]));
        } catch (\Throwable $e) {
            throw $e;
        }
    }
}
