<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Agent\Models\Agent;
use Illuminate\Support\Carbon;

class AgentBudgetSpentApiTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-02-15 12:00:00', 'UTC'));
        $this->actingAsApiUser();
    }

    public function test_daily_spend_from_an_earlier_period_is_reported_as_zero(): void
    {
        $this->assertReportedSpend($this->agent('daily', '2026-02-14 00:00:00'), 0);
    }

    public function test_monthly_spend_from_an_earlier_period_is_reported_as_zero(): void
    {
        $this->assertReportedSpend($this->agent('monthly', '2026-01-01 00:00:00'), 0);
    }

    public function test_spend_in_the_current_period_is_reported_unchanged(): void
    {
        $this->assertReportedSpend($this->agent('monthly', '2026-02-01 00:00:00'), 70);
    }

    public function test_lifetime_cap_spend_is_reported_unchanged(): void
    {
        $this->assertReportedSpend($this->agent(null, '2026-01-01 00:00:00'), 70);
    }

    private function assertReportedSpend(Agent $agent, int $expected): void
    {
        $this->getJson("/api/v1/agents/{$agent->id}")
            ->assertOk()
            ->assertJsonPath('data.budget_spent_credits', $expected);

        $this->getJson('/api/v1/agents')
            ->assertOk()
            ->assertJsonPath('data.0.budget_spent_credits', $expected);

        $this->assertSame(70, (int) Agent::withoutGlobalScopes()->findOrFail($agent->id)->budget_spent_credits);
    }

    private function agent(?string $period, string $periodStartedAt): Agent
    {
        return Agent::factory()->create([
            'team_id' => $this->team->id,
            'budget_cap_credits' => 100,
            'budget_spent_credits' => 70,
            'budget_period' => $period,
            'budget_period_started_at' => Carbon::parse($periodStartedAt, 'UTC'),
        ]);
    }
}
