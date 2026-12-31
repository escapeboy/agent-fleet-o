<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CrewDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Executions tab pages through every run of the crew, 20 per page, newest first.
 */
class CrewDetailRunsPaginationTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Crew $crew;

    private Carbon $base;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);

        $this->base = now()->subDay()->startOfSecond();
        $this->crew = $this->makeCrew();
    }

    public function test_badge_shows_the_total_run_count(): void
    {
        $this->seedRuns(25);

        $page = $this->page();

        foreach (['overview', 'executions'] as $tab) {
            $page->set('activeTab', $tab);

            $this->assertSame(25, $page->viewData('executionCount'));
            $this->assertMatchesRegularExpression('/Executions(?:\s|<!--.*?-->)*<span[^>]*>25<\/span>/', $page->html());
        }
    }

    public function test_older_runs_are_reachable_on_the_second_page(): void
    {
        $runs = $this->seedRuns(25);
        $oldest = $runs[0];

        $page = $this->page()->set('activeTab', 'executions');

        $this->assertSame(array_slice(array_reverse($this->ids($runs)), 0, 20), $this->listedIds($page));
        $page->assertSee('Run number 024')
            ->assertDontSee('Run number 000')
            ->assertSeeHtml('runsPage');

        $page->call('setPage', 2, 'runsPage')
            ->assertSee('Run number 000')
            ->assertSee('Answer of run 000')
            ->assertSeeHtml(e(route('crews.report', ['execution' => $oldest->id, 'format' => 'md'])))
            ->assertSeeHtml(e(route('crews.report', ['execution' => $oldest->id, 'format' => 'json'])))
            ->assertDontSee('Run number 024');

        $this->assertSame(array_slice(array_reverse($this->ids($runs)), 20), $this->listedIds($page));
    }

    public function test_runs_with_the_same_created_at_appear_exactly_once(): void
    {
        $expected = [];
        // Groups of runs share a created_at that straddles both page borders.
        for ($i = 0; $i < 45; $i++) {
            $expected[] = $this->seedRun("Tied run {$i}", $this->base->copy()->addMinutes(intdiv($i, 15)))->id;
        }

        $page = $this->page()->set('activeTab', 'executions');

        $seen = [];
        foreach ([1, 2, 3] as $number) {
            $page->call('setPage', $number, 'runsPage');
            $ids = $this->listedIds($page);
            $seen = array_merge($seen, $ids);
        }

        $this->assertCount(45, $seen);
        $this->assertEqualsCanonicalizing($expected, $seen);

        // Ties are broken by id, newest first.
        $ordered = CrewExecution::query()
            ->whereKey($expected)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->pluck('id')
            ->all();
        $this->assertSame($ordered, $seen);
    }

    public function test_share_link_of_an_older_run_can_be_revoked(): void
    {
        $oldest = $this->seedRuns(25)[0];
        $token = bin2hex(random_bytes(32));
        $oldest->forceFill(['share_token' => $token, 'share_expires_at' => now()->addDay()])->save();

        $this->page()
            ->set('activeTab', 'executions')
            ->call('setPage', 2, 'runsPage')
            ->assertSeeHtml("openShare('{$oldest->id}')")
            ->call('openShare', $oldest->id)
            ->assertSee(route('crews.share', $token))
            ->call('revokeShareLink')
            ->assertHasNoErrors();

        $this->assertNull($oldest->fresh()?->getAttribute('share_token'));
    }

    public function test_runs_of_another_crew_or_team_are_never_listed_or_counted(): void
    {
        $own = $this->ids($this->seedRuns(25));

        $otherCrew = $this->makeCrew();
        $otherTeam = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        $foreignCrew = $this->makeCrew($otherTeam);

        $foreign = [];
        for ($i = 0; $i < 21; $i++) {
            $at = $this->base->copy()->addMinutes($i);
            $foreign[] = $this->seedRun("Sibling goal {$i}", $at, $otherCrew);
            $foreign[] = $this->seedRun("Foreign goal {$i}", $at, $foreignCrew);
        }

        $page = $this->page()->set('activeTab', 'executions');

        $this->assertSame(25, $page->viewData('executionCount'));

        $seen = [];
        foreach ([1, 2] as $number) {
            $page->call('setPage', $number, 'runsPage')
                ->assertDontSee('Sibling goal')
                ->assertDontSee('Foreign goal');
            $seen = array_merge($seen, $this->listedIds($page));
        }

        $this->assertEqualsCanonicalizing($own, $seen);
        $this->assertSame([], array_values(array_intersect($this->ids($foreign), $seen)));

        foreach (array_slice($foreign, 0, 2) as $run) {
            $this->page()->call('openShare', $run->id)->assertNotFound();
        }
    }

    public function test_org_chart_shows_the_latest_run_after_paging(): void
    {
        $this->seedRuns(25);

        $page = $this->page()
            ->set('activeTab', 'executions')
            ->call('setPage', 2, 'runsPage')
            ->set('activeTab', 'overview')
            ->assertSee('Run number 024')
            ->assertDontSee('Run number 004');

        $this->assertSame('Run number 024', $page->viewData('orgChartSummary')['goal']);
    }

    public function test_a_page_past_the_end_falls_back_to_the_last_page(): void
    {
        $this->seedRuns(25);

        $page = $this->page()
            ->set('activeTab', 'executions')
            ->call('setPage', 99, 'runsPage')
            ->assertSet('paginators.runsPage', 2)
            ->assertDontSee('No executions yet.');

        $this->assertCount(5, $this->listedIds($page));
    }

    public function test_a_crew_without_runs_keeps_the_empty_state(): void
    {
        $page = $this->page();

        $this->assertSame(0, $page->viewData('executionCount'));

        $page->set('activeTab', 'executions')->assertSee('No executions yet.');

        $this->assertSame(0, $page->viewData('executionCount'));
    }

    private function page(): Testable
    {
        return Livewire::test(CrewDetailPage::class, ['crew' => $this->crew]);
    }

    /** @return list<string> */
    private function listedIds(Testable $page): array
    {
        return collect($page->viewData('executions')->all())->pluck('id')->values()->all();
    }

    /**
     * @param  list<CrewExecution>  $runs
     * @return list<string>
     */
    private function ids(array $runs): array
    {
        return array_map(fn (CrewExecution $run) => $run->id, $runs);
    }

    private function makeCrew(?Team $team = null): Crew
    {
        $team ??= $this->team;
        $agent = Agent::factory()->for($team)->create();

        return Crew::factory()->for($team)->create([
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);
    }

    /** @return list<CrewExecution> oldest first */
    private function seedRuns(int $count): array
    {
        $runs = [];
        for ($i = 0; $i < $count; $i++) {
            $runs[] = $this->seedRun(
                sprintf('Run number %03d', $i),
                $this->base->copy()->addMinutes($i),
                finalOutput: ['result' => sprintf('Answer of run %03d', $i)],
            );
        }

        return $runs;
    }

    /** @param array<string, string>|null $finalOutput */
    private function seedRun(string $goal, Carbon $createdAt, ?Crew $crew = null, ?array $finalOutput = null): CrewExecution
    {
        $crew ??= $this->crew;
        $run = CrewExecution::withoutGlobalScopes()->create([
            'team_id' => $crew->team_id,
            'crew_id' => $crew->id,
            'goal' => $goal,
            'status' => CrewExecutionStatus::Completed,
            'config_snapshot' => [],
            'final_output' => $finalOutput,
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);
        $run->forceFill(['created_at' => $createdAt])->save();

        return $run;
    }
}
