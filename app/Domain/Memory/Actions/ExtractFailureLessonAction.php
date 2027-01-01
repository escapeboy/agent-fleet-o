<?php

namespace App\Domain\Memory\Actions;

use App\Domain\Agent\Models\Agent;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Memory\Enums\MemoryTier;
use App\Domain\Memory\Services\MemoryHelperModelResolver;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use Illuminate\Support\Facades\Log;

/**
 * Extracts a failure lesson from a failed Experiment using the configured
 * memory-extraction model (config('memory.extraction.model')).
 *
 * Stores the lesson as a Memory record with tier = MemoryTier::Failures so it
 * receives the curated retrieval boost and surfaces prominently in future executions
 * for the same agent.
 */
class ExtractFailureLessonAction
{
    private const SYSTEM_PROMPT = <<<'PROMPT'
You are a failure analyst. Analyze this failed experiment and extract a single, concise failure lesson.

The lesson must be:
- Actionable: describes what to do differently next time
- Durable: useful beyond this specific experiment
- Specific: names the root cause (e.g., tool timeout, missing context, ambiguous goal)

Return ONLY valid JSON (no markdown fences):
{
  "cue": "brief situational trigger — what pattern or condition caused the failure",
  "lesson": "concise lesson in one or two sentences",
  "evidence": "what in the execution output supports this lesson",
  "confidence": 0.85
}

Confidence: 0.0 = speculative, 1.0 = clearly demonstrated.
If the execution does not contain enough information to form a reliable lesson, return:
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
                Log::debug('ExtractFailureLessonAction: agent is not on a paid provider, skipping paid extraction', [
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
                purpose: 'memory.failure_lesson',
                temperature: 0.1,
            ));

            $jsonText = self::extractFirstJsonObject($response->content);
            $result = $jsonText !== null ? json_decode($jsonText, true) : null;

            if (! is_array($result)) {
                Log::warning('ExtractFailureLessonAction: invalid response', [
                    'experiment_id' => $experimentId,
                    'content' => substr($response->content, 0, 200),
                ]);

                return;
            }

            if (! empty($result['NO_ENTRY'])) {
                return;
            }

            if (empty($result['lesson'])) {
                Log::warning('ExtractFailureLessonAction: missing lesson field', [
                    'experiment_id' => $experimentId,
                ]);

                return;
            }

            $lesson = trim($result['lesson']);
            $confidence = (float) ($result['confidence'] ?? 0.5);
            $tags = [];
            $rootCause = trim($result['cue'] ?? '');

            if ($confidence < 0.3) {
                return;
            }

            $proposalWorkflow = (bool) config('memory.proposal_workflow.extractors_enabled', false);
            $taskType = $this->inferTaskType($experiment);

            $metadata = [
                'experiment_id' => $experimentId,
                'experiment_title' => $experiment->title,
                'final_status' => $experiment->status?->value,
                'root_cause' => $rootCause,
                'evidence' => trim($result['evidence'] ?? ''),
                'task_type' => $taskType,
                'extracted_at' => now()->toIso8601String(),
            ];

            if ($proposalWorkflow) {
                $metadata['target_tier'] = MemoryTier::Failures->value;
            }

            // When proposal_workflow is off (default), write directly to the
            // Failures tier so the curated (+0.10) retrieval boost applies
            // immediately. When on, the lesson routes through Proposed and the
            // heuristic auditor decides whether to promote.
            $this->storeMemory->execute(
                teamId: $teamId,
                agentId: $agentId,
                content: $lesson,
                sourceType: 'experiment',
                projectId: null,
                sourceId: $experimentId,
                metadata: $metadata,
                confidence: $confidence,
                tags: $tags,
                tier: $proposalWorkflow ? MemoryTier::Proposed : MemoryTier::Failures,
                proposedBy: 'system:failure_extractor',
                taskType: $taskType,
            );

            Log::info('ExtractFailureLessonAction: lesson stored', [
                'experiment_id' => $experimentId,
                'agent_id' => $agentId,
                'root_cause' => $rootCause,
            ]);
        } catch (\Throwable $e) {
            Log::warning('ExtractFailureLessonAction: extraction failed, continuing', [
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

    /**
     * Balanced-brace JSON scanner. Strips optional ```json / ``` fences first,
     * then returns the first complete JSON object from the text, or null if none
     * is found. Handles escape sequences inside strings so brace counting stays
     * correct even when the payload itself contains nested JSON.
     */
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

        $failedStages = $experiment->stages()
            ->whereNotNull('output_snapshot->error')
            ->orderByDesc('created_at')
            ->limit(3)
            ->get(['stage', 'output_snapshot']);

        if ($failedStages->isNotEmpty()) {
            $parts[] = "\n## Failed Stages";
            foreach ($failedStages as $stage) {
                $parts[] = 'Stage: '.$stage->stage->value;
                $error = $stage->output_snapshot['error'] ?? null;
                if (! empty($error)) {
                    $errorText = is_array($error)
                        ? json_encode($error, JSON_UNESCAPED_UNICODE)
                        : (string) $error;
                    $parts[] = '<stage_error>'.htmlspecialchars(substr($errorText, 0, 500), ENT_XML1).'</stage_error>';
                }
            }
        }

        return implode("\n", $parts);
    }
}
