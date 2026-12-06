<?php

namespace App\Mcp\Tools\Crew;

use App\Domain\Crew\Actions\ExportCrewYamlAction;
use App\Domain\Crew\Models\Crew;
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
class CrewExportYamlTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'crew_export_yaml';

    protected string $description = 'Export a crew as a portable YAML document (apiVersion fleetq.io/v1, kind Crew): process type, iterations, quality threshold, settings, coordinator/QA and every internal member with role, tool allowlist, step/credit caps and model override. Agents are referenced by slug (or name when the slug is empty). External members are skipped and counted in skipped_external_members. Import the result with crew_import_yaml.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'crew_id' => $schema->string()
                ->description('The crew UUID')
                ->required(),
        ];
    }

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'crew_id' => 'required|string',
        ]);

        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? auth()->user()?->current_team_id;
        if (! $teamId) {
            return $this->permissionDeniedError('No current team.');
        }

        $crew = Crew::withoutGlobalScope(TeamScope::class)->where('team_id', $teamId)->find($validated['crew_id']);
        if (! $crew instanceof Crew) {
            return $this->notFoundError('crew');
        }

        $result = app(ExportCrewYamlAction::class)->execute($crew);

        return Response::text((string) json_encode([
            'yaml' => $result['yaml'],
            'skipped_external_members' => $result['skipped_external_members'],
        ]));
    }
}
