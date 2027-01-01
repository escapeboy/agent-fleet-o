<?php

namespace App\Domain\Memory\Actions;

use App\Domain\Agent\Models\Agent;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Memory\Enums\MemoryCategory;
use App\Domain\Memory\Enums\MemoryTier;
use App\Domain\Memory\Services\MemoryHelperModelResolver;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use Illuminate\Support\Facades\Log;

/**
 * Extracts a reusable success pattern from a completed Experiment using the
 * configured memory-extraction model (config('memory.extraction.model')).
 *
 * Stores the pattern as a Memory record with tier = MemoryTier::Successes so it
 * receives the curated retrieval boost and surfaces prominently in future executions
 * for the same agent. Symmetric counterpart to ExtractFailureLessonAction.
 *
 * Inspired by PentaGI's "successful tools search" memory strategy.
 */
class ExtractSuccessPatternAction
{
    private const SYSTEM_PROMPT = <<<'PROMPT'
You are a success analyst. Analyze this completed experiment and extract a reusable success pattern.

The pattern must be:
- Actionable: describes what to do in similar situations
- Transferable: useful beyond this specific experiment
- Specific: names the key technique (e.g., tool name, approach, sequence used)

Return ONLY valid JSON (no markdown fences):
{
  "cue": "brief situational trigger — what pattern or condition enabled this success",
  "pattern": "concise success pattern in one or two sentences",
  "evidence": "what in the execution output supports this pattern",
  "confidence": 0.85
}

Confidence: 0.0 = marginal success, 1.0 = clearly effective.
If the execution does not contain enough information to form a reliable pattern, return:
{"NO_ENTRY": true}
PROMPT;

    public function __construct(
        private readonly AiGatewayInterface $gateway,
        private readonly StoreMemoryAction $storeMemory,
    ) {}

