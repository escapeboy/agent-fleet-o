<?php

namespace Tests\Feature\Livewire\Agents;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentListPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class AgentListBudgetTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-02-15 12:00:00', 'UTC'));

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Budget Team',
            'slug' => 'budget-team-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($user->id, ['role' => 'owner']);

        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    public function test_daily_spend_from_the_previous_day_shows_an_empty_bar(): void
    {
        $this->makeAgent('daily', '2026-02-14 00:00:00', 100);

        Livewire::test(AgentListPage::class)
            ->assertSeeHtml('bg-green-500" style="width: 0%"');
    }

    public function test_monthly_spend_from_the_previous_month_shows_an_empty_bar(): void
    {
        $this->makeAgent('monthly', '2026-01-01 00:00:00', 100);

        Livewire::test(AgentListPage::class)
            ->assertSeeHtml('bg-green-500" style="width: 0%"');
    }

    public function test_spend_in_the_current_period_is_unchanged(): void
    {
        $this->makeAgent('daily', '2026-02-15 00:00:00', 60);

        Livewire::test(AgentListPage::class)
            ->assertSeeHtml('bg-yellow-500" style="width: 60%"');
    }

    public function test_lifetime_cap_keeps_old_spend(): void
    {
        $this->makeAgent(null, '2026-01-01 00:00:00', 100);

        Livewire::test(AgentListPage::class)
            ->assertSeeHtml('bg-red-500" style="width: 100%"');
    }

    private function makeAgent(?string $period, string $periodStartedAt, int $spent): Agent
    {
        return Agent::factory()->create([
            'team_id' => $this->team->id,
            'budget_cap_credits' => 100,
            'budget_spent_credits' => $spent,
            'budget_period' => $period,
            'budget_period_started_at' => Carbon::parse($periodStartedAt, 'UTC'),
        ]);
    }
}
