<?php

namespace Tests\Feature\Livewire\Dashboard;

use App\Domain\Agent\Models\AiRun;
use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Livewire\Dashboard\DashboardPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardTeamSpendUsageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->travelTo(Carbon::parse('2026-03-15 12:00:00', 'UTC'));
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function loggedInTeam(array $settings, int $spent = 0): Team
    {
        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'Dashboard Spend Team',
            'slug' => 'dashboard-spend-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => $settings,
        ]);
        $team->users()->attach($user, ['role' => TeamRole::Owner->value]);
        $user->update(['current_team_id' => $team->id]);
        $this->actingAs($user);

        if ($spent > 0) {
            AiRun::factory()->create(['team_id' => $team->id, 'cost_credits' => $spent]);
        }

        return $team;
    }

    public function test_card_shows_usage_reset_time_and_raise_link(): void
    {
        $this->loggedInTeam(['spend_cap_daily_credits' => 2000, 'spend_cap_monthly_credits' => 50000], 1234);

        Livewire::test(DashboardPage::class)
            ->assertSee('Team spend limit')
            ->assertSee('1,234 of 2,000 credits')
            ->assertSee('1,234 of 50,000 credits')
            ->assertSee('61%')
            ->assertSee('Resets 16 Mar 2026, 00:00 UTC')
            ->assertSee('Resets 1 Apr 2026, 00:00 UTC')
            ->assertSeeHtml('text-xs text-primary-600 hover:text-primary-800">Raise limit</a>')
            ->assertSeeHtml('href="'.route('team.settings').'#team-spend-limit"')
            ->assertSeeHtml('role="progressbar"')
            ->assertDontSee('Limit reached.');
    }

    public function test_card_shows_only_the_period_that_has_a_limit(): void
    {
        $this->loggedInTeam(['spend_cap_monthly_credits' => 500]);

        Livewire::test(DashboardPage::class)
            ->assertSee('0 of 500 credits')
            ->assertSeeHtml('aria-label="This month: team spend limit used"')
            ->assertDontSeeHtml('aria-label="Today: team spend limit used"');
    }

    public function test_no_card_without_limits(): void
    {
        $this->loggedInTeam([], 100);

        Livewire::test(DashboardPage::class)
            ->assertDontSee('Team spend limit')
            ->assertDontSee('Raise limit');
    }

    public function test_card_shows_the_reached_state(): void
    {
        $this->loggedInTeam(['spend_cap_daily_credits' => 100], 150);

        Livewire::test(DashboardPage::class)
            ->assertSee('150%')
            ->assertSee('Limit reached. AI calls are paused until the reset or until the limit is raised.')
            ->assertSeeHtml('width: 100%');
    }

    public function test_card_says_calls_can_be_blocked_close_to_the_limit(): void
    {
        $this->loggedInTeam(['spend_cap_daily_credits' => 100], 95);

        Livewire::test(DashboardPage::class)
            ->assertSee('95%')
            ->assertSee('Close to the limit. AI calls that could go over it are blocked.')
            ->assertDontSee('Limit reached.');
    }

    public function test_raise_link_is_hidden_from_users_who_cannot_manage_the_team(): void
    {
        $this->loggedInTeam(['spend_cap_daily_credits' => 100], 50);
        Gate::define('manage-team', fn (User $user): bool => false);

        Livewire::test(DashboardPage::class)
            ->assertSee('50 of 100 credits')
            ->assertDontSee('Raise limit');
    }
}