    public function execute(string $experimentId, string $teamId): void
    {
        if (! config('memory.enabled', true)) {
            return;
        }

        $experiment = Experiment::withoutGlobalScopes()
            ->where('id', $experimentId)
            ->where('team_id', $teamId)
            ->first();

        if (! $experiment) {
            return;
        }

        $agentId = $experiment->agent_id;
        if (! $agentId) {
            return;
        }

        try {
            // The model carries its own provider prefix ("anthropic/claude-haiku-4-5")
            // so the model name is never paired with a foreign default provider
            // (which 400s on gateways that don't expose Anthropic models). An
            // un-prefixed override falls back to the platform default provider.
            $configured = (string) config('memory.extraction.model', 'anthropic/claude-haiku-4-5');
            [$provider, $model] = str_contains($configured, '/')
                ? explode('/', $configured, 2)
                : [config('llm_pricing.default_provider', 'anthropic'), $configured];

            $agent = Agent::withoutGlobalScopes()->where('team_id', $teamId)->find($agentId);
            $team = Team::withoutGlobalScopes()->find($teamId);
            if (app(MemoryHelperModelResolver::class)->shouldSkipPaidExtraction($provider, $agent, $team)) {
                Log::debug('ExtractSuccessPatternAction: agent is not on a paid provider, skipping paid extraction', [
                    'experiment_id' => $experimentId,
                    'agent_id' => $agentId,
                ]);

                return;
            }

            $response = $this->gateway->complete(new AiRequestDTO(
                provider: $provider,
                model: $model,
                systemPrompt: self::SYSTEM_PROMPT,
                userPrompt: $this->buildPrompt($experiment),
                maxTokens: 256,
                teamId: $teamId,
                experimentId: $experimentId,
                purpose: 'memory.success_pattern',
                temperature: 0.1,
            ));

            $jsonText = self::extractFirstJsonObject($response->content);
            $result = $jsonText !== null ? json_decode($jsonText, true) : null;

            if (! is_array($result)) {
                Log::warning('ExtractSuccessPatternAction: invalid response', [
                    'experiment_id' => $experimentId,
                    'content' => substr($response->content, 0, 200),
                ]);

                return;
            }

            if (! empty($result['NO_ENTRY'])) {
                return;
            }

            if (empty($result['pattern'])) {
                Log::warning('ExtractSuccessPatternAction: missing pattern field', [
                    'experiment_id' => $experimentId,
                ]);

                return;
            }

            $pattern = trim($result['pattern']);
            $confidence = (float) ($result['confidence'] ?? 0.5);
            $tags = [];
            $keyTechnique = trim($result['cue'] ?? '');

            if ($confidence < 0.3) {
                return;
            }

            $proposalWorkflow = (bool) config('memory.proposal_workflow.extractors_enabled', false);
            $taskType = $this->inferTaskType($experiment);

            $metadata = [
                'experiment_id' => $experimentId,
                'experiment_title' => $experiment->title,
                'final_status' => $experiment->status?->value,
                'key_technique' => $keyTechnique,
                'evidence' => trim($result['evidence'] ?? ''),
                'task_type' => $taskType,
                'extracted_at' => now()->toIso8601String(),
            ];

            if ($proposalWorkflow) {
                $metadata['target_tier'] = MemoryTier::Successes->value;
            }

            $this->storeMemory->execute(
                teamId: $teamId,
                agentId: $agentId,
                content: $pattern,
                sourceType: 'experiment',
                projectId: null,
                sourceId: $experimentId,
                metadata: $metadata,
                confidence: $confidence,
                tags: $tags,
                tier: $proposalWorkflow ? MemoryTier::Proposed : MemoryTier::Successes,
                category: MemoryCategory::Behavior,
                proposedBy: 'system:success_extractor',
                taskType: $taskType,
            );

            Log::info('ExtractSuccessPatternAction: pattern stored', [
                'experiment_id' => $experimentId,
                'agent_id' => $agentId,
                'key_technique' => $keyTechnique,
            ]);
        } catch (\Throwable $e) {
            Log::warning('ExtractSuccessPatternAction: extraction failed, continuing', [
                'experiment_id' => $experimentId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Derive a reusable task_type for episodic recall. Prefers the experiment's
     * track (a stable taxonomy: growth/retention/debug/workflow/…); falls back
     * to null when the experiment has no track. Deterministic — no LLM call.
     */
    private function inferTaskType(Experiment $experiment): ?string
    {
        return $experiment->track?->value;
    }

    /** @see ExtractFailureLessonAction::extractFirstJsonObject() */
    private static function extractFirstJsonObject(string $text): ?string
    {
        $text = trim($text);
        if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/s', $text, $m) === 1) {
            $text = $m[1];
        }

        $start = strpos($text, '{');
        if ($start === false) {
            return null;
        }

        $depth = 0;
        $inString = false;
        $len = strlen($text);
        for ($i = $start; $i < $len; $i++) {
            $ch = $text[$i];
            if ($ch === '\\' && $inString && $i + 1 < $len) {
                $i++;

                continue;
            }
            if ($ch === '"') {
                $inString = ! $inString;

                continue;
            }
            if ($inString) {
                continue;
            }
            if ($ch === '{') {
                $depth++;
            } elseif ($ch === '}' && --$depth === 0) {
                return substr($text, $start, $i - $start + 1);
            }
        }

        return null;
    }

    private function buildPrompt(Experiment $experiment): string
    {
        // User-controlled fields are wrapped in XML-style delimiters to prevent prompt injection.
        $parts = [
            '## Experiment',
            '<experiment_title>'.htmlspecialchars((string) $experiment->title, ENT_XML1).'</experiment_title>',
        ];

        if (! empty($experiment->thesis)) {
            $parts[] = '<experiment_thesis>'.htmlspecialchars((string) $experiment->thesis, ENT_XML1).'</experiment_thesis>';
        }

        $parts[] = 'Final status: '.($experiment->status?->value ?? 'unknown');

        $completedStages = $experiment->stages()
            ->where('status', 'completed')
            ->orderByDesc('created_at')
            ->limit(3)
            ->get(['stage', 'output_snapshot']);

        if ($completedStages->isNotEmpty()) {
            $parts[] = "\n## Completed Stages";
            foreach ($completedStages as $stage) {
                $parts[] = "Stage: {$stage->stage}";
                if (! empty($stage->output_snapshot)) {
                    $outputText = is_array($stage->output_snapshot)
                        ? json_encode($stage->output_snapshot, JSON_UNESCAPED_UNICODE)
                        : (string) $stage->output_snapshot;
                    // Truncate after encoding to avoid splitting mid-entity.
                    $parts[] = '<stage_output>'.substr(htmlspecialchars($outputText, ENT_XML1), 0, 400).'</stage_output>';
                }
            }
        }

        return implode("\n", $parts);
    }
}
