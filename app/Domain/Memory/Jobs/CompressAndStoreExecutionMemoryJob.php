<?php

namespace App\Domain\Memory\Jobs;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Memory\Actions\RetrieveRelevantMemoriesAction;
use App\Domain\Memory\Actions\StoreMemoryAction;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\Services\ProviderResolver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CompressAndStoreExecutionMemoryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    /** Max length of raw (uncompressed) output stored as memory. */
    public const MAX_RAW_MEMORY_CHARS = 4000;

    public function __construct(
        public readonly string $executionId,
    ) {
        // No Horizon supervisor consumes a 'memory' queue — route to ai-calls (job makes LLM calls).
        $this->onQueue('ai-calls');
    }

    public function handle(
        AiGatewayInterface $gateway,
        StoreMemoryAction $storeMemory,
        RetrieveRelevantMemoriesAction $retrieveMemories,
        ProviderResolver $resolver,
    ): void {
        $execution = AgentExecution::withoutGlobalScopes()->find($this->executionId);

        if (! $execution) {
            return;
        }

        if ($execution->status !== 'completed') {
            return;
        }

        $output = $execution->output;
        if (empty($output)) {
            return;
        }

        $rawContent = is_string($output) ? $output : json_encode($output);

        $team = $execution->team_id ? Team::withoutGlobalScopes()->find($execution->team_id) : null;
        $agent = $execution->agent_id ? Agent::withoutGlobalScopes()->find($execution->agent_id) : null;

        $compressed = null;

        // Local CLI / bridge agents must not summarise through the platform key:
        // check the agent's own provider first, since the resolver may reroute it to a cloud provider.
        if (! $this->isLocalProvider($agent?->provider)) {
            try {
                // Inside the try: resolving with the agent can throw (e.g. DataClassificationException
                // for confidential agents without a local provider); fall back to raw output then.
                $resolved = $resolver->resolve(agent: $agent, team: $team);

                if (! $this->isLocalProvider($resolved['provider'])) {
                    $response = $gateway->complete(new AiRequestDTO(
                        provider: $resolved['provider'],
                        model: $resolved['model'],
                        systemPrompt: 'You are a memory compression assistant. Respond only with the compressed summary, no preamble.',
                        userPrompt: "Summarize the key facts, decisions, and outcomes from this agent execution in 3-5 sentences for future memory retrieval.\n\n".$rawContent,
                        maxTokens: 512,
                        teamId: $execution->team_id,
                        userId: Team::ownerIdFor($execution->team_id),
                        agentId: $execution->agent_id,
                        purpose: 'memory.compress',
                    ));

                    $compressed = trim($response->content);
                }
            } catch (\Throwable $e) {
                Log::warning('CompressAndStoreExecutionMemoryJob: compression failed, using raw output', [
                    'execution_id' => $this->executionId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $wasCompressed = $compressed !== null;
        $compressed ??= mb_substr($rawContent, 0, self::MAX_RAW_MEMORY_CHARS);

        if (empty($compressed)) {
            return;
        }

        // Semantic dedup: skip if a nearly identical memory already exists (threshold 0.92)
        try {
            $existing = $retrieveMemories->execute(
                agentId: $execution->agent_id,
                query: $compressed,
                topK: 1,
                threshold: 0.92,
                teamId: $execution->team_id,
            );

            if (! empty($existing)) {
                Log::debug('CompressAndStoreExecutionMemoryJob: skipping duplicate', [
                    'execution_id' => $this->executionId,
                ]);

                return;
            }
        } catch (\Throwable $e) {
            // pgvector unavailable in test env — proceed with store
        }

        $storeMemory->execute(
            teamId: $execution->team_id,
            agentId: $execution->agent_id,
            content: $compressed,
            sourceType: 'execution',
            sourceId: $execution->id,
            metadata: [
                'auto_captured' => true,
                'compressed' => $wasCompressed,
                'execution_id' => $execution->id,
            ],
        );
    }

    /**
     * True for CLI agents (config llm_providers.{provider}.local), the generic 'local' alias
     * and the bridge agent.
     * Self-hosted HTTP providers (http_local) are not local here: they summarise with their own endpoint.
     */
    private function isLocalProvider(?string $provider): bool
    {
        if ($provider === null || $provider === '') {
            return false;
        }

        return in_array($provider, ['local', 'bridge_agent'], true)
            || (bool) config("llm_providers.{$provider}.local");
    }
}
