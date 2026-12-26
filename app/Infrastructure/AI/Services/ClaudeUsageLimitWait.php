<?php

namespace App\Infrastructure\AI\Services;

use Carbon\CarbonImmutable;

/**
 * How long a job waits for a Claude Code usage limit to reset, and the
 * message shown while it waits. Used by crew tasks and playbook steps.
 */
final class ClaudeUsageLimitWait
{
    /** Seconds added to a usage limit's reset time before the job runs again. */
    public const RESET_BUFFER_SECONDS = 60;

    /** Wait used when the usage limit's reset time is unknown. */
    public const DEFAULT_WAIT_SECONDS = 900;

    public const MAX_WAIT_SECONDS = 8 * 24 * 3600;

    /** Usage limit waits before the job fails as before. */
    public const MAX_WAITS = 6;

    public static function delaySeconds(?CarbonImmutable $resetsAt): int
    {
        $delay = $resetsAt !== null
            ? $resetsAt->getTimestamp() - CarbonImmutable::now()->getTimestamp() + self::RESET_BUFFER_SECONDS
            : self::DEFAULT_WAIT_SECONDS;

        return (int) max(60, min(self::MAX_WAIT_SECONDS, $delay));
    }

    public static function message(CarbonImmutable $runAt): string
    {
        $runAt = $runAt->utc();

        return 'Waiting for Claude Code usage limit reset until '.$runAt->format('H:i').' UTC ('.$runAt->format('Y-m-d').')';
    }
}
