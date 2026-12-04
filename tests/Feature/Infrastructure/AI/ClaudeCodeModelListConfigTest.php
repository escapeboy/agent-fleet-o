<?php

namespace Tests\Feature\Infrastructure\AI;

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
}
