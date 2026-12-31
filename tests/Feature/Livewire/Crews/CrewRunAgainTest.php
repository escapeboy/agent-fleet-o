<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CrewDetailPage;
use App\Livewire\Crews\CrewExecutionPage;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class CrewRunAgainTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Crew $crew;

    private CrewExecution $execution;

    private string $goal;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);

        $this->goal = 'Summarise the weekly findings. '.str_repeat('Include every detail. ', 10).'End marker.';
        $this->crew = $this->makeCrew();
        $this->execution = $this->makeRun($this->crew, $this->goal);
    }

    public function test_the_form_is_prefilled_with_the_full_goal(): void
    {
        $this->assertGreaterThan(120, strlen($this->goal));

        $this->openForm($this->execution->id)->assertSet('goal', $this->goal);
    }

    public function test_the_edited_goal_starts_a_new_run_and_leaves_the_source_unchanged(): void
    {
        Queue::fake();

        $this->openForm($this->execution->id)
            ->set('goal', 'An edited goal for the next run')
            ->call('execute')
            ->assertHasNoErrors()
            ->assertRedirect(route('crews.show', $this->crew));

        $this->assertSame(2, $this->crew->executions()->count());
        $this->assertSame(1, $this->crew->executions()->where('goal', 'An edited goal for the next run')->count());
        $source = CrewExecution::query()->findOrFail($this->execution->id);
        $this->assertSame($this->goal, $source->getAttribute('goal'));
        $this->assertSame(CrewExecutionStatus::Completed, $source->getAttribute('status'));
    }

    public function test_the_cost_gate_still_asks_for_confirmation(): void
    {
        Queue::fake();
        config([
            'orchestration.cost_gate.enabled' => true,
            'orchestration.cost_gate.threshold_credits' => 1,
        ]);

        $page = $this->openForm($this->execution->id)
            ->assertSet('goal', $this->goal)
            ->assertSet('costConfirmed', false)
            ->call('execute')
            ->assertHasErrors('goal');

        $this->assertSame(1, $this->crew->executions()->count());

        $page->set('costConfirmed', true)
            ->call('execute')
            ->assertHasNoErrors();

        $this->assertSame(2, $this->crew->executions()->count());
    }

    public function test_an_unreachable_run_id_leaves_the_goal_empty(): void
    {
        $sibling = $this->makeRun($this->makeCrew(), 'Goal of a sibling crew run');
        $otherTeam = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        $foreign = $this->makeRun($this->makeCrew($otherTeam), 'Goal of a foreign team run');

        foreach ([$foreign->id, $sibling->id, (string) Str::uuid()] as $id) {
            $this->openForm($id)
                ->assertSet('goal', '')
                ->assertHasNoErrors()
                ->assertDontSee('Goal of a sibling crew run')
                ->assertDontSee('Goal of a foreign team run');
        }
    }

    public function test_a_malformed_value_is_ignored_without_a_query(): void
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (str_contains($query->sql, 'crew_executions')) {
                $queries[] = $query->bindings;
            }
        });

        foreach (['not-a-uuid', ['x']] as $value) {
            $this->openForm($value)
                ->assertOk()
                ->assertSet('goal', '');
        }

        $this->assertSame([], $queries);
    }

    public function test_finished_runs_have_a_run_again_link(): void
    {
        foreach ([CrewExecutionStatus::Completed, CrewExecutionStatus::Failed, CrewExecutionStatus::Terminated] as $status) {
            $this->execution->update(['status' => $status]);

            $this->executionsTab()
                ->assertSee('Run again')
                ->assertSeeHtml('href="'.route('crews.execute', ['crew' => $this->crew, 'from' => $this->execution->id]).'"')
                ->assertSeeHtml('aria-label="Run again: '.e(Str::limit($this->goal, 60)).'"');
        }
    }

    public function test_unfinished_runs_have_no_run_again_link(): void
    {
        foreach ([CrewExecutionStatus::Planning, CrewExecutionStatus::Executing, CrewExecutionStatus::Paused] as $status) {
            $this->execution->update(['status' => $status]);

            $this->executionsTab()->assertDontSee('Run again');
        }
    }

    public function test_an_inactive_crew_has_no_run_again_link(): void
    {
        foreach ([CrewStatus::Draft, CrewStatus::Archived] as $status) {
            $this->crew->update(['status' => $status]);

            $this->executionsTab()->assertDontSee('Run again');
        }
    }

    public function test_a_viewer_has_no_run_again_link(): void
    {
        $viewer = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer);

        $this->executionsTab()->assertDontSee('Run again');
    }

    private function openForm(mixed $from): Testable
    {
        return Livewire::withQueryParams(['from' => $from])
            ->test(CrewExecutionPage::class, ['crew' => $this->crew]);
    }

    private function executionsTab(): Testable
    {
        return Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions');
    }

    private function makeCrew(?Team $team = null): Crew
    {
        $team ??= $this->team;
        [$coordinator, $qa] = Agent::factory()->count(2)->for($team)->create(['status' => AgentStatus::Active]);

        return Crew::factory()->for($team)->create([
            'coordinator_agent_id' => $coordinator->id,
            'qa_agent_id' => $qa->id,
            'status' => CrewStatus::Active,
        ]);
    }

    private function makeRun(Crew $crew, string $goal): CrewExecution
    {
        return CrewExecution::withoutGlobalScopes()->create([
            'team_id' => $crew->team_id,
            'crew_id' => $crew->id,
            'goal' => $goal,
            'status' => CrewExecutionStatus::Completed,
            'config_snapshot' => [],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);
    }
}
