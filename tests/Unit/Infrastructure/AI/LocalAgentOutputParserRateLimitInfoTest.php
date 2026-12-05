<?php

namespace Tests\Unit\Infrastructure\AI;

use App\Infrastructure\AI\Gateways\LocalAgentOutputParser;
use PHPUnit\Framework\TestCase;

class LocalAgentOutputParserRateLimitInfoTest extends TestCase
{
    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/../../../Fixtures/claude-code/'.$name);
    }

    public function test_warning_fixture_returns_five_hour_entry(): void
    {
        $this->assertSame([
            ['rate_limit_type' => 'five_hour', 'status' => 'allowed_warning', 'resets_at' => 1767225600, 'utilization' => null],
        ], LocalAgentOutputParser::rateLimitInfo($this->fixture('rate-limit-warning-success.jsonl')));
    }

    public function test_rejected_fixture_returns_rejected_entry(): void
    {
        $this->assertSame([
            ['rate_limit_type' => 'five_hour', 'status' => 'rejected', 'resets_at' => 1767225600, 'utilization' => null],
        ], LocalAgentOutputParser::rateLimitInfo($this->fixture('rate-limit-rejected.jsonl')));
    }

    public function test_keeps_last_event_per_limit_type_with_utilization(): void
    {
        $this->assertSame([
            ['rate_limit_type' => 'five_hour', 'status' => 'allowed_warning', 'resets_at' => 1767229200, 'utilization' => 0.81],
            ['rate_limit_type' => 'seven_day', 'status' => 'allowed', 'resets_at' => 1767744000, 'utilization' => 0.42],
        ], LocalAgentOutputParser::rateLimitInfo($this->fixture('rate-limit-usage-multi.jsonl')));
    }

    public function test_single_json_object_and_bad_values(): void
    {
        $json = (string) json_encode([
            'type' => 'rate_limit_event',
            'rate_limit_info' => ['status' => 5, 'resetsAt' => 'soon', 'rateLimitType' => 'seven_day_opus', 'utilization' => 1],
        ]);

        $this->assertSame([
            ['rate_limit_type' => 'seven_day_opus', 'status' => 'unknown', 'resets_at' => null, 'utilization' => 1.0],
        ], LocalAgentOutputParser::rateLimitInfo($json));
    }

    public function test_output_without_rate_limit_events_returns_empty_list(): void
    {
        $this->assertSame([], LocalAgentOutputParser::rateLimitInfo($this->fixture('success.json')));
        $this->assertSame([], LocalAgentOutputParser::rateLimitInfo(''));
        $this->assertSame([], LocalAgentOutputParser::rateLimitInfo('plain text'));
        $this->assertSame([], LocalAgentOutputParser::rateLimitInfo('{"type":"rate_limit_event","rate_limit_info":{"status":"allowed"}}'));
    }
}
