<?php

namespace App\Domain\Crew\Actions;

use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Support\CrewYamlSerializer;
use App\Domain\Shared\Scopes\TeamScope;

class ExportCrewYamlAction
{
    public function __construct(private readonly CrewYamlSerializer $serializer) {}

    /**
     * @return array{yaml: string, skipped_external_members: int}
     */
    public function execute(Crew $crew): array
    {
        // The agents are the crew's own references; drop the session-based
        // team scope so MCP callers whose current team differs still resolve them.
        $unscoped = fn ($query) => $query->withoutGlobalScope(TeamScope::class);

        $crew->load([
            'members.agent' => $unscoped,
            'coordinator' => $unscoped,
            'qaAgent' => $unscoped,
        ]);

        return $this->serializer->serialize($crew);
    }
}
