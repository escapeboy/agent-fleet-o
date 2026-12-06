<?php

namespace App\Mcp\Tools\Crew;

use App\Domain\Crew\Actions\ImportCrewYamlAction;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Support\CrewYamlSerializer;
use App\Domain\Shared\Models\Team;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
class CrewImportYamlTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'crew_import_yaml';

    protected string $description = 'Import a crew YAML document (as produced by crew_export_yaml) into the current team as a new draft crew. Agents are matched by slug, then by name, within the current team only; agent slugs are not unique per team, so the oldest matching agent is used. If any agent is missing nothing is created and the missing refs are returned as unresolved_agents. Crew settings are copied as-is.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'yaml_content' => $schema->string()
                ->required()
                ->description('Full crew YAML document (max 64 KB).'),
            'name_override' => $schema->string()
                ->description('Optional name to use instead of metadata.name.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'yaml_content' => 'required|string|max:'.CrewYamlSerializer::MAX_BYTES,
            'name_override' => 'nullable|string|max:255',
        ]);

        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? auth()->user()?->current_team_id;
        if (! $teamId) {
            return $this->permissionDeniedError('No current team.');
        }

        $userId = auth()->id() ?? Team::ownerIdFor((string) $teamId);
        if (! $userId) {
            return $this->permissionDeniedError('No user could be resolved for the current team.');
        }

        try {
            $result = app(ImportCrewYamlAction::class)->execute(
                yaml: $validated['yaml_content'],
                teamId: (string) $teamId,
                userId: (string) $userId,
                nameOverride: $validated['name_override'] ?? null,
            );
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $message = (string) ($errors['yamlImport'][0] ?? $e->getMessage());

            return $this->invalidArgumentError($message);
        }

        $crew = $result['crew'];
        if ($crew === null) {
            return Response::error((string) json_encode([
                'error' => 'unresolved_agents',
                'message' => 'These agents were not found in the current team: '.implode(', ', $result['unresolved_agents']),
                'unresolved_agents' => $result['unresolved_agents'],
            ]));
        }

        $status = $crew->getAttribute('status');

        return Response::text((string) json_encode([
            'crew_id' => $crew->id,
            'name' => $crew->name,
            'status' => $status instanceof CrewStatus ? $status->value : (string) $status,
        ]));
    }
}
