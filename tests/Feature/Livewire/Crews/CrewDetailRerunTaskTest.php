<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CrewDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Tests\TestCase;

class CrewDetailRerunTaskTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Crew $crew;

    private CrewExecution $execution;

    private CrewTaskExecution $task;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);

        [$this->crew, $this->execution, $this->task] = $this->makeRun();
        Bus::fake();
    }

    public function test_owner_reruns_a_task_of_a_completed_run(): void
    {
        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->assertSeeHtml("rerunTask('{$this->execution->id}', '{$this->task->id}')")
            ->call('rerunTask', $this->execution->id, $this->task->id)
            ->assertHasNoErrors();

        $this->assertSame(CrewExecutionStatus::Executing, $this->execution->fresh()?->status);
        Bus::assertDispatched(ExecuteCrewJob::class);
    }

    public function test_button_is_hidden_for_failed_and_hierarchical_runs(): void
    {
        foreach ([
            ['status' => CrewExecutionStatus::Failed],
            ['status' => CrewExecutionStatus::Completed, 'config_snapshot' => ['process_type' => CrewProcessType::Hierarchical->value]],
        ] as $attributes) {
            $this->execution->update($attributes);

            Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
                ->set('activeTab', 'executions')
                ->assertDontSeeHtml('rerunTask(');
        }
    }

    public function test_a_refusal_shows_its_message(): void
    {
        $this->execution->update(['status' => CrewExecutionStatus::Failed]);

        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->call('rerunTask', $this->execution->id, $this->task->id)
            ->assertHasErrors('rerun')
            ->assertSee('Only completed runs can re-run a task.');

        Bus::assertNothingDispatched();
    }

    public function test_viewer_sees_no_button_and_is_forbidden(): void
    {
        $viewer = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer);

        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->assertDontSeeHtml('rerunTask(')
            ->call('rerunTask', $this->execution->id, $this->task->id)
            ->assertForbidden();

        $this->assertSame(CrewExecutionStatus::Completed, $this->execution->fresh()?->status);
        Bus::assertNothingDispatched();
    }

    public function test_run_of_another_crew_is_not_found(): void
    {
        [, $otherExecution, $otherTask] = $this->makeRun();

        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->call('rerunTask', $otherExecution->id, $otherTask->id)
            ->assertNotFound();

        $this->assertSame(CrewExecutionStatus::Completed, $otherExecution->fresh()?->status);
        // Creating the second run's agent queues its own unrelated job.
        Bus::assertNotDispatched(ExecuteCrewJob::class);
    }

    /** @return array{Crew, CrewExecution, CrewTaskExecution} */
    private function makeRun(): array
    {
        $agent = Agent::factory()->for($this->team)->create();
        $crew = Crew::factory()->for($this->team)->create([
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);
        $execution = CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $crew->id,
            'goal' => 'Re-run from the page',
            'status' => CrewExecutionStatus::Completed,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);
        $task = CrewTaskExecution::create([
            'crew_execution_id' => $execution->id,
            'agent_id' => $agent->id,
            'title' => 'Write the draft',
            'description' => 'Work',
            'status' => CrewTaskStatus::Validated,
            'input_context' => [],
            'output' => ['result' => 'draft'],
            'depends_on' => [],
            'attempt_number' => 1,
            'max_attempts' => 3,
            'sort_order' => 0,
        ]);

        return [$crew, $execution, $task];
    }
}
