<?php

namespace Tests\Feature\Infrastructure\AI;

use App\Infrastructure\AI\Services\ClaudeCodeUsageMeter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ClaudeCodeUsageMeterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_record_then_for_agent_returns_windows_keyed_by_type(): void
    {
        $now = CarbonImmutable::parse('2026-01-01 00:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        $meter = app(ClaudeCodeUsageMeter::class);

        $meter->record('claude-code', [
            ['rate_limit_type' => 'five_hour', 'status' => 'allowed_warning', 'resets_at' => $now->addHours(2)->getTimestamp(), 'utilization' => 0.81],
            ['rate_limit_type' => 'seven_day', 'status' => 'allowed', 'resets_at' => $now->addDays(3)->getTimestamp(), 'utilization' => null],
        ], $now);

        $windows = $meter->forAgent('claude-code');

        $this->assertSame(['five_hour', 'seven_day'], array_keys($windows));
        $this->assertSame('allowed_warning', $windows['five_hour']['status']);
        $this->assertSame(0.81, $windows['five_hour']['utilization']);
        $this->assertSame($now->addHours(2)->getTimestamp(), $windows['five_hour']['resets_at']);
        $this->assertSame($now->toIso8601String(), $windows['five_hour']['observed_at']);
        $this->assertNull($windows['seven_day']['utilization']);
    }

    public function test_later_record_overwrites_one_type_and_keeps_the_other(): void
    {
        $now = CarbonImmutable::parse('2026-01-01 00:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        $meter = app(ClaudeCodeUsageMeter::class);

        $meter->record('claude-code', [
            ['rate_limit_type' => 'five_hour', 'status' => 'allowed', 'resets_at' => $now->addHours(4)->getTimestamp(), 'utilization' => 0.1],
            ['rate_limit_type' => 'seven_day', 'status' => 'allowed', 'resets_at' => $now->addDays(3)->getTimestamp(), 'utilization' => 0.42],
        ], $now);

        $later = $now->addMinutes(10);
        $meter->record('claude-code', [
            ['rate_limit_type' => 'five_hour', 'status' => 'rejected', 'resets_at' => $now->addHours(4)->getTimestamp(), 'utilization' => 1.0],
        ], $later);

        $windows = $meter->forAgent('claude-code');

        $this->assertSame('rejected', $windows['five_hour']['status']);
        $this->assertSame($later->toIso8601String(), $windows['five_hour']['observed_at']);
        $this->assertSame('allowed', $windows['seven_day']['status']);
        $this->assertSame(0.42, $windows['seven_day']['utilization']);
        $this->assertSame($now->toIso8601String(), $windows['seven_day']['observed_at']);
    }

    public function test_entry_past_its_reset_is_reported_as_reset(): void
    {
        $now = CarbonImmutable::parse('2026-01-01 00:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        $meter = app(ClaudeCodeUsageMeter::class);

        $meter->record('claude-code', [
            ['rate_limit_type' => 'five_hour', 'status' => 'rejected', 'resets_at' => $now->addHour()->getTimestamp(), 'utilization' => 0.99],
        ], $now);

        CarbonImmutable::setTestNow($now->addHours(2));

        $windows = $meter->forAgent('claude-code');

        $this->assertSame('reset', $windows['five_hour']['status']);
        $this->assertNull($windows['five_hour']['utilization']);
    }

    public function test_all_lists_every_recorded_agent_and_ignores_empty_records(): void
    {
        $now = CarbonImmutable::parse('2026-01-01 00:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        $meter = app(ClaudeCodeUsageMeter::class);

        $this->assertSame([], $meter->all());

        $meter->record('claude-code', [
            ['rate_limit_type' => 'five_hour', 'status' => 'allowed', 'resets_at' => null, 'utilization' => null],
        ], $now);
        $meter->record('claude-code-vps', [
            ['rate_limit_type' => 'seven_day', 'status' => 'allowed', 'resets_at' => null, 'utilization' => null],
        ], $now);
        $meter->record('claude-code-other', [], $now);

        $all = $meter->all();

        $this->assertSame(['claude-code', 'claude-code-vps'], array_keys($all));
        $this->assertSame('allowed', $all['claude-code']['five_hour']['status']);
        $this->assertSame([], $meter->forAgent('unknown-agent'));
    }
}
