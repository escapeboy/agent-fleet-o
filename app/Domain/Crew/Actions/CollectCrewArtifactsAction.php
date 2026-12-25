<?php

namespace App\Domain\Crew\Actions;

use App\Domain\Credential\Services\SecretRedactor;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Experiment\Services\ArtifactContentResolver;
use App\Models\Artifact;
use App\Models\ArtifactVersion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CollectCrewArtifactsAction
{
    private const MAX_CONTENT_BYTES = 1_000_000; // 1 MB

    /**
     * Convert completed CrewTaskExecution outputs into Artifact + ArtifactVersion records.
     *
     * Collecting again (after a task re-run) adds a version to an artifact whose content
     * changed and leaves the others alone. Artifacts and versions are never deleted.
     *
     * @return Collection<int, Artifact> the artifacts created or given a new version
     */
    public function execute(CrewExecution $execution): Collection
    {
        $existing = Artifact::withoutGlobalScopes()->where('crew_execution_id', $execution->id)->get();
        $byTaskId = $existing
            ->filter(fn (Artifact $a) => data_get($a->getAttribute('metadata'), 'task_execution_id') !== null)
            ->keyBy(fn (Artifact $a) => (string) data_get($a->getAttribute('metadata'), 'task_execution_id'));
        $synthesis = $existing->first(fn (Artifact $a) => data_get($a->getAttribute('metadata'), 'source') === 'crew_synthesis');

        $teamId = $execution->crew->team_id ?? $execution->team_id;
        $artifacts = collect();

        // Collect individual task artifacts
        $tasks = $execution->taskExecutions()
            ->where('status', CrewTaskStatus::Validated)
            ->whereNotNull('output')
            ->orderBy('sort_order')
            ->get();

        $labelCounts = [];

        foreach ($tasks as $task) {
            $content = $this->extractContent($task->output);

            if ($content === null || trim($content) === '') {
                continue;
            }

            if (mb_strlen($content) > self::MAX_CONTENT_BYTES) {
                $content = mb_substr($content, 0, self::MAX_CONTENT_BYTES)."\n\n[Content truncated — exceeded 1 MB limit]";
            }

            $type = $this->detectContentType($content);
            $baseLabel = $task->title ?: "Task {$task->sort_order}";

            $labelCounts[$baseLabel] = ($labelCounts[$baseLabel] ?? 0) + 1;
            $label = $labelCounts[$baseLabel] > 1
                ? "{$baseLabel} (Task {$task->sort_order})"
                : $baseLabel;

            $artifact = $this->upsertArtifact(
                existing: $byTaskId->get($task->id),
                teamId: $teamId,
                executionId: $execution->id,
                name: $label,
                type: $type,
                content: $content,
                metadata: [
                    'source' => 'crew_task',
                    'task_execution_id' => $task->id,
                    'agent_id' => $task->agent_id,
                    'sort_order' => $task->sort_order,
                    'qa_score' => $task->qa_score,
                ],
                versionMetadata: [
                    'duration_ms' => $task->duration_ms,
                    'cost_credits' => $task->cost_credits,
                ],
            );

            if ($artifact !== null) {
                $artifacts->push($artifact);
            }
        }

        // Collect the synthesized final output as a separate artifact
        if ($execution->final_output) {
            $finalContent = $this->extractContent($execution->final_output);

            if ($finalContent !== null && trim($finalContent) !== '') {
                if (mb_strlen($finalContent) > self::MAX_CONTENT_BYTES) {
                    $finalContent = mb_substr($finalContent, 0, self::MAX_CONTENT_BYTES)."\n\n[Content truncated — exceeded 1 MB limit]";
                }

                $artifact = $this->upsertArtifact(
                    existing: $synthesis,
                    teamId: $teamId,
                    executionId: $execution->id,
                    name: 'Final Synthesis',
                    type: $this->detectContentType($finalContent),
                    content: $finalContent,
                    metadata: [
                        'source' => 'crew_synthesis',
                        'quality_score' => $execution->quality_score,
                    ],
                    versionMetadata: [
                        'total_cost_credits' => $execution->total_cost_credits,
                        'duration_ms' => $execution->duration_ms,
                    ],
                );

                if ($artifact !== null) {
                    $artifacts->push($artifact);
                }
            }
        }

        Log::info('CollectCrewArtifacts: Collected artifacts from crew execution', [
            'crew_execution_id' => $execution->id,
            'artifacts_count' => $artifacts->count(),
            'tasks_processed' => $tasks->count(),
        ]);

        return $artifacts;
    }

    /**
     * Create the artifact, or add a version when its content changed.
     *
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $versionMetadata
     * @return Artifact|null null when the latest version already has this content
     */
    private function upsertArtifact(
        ?Artifact $existing,
        string $teamId,
        string $executionId,
        string $name,
        string $type,
        string $content,
        array $metadata,
        array $versionMetadata,
    ): ?Artifact {
        // One transaction, so current_version never points to a version that was not stored.
        return DB::transaction(function () use ($existing, $teamId, $executionId, $name, $type, $content, $metadata, $versionMetadata): ?Artifact {
            if ($existing === null) {
                $artifact = Artifact::withoutGlobalScopes()->create([
                    'team_id' => $teamId,
                    'crew_execution_id' => $executionId,
                    'type' => $type,
                    'name' => $name,
                    'current_version' => 1,
                    'metadata' => $metadata,
                ]);
                $version = 1;
            } else {
                // Two tasks finishing together can both collect; the lock keeps version numbers unique.
                $artifact = Artifact::withoutGlobalScopes()->whereKey($existing->id)->lockForUpdate()->firstOrFail();
                $latest = ArtifactVersion::withoutGlobalScopes()
                    ->where('artifact_id', $artifact->id)
                    ->orderByDesc('version')
                    ->first();

                if ($latest !== null && $latest->content === $this->asStored($content)) {
                    return null;
                }

                $version = (int) $latest?->version + 1;
                $artifact->update([
                    'type' => $type,
                    'current_version' => $version,
                    'metadata' => array_merge((array) $artifact->getAttribute('metadata'), $metadata),
                ]);
            }

            ArtifactVersion::withoutGlobalScopes()->create([
                'team_id' => $teamId,
                'artifact_id' => $artifact->id,
                'version' => $version,
                'content' => $content,
                'metadata' => $versionMetadata,
            ]);

            return $artifact;
        });
    }

    /**
     * The content as ArtifactVersion stores it: with secrets redacted when that is enabled,
     * or the failure marker when redaction fails (see RedactsSecretsBeforePersist).
     */
    private function asStored(string $content): string
    {
        if (! config('ai_safety.redact_before_persist')) {
            return $content;
        }

        try {
            return (string) app(SecretRedactor::class)->redactWithCounts($content)['value'];
        } catch (Throwable) {
            // The save below reports the same failure.
            return SecretRedactor::FAILED;
        }
    }

    private function extractContent(mixed $output): ?string
    {
        if (is_string($output)) {
            return $output;
        }

        if (! is_array($output)) {
            return null;
        }

        foreach (['result', 'content', 'text', 'body', 'output'] as $key) {
            if (isset($output[$key]) && is_string($output[$key]) && trim($output[$key]) !== '') {
                return $output[$key];
            }
        }

        if (! empty($output)) {
            return json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return null;
    }

    private function detectContentType(string $content): string
    {
        return ArtifactContentResolver::category('unknown', $content);
    }
}
