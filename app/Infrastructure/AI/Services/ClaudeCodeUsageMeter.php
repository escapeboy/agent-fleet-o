<?php

namespace App\Infrastructure\AI\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps the last Claude Code rate_limit_event status per local agent key and
 * per limit window (five_hour, seven_day, ...) in the cache only, so operators
 * can see how close an account is to its limit and when it resets. The data
 * is lost when the cache is flushed.
 */
class ClaudeCodeUsageMeter
{
    public const CACHE_PREFIX = 'local_agent_usage:';

    public const INDEX_KEY = 'local_agent_usage:index';

    public const TTL_SECONDS = 8 * 24 * 3600;

    /**
     * Merge the given windows into the cached entry of $agentKey, keyed by
     * rate_limit_type, and stamp each with observed_at.
     *
     * @param  list<array{rate_limit_type: string, status: string, resets_at: ?int, utilization: ?float}>  $windows
     */
    public function record(string $agentKey, array $windows, ?CarbonImmutable $now = null): void
    {
        if ($windows === []) {
            return;
        }

        $observedAt = ($now ?? CarbonImmutable::now())->toIso8601String();
        $stored = $this->stored($agentKey);

        foreach ($windows as $window) {
            $stored[$window['rate_limit_type']] = [
                'rate_limit_type' => $window['rate_limit_type'],
                'status' => $window['status'],
                'resets_at' => $window['resets_at'],
                'utilization' => $window['utilization'],
                'observed_at' => $observedAt,
            ];
        }

        Cache::put(self::CACHE_PREFIX.$agentKey, $stored, self::TTL_SECONDS);

        $index = Cache::get(self::INDEX_KEY, []);
        $index = is_array($index) ? $index : [];
        if (! in_array($agentKey, $index, true)) {
            $index[] = $agentKey;
        }
        Cache::put(self::INDEX_KEY, $index, self::TTL_SECONDS);
    }

    /**
     * The windows of $agentKey keyed by rate_limit_type. A window whose
     * resets_at has passed is reported with status 'reset' and no utilization.
     *
     * @return array<string, array{rate_limit_type: string, status: string, resets_at: ?int, utilization: ?float, observed_at: string}>
     */
    public function forAgent(string $agentKey): array
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $windows = $this->stored($agentKey);

        foreach ($windows as $type => $window) {
            if ($window['resets_at'] !== null && $window['resets_at'] < $now) {
                $windows[$type]['status'] = 'reset';
                $windows[$type]['utilization'] = null;
            }
        }

        return $windows;
    }

    /**
     * forAgent() for every recorded agent key that has windows.
     *
     * @return array<string, array<string, array{rate_limit_type: string, status: string, resets_at: ?int, utilization: ?float, observed_at: string}>>
     */
    public function all(): array
    {
        $index = Cache::get(self::INDEX_KEY, []);
        $result = [];

        foreach (is_array($index) ? $index : [] as $agentKey) {
            if (! is_string($agentKey)) {
                continue;
            }

            $windows = $this->forAgent($agentKey);
            if ($windows !== []) {
                $result[$agentKey] = $windows;
            }
        }

        return $result;
    }

    /**
     * @return array<string, array{rate_limit_type: string, status: string, resets_at: ?int, utilization: ?float, observed_at: string}>
     */
    private function stored(string $agentKey): array
    {
        $stored = Cache::get(self::CACHE_PREFIX.$agentKey, []);

        return is_array($stored) ? $stored : [];
    }
}
