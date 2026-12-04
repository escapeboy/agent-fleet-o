<?php

namespace Tests\Unit\Infrastructure\AI;

use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Infrastructure\AI\Gateways\LocalAgentOutputParser;
use PHPUnit\Framework\TestCase;

class LocalAgentOutputParserUsageTest extends TestCase
{
    private const PROMPT = 'Summarise the repository layout for me please.';

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/../../../Fixtures/claude-code/'.$name);
    }

    private function usageFor(string $agentKey, string $output): AiUsageDTO
    {
        $parsed = LocalAgentOutputParser::parseOutput($agentKey, $output);

        return LocalAgentOutputParser::usage($agentKey, $parsed['structured'], self::PROMPT, $parsed['content']);
    }

    private function assertEstimate(AiUsageDTO $usage, string $content): void
    {
        $this->assertSame(LocalAgentOutputParser::estimateTokens(self::PROMPT), $usage->promptTokens);
        $this->assertSame(LocalAgentOutputParser::estimateTokens($content), $usage->completionTokens);
        $this->assertSame(0, $usage->cachedInputTokens);
        $this->assertSame(0, $usage->cacheWriteInputTokens);
        $this->assertSame(0, $usage->costCredits);
    }

    public function test_claude_code_json_output_uses_real_usage(): void
    {
        $usage = $this->usageFor('claude-code', $this->fixture('usage-json.json'));

        $this->assertSame(123, $usage->promptTokens);
        $this->assertSame(456, $usage->completionTokens);
        $this->assertSame(7890, $usage->cachedInputTokens);
        $this->assertSame(321, $usage->cacheWriteInputTokens);
        $this->assertSame(0, $usage->costCredits);
    }

    public function test_claude_code_stream_json_result_event_uses_real_usage(): void
    {
        $usage = $this->usageFor('claude-code', $this->fixture('usage-stream.jsonl'));

        $this->assertSame(42, $usage->promptTokens);
        $this->assertSame(77, $usage->completionTokens);
        $this->assertSame(5000, $usage->cachedInputTokens);
        $this->assertSame(900, $usage->cacheWriteInputTokens);
        $this->assertSame(0, $usage->costCredits);
    }

    public function test_claude_code_vps_key_uses_real_usage(): void
    {
        $usage = $this->usageFor('claude-code-vps', $this->fixture('usage-json.json'));

        $this->assertSame(123, $usage->promptTokens);
        $this->assertSame(456, $usage->completionTokens);
        $this->assertSame(7890, $usage->cachedInputTokens);
        $this->assertSame(321, $usage->cacheWriteInputTokens);
    }

    public function test_missing_usage_falls_back_to_estimate(): void
    {
        $usage = $this->usageFor('claude-code', $this->fixture('usage-missing.json'));

        $this->assertEstimate($usage, 'No usage here');
    }

    public function test_malformed_token_counts_fall_back_to_estimate(): void
    {
        $outputs = [
            '{"type":"result","result":"x","usage":"lots"}',
            '{"type":"result","result":"x","usage":{"input_tokens":"12","output_tokens":3}}',
            '{"type":"result","result":"x","usage":{"input_tokens":12}}',
            '{"type":"result","result":"x","usage":{"input_tokens":-1,"output_tokens":3}}',
            '{"type":"result","result":"x","usage":{"input_tokens":1.5,"output_tokens":3}}',
        ];

        foreach ($outputs as $output) {
            $this->assertEstimate($this->usageFor('claude-code', $output), 'x');
        }
    }

    public function test_malformed_cache_counts_become_zero(): void
    {
        $usage = $this->usageFor(
            'claude-code',
            '{"type":"result","result":"x","usage":{"input_tokens":10,"output_tokens":20,"cache_read_input_tokens":-5,"cache_creation_input_tokens":"9"}}',
        );

        $this->assertSame(10, $usage->promptTokens);
        $this->assertSame(20, $usage->completionTokens);
        $this->assertSame(0, $usage->cachedInputTokens);
        $this->assertSame(0, $usage->cacheWriteInputTokens);
    }

    public function test_codex_keeps_the_estimate_even_with_usage(): void
    {
        $output = implode("\n", [
            '{"type":"item.completed","item":{"type":"agent_message","text":"codex answer"}}',
            '{"type":"turn.completed","usage":{"input_tokens":1000,"cached_input_tokens":800,"output_tokens":50}}',
        ]);

        $usage = $this->usageFor('codex', $output);

        $this->assertEstimate($usage, 'codex answer');
    }

    public function test_total_cost_usd_is_not_turned_into_credits(): void
    {
        $usage = $this->usageFor('claude-code', $this->fixture('usage-json.json'));

        $this->assertSame(0, $usage->costCredits);
        $this->assertNull($usage->accurateCostCredits);
    }
}
