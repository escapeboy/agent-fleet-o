<?php

namespace Tests\Feature\Livewire\Agents;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentListPage;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class AgentListLastRunTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Team $otherTeam;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = $this->makeTeam($user);
        $this->otherTeam = $this->makeTeam(User::factory()->create());

        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    public function test_list_shows_and_links_the_newest_run(): void
    {
        $agent = $this->makeAgent('Alpha Agent');
        $older = $this->makeRun($agent, 'failed', now()->subDays(3));
        $newest = $this->makeRun($agent, 'completed', now()->subHours(2));
        $this->makeAgent('Idle Agent');

        Livewire::test(AgentListPage::class)
            ->assertSeeHtml('href="'.$this->runUrl($agent, $newest).'"')
            ->assertDontSeeHtml($older->id)
            ->assertSee('Completed')
            ->assertSee('2 hours ago')
            ->assertSee('Never run')
            ->assertSeeHtml('aria-label="Last run of Alpha Agent: completed, 2 hours ago"');
    }

    public function test_failed_filter_only_keeps_agents_whose_newest_run_failed(): void
    {
        $broken = $this->makeAgent('Broken Agent');
        $this->makeRun($broken, 'completed', now()->subDays(2));
        $this->makeRun($broken, 'failed', now()->subDay());

        $recovered = $this->makeAgent('Recovered Agent');
        $this->makeRun($recovered, 'failed', now()->subDays(2));
        $this->makeRun($recovered, 'completed', now()->subDay());

        $healthy = $this->makeAgent('Healthy Agent');
        $this->makeRun($healthy, 'completed', now()->subDay());

        $this->makeAgent('Idle Agent');

        Livewire::test(AgentListPage::class)
            ->set('lastRunFilter', 'failed')
            ->assertSee('Broken Agent')
            ->assertDontSee('Recovered Agent')
            ->assertDontSee('Healthy Agent')
            ->assertDontSee('Idle Agent');
    }

    public function test_runs_with_the_same_time_resolve_to_the_highest_id_for_badge_and_filter(): void
    {
        $at = now()->subHour();
        $low = '00000000-0000-7000-8000-000000000001';
        $high = 'ffffffff-ffff-7fff-bfff-fffffffffff1';

        $failing = $this->makeAgent('Tie Failing Agent');
        $winner = $this->makeRun($failing, 'failed', $at, id: $high);
        $loser = $this->makeRun($failing, 'completed', $at, id: $low);

        $passing = $this->makeAgent('Tie Passing Agent');
        $this->makeRun($passing, 'failed', $at, id: '00000000-0000-7000-8000-000000000002');
        $this->makeRun($passing, 'completed', $at, id: 'ffffffff-ffff-7fff-bfff-fffffffffff2');

        Livewire::test(AgentListPage::class)
            ->assertSeeHtml('href="'.$this->runUrl($failing, $winner).'"')
            ->assertDontSeeHtml($loser->id)
            ->set('lastRunFilter', 'failed')
            ->assertSee('Tie Failing Agent')
            ->assertSeeHtml('href="'.$this->runUrl($failing, $winner).'"')
            ->assertDontSee('Tie Passing Agent');
    }

    public function test_runs_and_agents_of_other_teams_stay_hidden(): void
    {
        $foreign = $this->makeAgent('Foreign Agent', $this->otherTeam->id);
        $this->makeRun($foreign, 'failed', now()->subHour(), $this->otherTeam->id);

        $shared = $this->makeAgent('Shared Agent', null);
        $own = $this->makeRun($shared, 'completed', now()->subDays(2), $this->team->id);
        $theirs = $this->makeRun($shared, 'failed', now()->subHour(), $this->otherTeam->id);

        Livewire::test(AgentListPage::class)
            ->assertSee('Shared Agent')
            ->assertSeeHtml('href="'.$this->runUrl($shared, $own).'"')
            ->assertDontSeeHtml($theirs->id)
            ->assertDontSee('Foreign Agent')
            ->set('lastRunFilter', 'failed')
            ->assertDontSee('Shared Agent')
            ->assertDontSee('Foreign Agent');
    }

    public function test_execution_queries_do_not_grow_with_the_number_of_agents(): void
    {
        $this->makeRun($this->makeAgent('First Agent'), 'completed', now()->subHour());
        $one = $this->countExecutionQueries();

        $this->makeRun($this->makeAgent('Second Agent'), 'failed', now()->subHour());
        $this->makeRun($this->makeAgent('Third Agent'), 'completed', now()->subHour());

        $this->assertGreaterThan(0, $one);
        $this->assertSame($one, $this->countExecutionQueries());
    }

    public function test_filter_is_read_from_the_query_string(): void
    {
        $this->makeRun($this->makeAgent('Broken Agent'), 'failed', now()->subHour());
        $this->makeAgent('Idle Agent');

        Livewire::withQueryParams(['lastRunFilter' => 'failed'])
            ->test(AgentListPage::class)
            ->assertSet('lastRunFilter', 'failed')
            ->assertSee('Broken Agent')
            ->assertDontSee('Idle Agent');

        Livewire::withQueryParams(['lastRunFilter' => 'bogus'])
            ->test(AgentListPage::class)
            ->assertSet('lastRunFilter', '')
            ->assertSee('Broken Agent')
            ->assertSee('Idle Agent');
    }

    public function test_empty_filtered_list_offers_clear_filters(): void
    {
        $this->makeAgent('Idle Agent');

        Livewire::test(AgentListPage::class)
            ->set('lastRunFilter', 'failed')
            ->assertSee('No agents match your search or filters.')
            ->assertSee('Clear filters')
            ->call('clearFilters')
            ->assertSet('lastRunFilter', '')
            ->assertSee('Idle Agent');
    }

    public function test_phones_see_the_last_run_inside_the_status_cell(): void
    {
        $agent = $this->makeAgent('Alpha Agent');
        $run = $this->makeRun($agent, 'failed', now()->subHour());

        $document = new DOMDocument;
        @$document->loadHTML(Livewire::test(AgentListPage::class)->html());

        $links = (new DOMXPath($document))->query(
            '//td[not(contains(@class, "hidden"))]/div[contains(@class, "md:hidden")]//a[@href="'.$this->runUrl($agent, $run).'"]',
        );

        $this->assertSame(1, $links->length);
    }

    private function countExecutionQueries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(AgentListPage::class);
        DB::disableQueryLog();

        return collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], 'agent_executions'))
            ->count();
    }

    private function runUrl(Agent $agent, AgentExecution $run): string
    {
        return route('agents.show', ['agent' => $agent, 'run' => $run->id]).'#run-'.$run->id;
    }

    private function makeTeam(User $owner): Team
    {
        $team = Team::create([
            'name' => 'Last Run Team',
            'slug' => 'last-run-team-'.uniqid(),
            'owner_id' => $owner->id,
            'settings' => [],
        ]);
        $team->users()->attach($owner->id, ['role' => 'owner']);

        return $team;
    }

    private function makeAgent(string $name, ?string $teamId = ''): Agent
    {
        return Agent::factory()->create([
            'name' => $name,
            'team_id' => $teamId === '' ? $this->team->id : $teamId,
        ]);
    }

    private function makeRun(Agent $agent, string $status, Carbon $at, ?string $teamId = null, ?string $id = null): AgentExecution
    {
        $run = new AgentExecution([
            'agent_id' => $agent->id,
            'team_id' => $teamId ?? $this->team->id,
            'status' => $status,
            'duration_ms' => 10,
            'cost_credits' => 0,
        ]);
        $run->forceFill(array_filter(['id' => $id, 'created_at' => $at]))->save();

        return $run;
    }
}
