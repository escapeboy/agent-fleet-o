<?php

namespace App\Domain\Experiment\Services;

use App\Domain\Experiment\Enums\StageType;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\ExperimentStage;
use App\Models\Artifact;
use App\Models\ArtifactVersion;
use Illuminate\Support\Str;

/**
 * The only place that decides what of a shared experiment may become public.
 */
class SharedExperimentPresenter
{
    private const EXCLUDED_TYPES = ['context_handoff', 'prompt_snapshot', 'screenshot'];

    private const MAX_ARTIFACTS = 50;

    private const TEXT_LIMIT = 20000;

    private const HTML_MAX_BYTES = 200 * 1024;

    private const IMAGE_MAX_BYTES = 2 * 1024 * 1024;

    /**
     * @param  array<string, mixed>  $config
     * @return array{summary: string|null, details: array<string, string|list<string>>}|null
     */
    public function stageResult(ExperimentStage $stage, array $config): ?array
    {
        // The stored JSON may also be a bare string.
        $snapshot = $stage->getAttribute('output_snapshot');

        if (! $config['show_outputs'] || empty($snapshot)) {
            return null;
        }

        $summary = is_array($snapshot) ? ($snapshot['summary'] ?? null) : $snapshot;
        $summary = is_string($summary) && $summary !== '' ? $summary : null;

        $details = [];
        if ($config['show_deliverables'] && is_array($snapshot)) {
            $keys = match ($stage->stage) {
                StageType::Planning => ['plan_summary'],
                StageType::Evaluating => ['reasoning', 'key_findings', 'recommendations'],
                default => [],
            };

            foreach ($keys as $key) {
                $value = $snapshot[$key] ?? null;

                if (is_string($value) && $value !== '') {
                    $details[$key] = $value;
                } elseif (is_array($value) && $value !== [] && array_is_list($value) && array_filter($value, 'is_string') === $value) {
                    $details[$key] = $value;
                }
            }
        }

        if ($summary === null && $details === []) {
            return null;
        }

        return ['summary' => $summary, 'details' => $details];
    }

    /**
     * @return list<array{name: string, category: string, content: string|null, note: string|null}>
     */
    public function deliverables(Experiment $experiment): array
    {
        $excluded = implode(', ', array_fill(0, count(self::EXCLUDED_TYPES), '?'));

        $artifacts = Artifact::withoutGlobalScopes()
            ->where('experiment_id', $experiment->id)
            ->whereRaw("LOWER(TRIM(type)) NOT IN ({$excluded})", self::EXCLUDED_TYPES)
            ->orderBy('created_at')
            ->limit(self::MAX_ARTIFACTS)
            ->get();

        return $artifacts->map(fn (Artifact $artifact) => $this->deliverable($artifact))->values()->all();
    }

    /**
     * @return array{name: string, category: string, content: string|null, note: string|null}
     */
    private function deliverable(Artifact $artifact): array
    {
        $metadata = (array) $artifact->getAttribute('metadata');

        // A built website's version content includes an admin URL: show the public address only.
        if (isset($metadata['website_id'])) {
            $url = $metadata['public_url'] ?? null;
            $isWebUrl = is_string($url) && preg_match('#^https?://#i', $url) === 1;

            return $this->entry($artifact, 'website', $isWebUrl ? $url : null);
        }

        $content = ArtifactVersion::withoutGlobalScopes()
            ->where('artifact_id', $artifact->id)
            ->orderByDesc('version')
            ->first()
            ?->getAttribute('content');

        if (! is_string($content)) {
            return $this->entry($artifact, 'text', null);
        }

        $category = ArtifactContentResolver::category($artifact->getAttribute('type'), $content);

        return match ($category) {
            'markdown' => $this->entry($artifact, $category, ArtifactContentResolver::renderAsHtml($content, self::TEXT_LIMIT)),
            'html' => strlen($content) > self::HTML_MAX_BYTES
                ? $this->entry($artifact, $category, null, 'This page is too large to preview.')
                : $this->entry($artifact, $category, $content),
            'image' => strlen($content) <= self::IMAGE_MAX_BYTES && preg_match('#^data:image/(png|jpeg|gif|webp);base64,[A-Za-z0-9+/\r\n]++={0,2}$#', $content) === 1
                ? $this->entry($artifact, $category, $content)
                : $this->entry($artifact, $category, null, 'This image cannot be previewed.'),
            default => $this->entry($artifact, $category, Str::limit($content, self::TEXT_LIMIT)),
        };
    }

    /**
     * @return array{name: string, category: string, content: string|null, note: string|null}
     */
    private function entry(Artifact $artifact, string $category, ?string $content, ?string $note = null): array
    {
        return [
            'name' => (string) $artifact->getAttribute('name'),
            'category' => $category,
            'content' => $content,
            'note' => $note,
        ];
    }
}
