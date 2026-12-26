<?php

namespace Tests\Unit\Infrastructure\AI;

use App\Infrastructure\AI\Services\ClaudeUsageLimitWait;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class ClaudeUsageLimitWaitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-01-10 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_delay_is_reset_time_plus_buffer(): void
    {
        $this->assertSame(
            2 * 3600 + ClaudeUsageLimitWait::RESET_BUFFER_SECONDS,
            ClaudeUsageLimitWait::delaySeconds(CarbonImmutable::now()->addHours(2)),
        );
    }

    public function test_unknown_reset_time_uses_default_wait(): void
    {
        $this->assertSame(ClaudeUsageLimitWait::DEFAULT_WAIT_SECONDS, ClaudeUsageLimitWait::delaySeconds(null));
    }

    public function test_delay_is_at_least_a_minute_and_capped(): void
    {
        $this->assertSame(60, ClaudeUsageLimitWait::delaySeconds(CarbonImmutable::now()->subHour()));
        $this->assertSame(
            ClaudeUsageLimitWait::MAX_WAIT_SECONDS,
            ClaudeUsageLimitWait::delaySeconds(CarbonImmutable::now()->addDays(9)),
        );
    }

    public function test_message_shows_utc_time_and_date(): void
    {
        $runAt = CarbonImmutable::parse('2026-01-11 01:30:00', 'Europe/Sofia');

        $this->assertSame(
            'Waiting for Claude Code usage limit reset until 23:30 UTC (2026-01-10)',
            ClaudeUsageLimitWait::message($runAt),
        );
    }
}
