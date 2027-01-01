<?php

namespace App\Domain\Memory\Services;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Services\ProviderResolver;
use App\Infrastructure\AI\Services\SubscriptionOnlyPolicy;
use Illuminate\Support\Facades\Log;

/**
 * Picks the provider and model for small memory LLM calls (topic classification,
 * fact merging, conversation auto-save).
 */
class MemoryHelperModelResolver
{
    /**
     * Output cap for the helper calls. Reasoning models (e.g. gemini-2.5-flash) spend part of it
     * on thinking, so a cap sized for the answer alone returns empty or cut-off text. Kept under
     * the 1024 "standard" complexity threshold in config/ai_routing.php.
     */
    public const MAX_OUTPUT_TOKENS = 1000;

    /** Sources where the resolved model may be swapped for the cheap-tier one. */
    private const CHEAP_MODEL_SOURCES = ['agent', 'agent_budget_saver', 'team', 'platform', 'config'];

    /** Sources where someone chose the vendor, so it must not be rerouted. */
    private const EXPLICIT_SOURCES = ['agent', 'agent_budget_saver', 'team'];

    public function __construct(
        private readonly ProviderResolver $providers,
        private readonly SubscriptionOnlyPolicy $subscriptionOnly,
    ) {}

    /**
     * True when the extraction model is on a paid provider and the agent is not (or was not
     * found), so the call must not be made. Uses isPaidProvider rather than isLocalProvider: the latter
     * is false for bridge_llm and self-hosted HTTP providers, but the target here is a
     * fixed paid model, so their content would still leave.
     *
     * Resolution errors are not caught; the caller decides what to do with them.
     */
    public function shouldSkipPaidExtraction(string $targetProvider, ?Agent $agent, ?Team $team): bool
    {
        if (! $this->subscriptionOnly->isPaidProvider($targetProvider)) {
            return false;
        }

        // Without the agent its provider is unknown, and the team default would say nothing about it.
        if ($agent === null) {
            return true;
        }

        // Checked before resolution, which can reroute a local agent to a cloud provider in a queue job.
        $own = (string) $agent->provider;
        if ($own !== '' && ! $this->subscriptionOnly->isPaidProvider($own)) {
            return true;
        }

        $configured = $this->providers->resolveWithSource(agent: $agent, team: $team);
        if (! $this->subscriptionOnly->isPaidProvider($configured['provider'])) {
            return true;
        }

        $resolved = $this->providers->resolve(agent: $agent, team: $team);

        return ! $this->subscriptionOnly->isPaidProvider($resolved['provider']);
    }

    /**
     * @return array{provider: string, model: string}|null null means "make no LLM call"
     */
    public function resolve(?string $teamId, ?string $agentId = null): ?array
    {
        try {
            $team = null;
            if ($teamId !== null) {
                $team = Team::withoutGlobalScopes()->find($teamId);
                if ($team === null) {
                    return null;
                }
            }

            $agent = $agentId === null
                ? null
                : Agent::withoutGlobalScopes()->where('team_id', $teamId)->find($agentId);

            // The configured choice, before any availability rerouting.
            $configured = $this->providers->resolveWithSource(agent: $agent, team: $team);
            if ($this->isLocalProvider($configured['provider'])) {
                return null;
            }

            $resolved = $this->providers->resolve(agent: $agent, team: $team);
            if ($this->isLocalProvider($resolved['provider'])) {
                return null;
            }

            $source = $configured['source'];
            if (in_array($source, self::EXPLICIT_SOURCES, true) && $configured['provider'] !== $resolved['provider']) {
                return null;
            }

            $model = $resolved['model'];
            $allowed = (array) $team?->allowed_models;
            $cheap = config("experiments.model_tiers.cheap.{$resolved['provider']}");

            if (
                in_array($source, self::CHEAP_MODEL_SOURCES, true)
                && is_string($cheap)
                && ($allowed === [] || in_array($resolved['provider'].'/'.$cheap, $allowed, true))
            ) {
                $model = $cheap;
            }

            // Rerouting happens after ProviderResolver's allow-list check, so check the final pair.
            if ($allowed !== [] && ! in_array($resolved['provider'].'/'.$model, $allowed, true)) {
                return null;
            }

            return ['provider' => $resolved['provider'], 'model' => $model];
        } catch (\Throwable $e) {
            Log::debug('MemoryHelperModelResolver: resolution failed, skipping LLM call', [
                'team_id' => $teamId,
                'agent_id' => $agentId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * True for CLI agents (config llm_providers.{provider}.local), the generic 'local' alias
     * and the bridge agent. Self-hosted HTTP providers and bridge_llm are not local here.
     */
    public function isLocalProvider(?string $provider): bool
    {
        if ($provider === null || $provider === '') {
            return false;
        }

        return in_array($provider, ['local', 'bridge_agent'], true)
            || (bool) config("llm_providers.{$provider}.local");
    }
}
