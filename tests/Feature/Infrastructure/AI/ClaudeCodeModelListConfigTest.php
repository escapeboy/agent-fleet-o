<?php

namespace Tests\Feature\Infrastructure\AI;

use App\Infrastructure\AI\Services\ProviderResolver;
use Tests\TestCase;

/**
 * Claude Code agents can use the CLI's stable model names next to the dated IDs.
 */
class ClaudeCodeModelListConfigTest extends TestCase
{
    public function test_claude_code_model_lists_offer_stable_names_and_keep_dated_ids(): void
    {
        foreach (['claude-code', 'claude-code-vps'] as $provider) {
            $models = config("llm_providers.{$provider}.models");
            $this->assertIsArray($models, $provider);

            foreach (['sonnet', 'opus', 'haiku', 'claude-sonnet-4-5', 'claude-opus-4-6', 'claude-haiku-4-5'] as $key) {
                $this->assertArrayHasKey($key, $models, "{$provider} misses {$key}");
            }
        }
    }

    public function test_claude_code_model_lists_offer_claude_5_models(): void
    {
        foreach (['claude-code', 'claude-code-vps'] as $provider) {
            $models = config("llm_providers.{$provider}.models");
            $this->assertIsArray($models, $provider);

            foreach (['claude-sonnet-5-5', 'claude-haiku-5-5', 'claude-opus-5-5'] as $key) {
                $this->assertArrayHasKey($key, $models, "{$provider} misses {$key}");
                $this->assertSame(0, $models[$key]['input_cost'], "{$provider} {$key} input_cost");
                $this->assertSame(0, $models[$key]['output_cost'], "{$provider} {$key} output_cost");
            }
        }
    }

    public function test_provider_resolver_lists_claude_5_models_for_claude_code_providers(): void
    {
        $resolver = app(ProviderResolver::class);

        foreach (['claude-code-vps', 'claude-code'] as $provider) {
            $models = $resolver->modelsForProvider($provider);

            $this->assertArrayHasKey('claude-haiku-5-5', $models, "{$provider} misses claude-haiku-5-5");
            $this->assertArrayHasKey('claude-sonnet-5-5', $models, "{$provider} misses claude-sonnet-5-5");
            $this->assertArrayHasKey('claude-opus-5-5', $models, "{$provider} misses claude-opus-5-5");
            $this->assertArrayHasKey('claude-haiku-4-5', $models, "{$provider} misses claude-haiku-4-5");
        }
    }
}
