<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CrewExecutionPanel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Tests\TestCase;

class CrewExecutionPanelPauseResumeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
    }

    public function test_pause_button_pauses_executing_run(): void
    {
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Executing);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->assertSee('Pause')
            ->assertDontSee('Resume')
            ->call('pauseExecution')
            ->assertHasNoErrors()
            ->assertSee('Resume');

        $this->assertSame(CrewExecutionStatus::Paused, $execution->fresh()?->status);
        Bus::assertNothingDispatched();
    }

    public function test_resume_button_resumes_paused_run_and_queues_job(): void
    {
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Paused);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->assertSee('Resume')
            ->call('resumeExecution')
            ->assertHasNoErrors();

        $this->assertSame(CrewExecutionStatus::Executing, $execution->fresh()?->status);
        Bus::assertDispatched(
            ExecuteCrewJob::class,
            fn (ExecuteCrewJob $job) => $job->crewExecutionId === $execution->id && $job->resume === true,
        );
    }

    public function test_resume_on_non_paused_run_is_a_no_op(): void
    {
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Completed);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->call('resumeExecution')
            ->assertHasNoErrors();

        $this->assertSame(CrewExecutionStatus::Completed, $execution->fresh()?->status);
        Bus::assertNothingDispatched();
    }

    public function test_paused_run_can_be_terminated(): void
    {
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Paused);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->assertSee('Terminate')
            ->call('terminateExecution')
            ->assertHasNoErrors()
            ->assertDontSee('Resume');

        $this->assertSame(CrewExecutionStatus::Terminated, $execution->fresh()?->status);
        Bus::assertNothingDispatched();
    }

    public function test_cannot_pause_other_team_run(): void
    {
        $otherOwner = User::factory()->create();
        $otherTeam = Team::factory()->create(['owner_id' => $otherOwner->id]);
        $execution = $this->makeExecution($otherTeam, CrewExecutionStatus::Executing);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->call('pauseExecution');

        $this->assertSame(
            CrewExecutionStatus::Executing,
            CrewExecution::withoutGlobalScopes()->find($execution->id)?->status,
        );
        Bus::assertNothingDispatched();
    }

    private function makeExecution(Team $team, CrewExecutionStatus $status): CrewExecution
    {
        $agent = Agent::factory()->for($team)->create();
        $crew = Crew::factory()->for($team)->create([
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);

        $execution = CrewExecution::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'crew_id' => $crew->id,
            'goal' => 'Panel pause and resume',
            'status' => $status,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);

        // Fake after the fixtures: agent creation queues an unrelated CredentialScanJob.
        Bus::fake();

        return $execution;
    }
}
