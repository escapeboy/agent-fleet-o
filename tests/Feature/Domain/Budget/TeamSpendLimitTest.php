<?php

namespace Tests\Feature\Domain\Budget;

use App\Domain\Agent\Models\AiRun;
use App\Domain\Budget\Services\TeamSpendLimit;
use App\Domain\Shared\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TeamSpendLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-03-15 12:00:00', 'UTC'));
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function teamWith(array $settings): Team
    {
        return Team::factory()->create(['settings' => $settings]);
    }

    private function spend(Team $team, int $credits, ?string $at = null): void
    {
        $run = AiRun::factory()->create(['team_id' => $team->id, 'cost_credits' => $credits]);

        if ($at !== null) {
            AiRun::withoutGlobalScopes()->whereKey($run->id)->update(['created_at' => Carbon::parse($at, 'UTC')]);
        }
    }

    /**
     * @return list<array{period: string, spent: int, cap: int, percent: int, state: string, resets_at: string}>
     */
    private function usage(Team $team): array
    {
        return app(TeamSpendLimit::class)->usage($team);
    }

    public function test_no_limit_returns_nothing_and_runs_no_spend_query(): void
    {
        $teams = [
            $this->teamWith([]),
            $this->teamWith(['spend_cap_daily_credits' => 0, 'spend_cap_monthly_credits' => 'abc']),
            $this->teamWith(['spend_cap_daily_credits' => null]),
        ];

        DB::enableQueryLog();
        foreach ($teams as $team) {
            $this->assertSame([], $this->usage($team));
        }

        $this->assertSame([], DB::getQueryLog());
    }

    public function test_only_periods_with_a_limit_are_returned(): void
    {
        $daily = $this->usage($this->teamWith(['spend_cap_daily_credits' => 100]));
        $monthly = $this->usage($this->teamWith(['spend_cap_monthly_credits' => 100]));

        $this->assertSame(['daily'], array_column($daily, 'period'));
        $this->assertSame(['monthly'], array_column($monthly, 'period'));
    }

    public function test_spend_is_counted_per_period_and_per_team(): void
    {
        $team = $this->teamWith(['spend_cap_daily_credits' => 1000, 'spend_cap_monthly_credits' => 3000]);
        $this->spend($team, 100);
        $this->spend($team, 200, '2026-03-02 10:00:00');
        $this->spend($team, 400, '2026-02-28 23:00:00');
        $this->spend($this->teamWith([]), 5000);

        $this->assertSame([
            [
                'period' => 'daily',
                'spent' => 100,
                'cap' => 1000,
                'percent' => 10,
                'state' => 'ok',
                'resets_at' => '2026-03-16T00:00:00+00:00',
            ],
            [
                'period' => 'monthly',
                'spent' => 300,
                'cap' => 3000,
                'percent' => 10,
                'state' => 'ok',
                'resets_at' => '2026-04-01T00:00:00+00:00',
            ],
        ], $this->usage($team));
    }

    public function test_percent_is_rounded_down_and_state_follows_the_thresholds(): void
    {
        foreach ([[799, 79, 'ok'], [800, 80, 'warning'], [999, 99, 'warning'], [1000, 100, 'reached'], [1500, 150, 'reached']] as [$spent, $percent, $state]) {
            $team = $this->teamWith(['spend_cap_daily_credits' => 1000]);
            $this->spend($team, $spent);

            $row = $this->usage($team)[0];

            $this->assertSame($percent, $row['percent'], "spent {$spent}");
            $this->assertSame($state, $row['state'], "spent {$spent}");
        }
    }
}
