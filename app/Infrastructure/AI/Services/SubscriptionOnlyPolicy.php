<?php

namespace App\Infrastructure\AI\Services;

use App\Domain\Shared\Services\TeamFeatures;

/**
 * A team's opt-in choice to use only subscription agents and local, self-hosted
 * or Bridge models, never a provider billed by API key.
 */
class SubscriptionOnlyPolicy
{
    /**
     * Unknown names and custom endpoints count as paid.
     */
    public function isPaidProvider(string $provider): bool
    {
        if ($provider === 'local') {
            return false;
        }

        return ! (config("llm_providers.{$provider}.local", false)
            || config("llm_providers.{$provider}.bridge", false)
            || config("llm_providers.{$provider}.http_local", false));
    }

    public function enabledFor(?string $teamId): bool
    {
        if ($teamId === null) {
            return false;
        }

        // A failed team lookup leaves the setting off (the error is reported).
        // TeamFeatures is scoped, so it is resolved on each call.
        return rescue(
            fn (): bool => app(TeamFeatures::class)->enabled('subscription_only_ai', $teamId),
            false,
        );
    }
}
