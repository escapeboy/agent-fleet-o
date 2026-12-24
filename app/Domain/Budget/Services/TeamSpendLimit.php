<?php

namespace App\Domain\Budget\Services;

use App\Domain\Agent\Models\AiRun;
use App\Domain\Shared\Models\Team;
use Carbon\CarbonInterface;

/**
 * Optional team-wide AI spend limit, stored in teams.settings
 * (spend_cap_daily_credits / spend_cap_monthly_credits).
 * Spend is the sum of AiRun.cost_credits in the current calendar day / month.
 */
class TeamSpendLimit
{
    public const WARN_RATIO = 0.8;

    /**
     * The periods that have a limit, daily first.
     *
     * @return array<'daily'|'monthly', array{cap: int, start: CarbonInterface, end: CarbonInterface, key: string}>
     */
    public function periods(Team $team): array
    {
        $settings = $team->settings ?? [];
        $periods = [];

        $daily = $this->capFrom($settings['spend_cap_daily_credits'] ?? null);
        if ($daily !== null) {
            $periods['daily'] = ['cap' => $daily, 'start' => now()->startOfDay(), 'end' => now()->endOfDay(), 'key' => now()->format('Y-m-d')];
        }

        $monthly = $this->capFrom($settings['spend_cap_monthly_credits'] ?? null);
        if ($monthly !== null) {
            $periods['monthly'] = ['cap' => $monthly, 'start' => now()->startOfMonth(), 'end' => now()->endOfMonth(), 'key' => now()->format('Y-m')];
        }

        return $periods;
    }

    public function spentSince(string $teamId, CarbonInterface $start): int
    {
        return (int) AiRun::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('created_at', '>=', $start)
            ->sum('cost_credits');
    }

    /**
     * Current usage of each period that has a limit. Plain values only, so it caches safely.
     *
     * @return list<array{period: 'daily'|'monthly', spent: int, cap: int, percent: int, state: 'ok'|'warning'|'reached', resets_at: string}>
     */
    public function usage(Team $team): array
    {
        $usage = [];

        foreach ($this->periods($team) as $period => ['cap' => $cap, 'start' => $start]) {
            $spent = $this->spentSince($team->id, $start);
            $reset = $period === 'daily' ? $start->copy()->addDay() : $start->copy()->addMonth();

            $usage[] = [
                'period' => $period,
                'spent' => $spent,
                'cap' => $cap,
                'percent' => intdiv($spent * 100, $cap),
                'state' => match (true) {
                    $spent >= $cap => 'reached',
                    $spent / $cap >= self::WARN_RATIO => 'warning',
                    default => 'ok',
                },
                'resets_at' => $reset->toIso8601String(),
            ];
        }

        return $usage;
    }

    private function capFrom(mixed $value): ?int
    {
        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        $cap = (int) $value;

        return $cap > 0 ? $cap : null;
    }
}
