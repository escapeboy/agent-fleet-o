<?php

namespace Tests\Feature\Domain\Shared;

use App\Domain\Agent\Models\Agent;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Experiment\Actions\PauseExperimentAction;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Actions\HaltTeamAgentsAction;
use App\Domain\Shared\Actions\ResumeTeamAgentsAction;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ResumeTeamAgentsActionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Crew $crew;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Notification::fake();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Resume Team',
            'slug' => 'resume-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);

        $agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->crew = Crew::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);
    }

    private function makeExperiment(string $status): Experiment
    {
        return Experiment::create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'title' => 'Experiment '.$status,
            'status' => $status,
            'track' => 'growth',
            'budget_cap_credits' => 0,
            'budget_spent_credits' => 0,
        ]);
    }

    private function makeExecution(string $status): CrewExecution
    {
        return CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'goal' => 'Do the thing',
            'status' => $status,
            'config_snapshot' => [],
        ]);
    }

    private function experimentStatus(Experiment $experiment): ExperimentStatus
    {
        return Experiment::withoutGlobalScopes()->findOrFail($experiment->id)->status;
    }

    private function executionStatus(CrewExecution $execution): CrewExecutionStatus
    {
        return CrewExecutionStatus::from((string) CrewExecution::withoutGlobalScopes()->findOrFail($execution->id)->getRawOriginal('status'));
    }

    public function test_resume_clears_flag_and_restarts_what_the_halt_paused(): void
    {
        $experiment = $this->makeExperiment('executing');
        $execution = $this->makeExecution('executing');

        app(HaltTeamAgentsAction::class)->execute($this->team, $this->user);
        $result = app(ResumeTeamAgentsAction::class)->execute($this->team, $this->user);

        $team = Team::withoutGlobalScopes()->findOrFail($this->team->id);
        $this->assertNull($team->agents_halted_at);
        $this->assertNull($team->agents_halted_by_user_id);

        $fresh = Experiment::withoutGlobalScopes()->findOrFail($experiment->id);
        $this->assertSame(ExperimentStatus::Executing, $fresh->status);
        $this->assertNull($fresh->paused_from_status);

        $this->assertSame(CrewExecutionStatus::Executing, $this->executionStatus($execution));
        Bus::assertDispatched(
            ExecuteCrewJob::class,
            fn (ExecuteCrewJob $job) => $job->crewExecutionId === $execution->id
                && $job->teamId === $this->team->id
                && $job->resume === true,
        );

        $this->assertTrue($result['was_halted']);
        $this->assertSame(1, $result['resumed_experiments']);
        $this->assertSame(1, $result['resumed_crew_executions']);

        $entry = AuditEntry::withoutGlobalScopes()
            ->where('team_id', $this->team->id)
            ->where('event', 'team.agents_resumed')
            ->sole();
        $this->assertSame($this->user->id, $entry->user_id);
        $this->assertSame('team', $entry->subject_type);
        /** @var array<string, mixed> $properties */
        $properties = $entry->getAttribute('properties');
        $this->assertSame(1, $properties['resumed_experiments']);
        $this->assertSame(1, $properties['resumed_crew_executions']);
    }

    public function test_resume_keeps_work_paused_by_hand_before_the_halt(): void
    {
        $manual = $this->makeExperiment('executing');
        app(PauseExperimentAction::class)->execute($manual, $this->user->id);
        $manualExecution = $this->makeExecution('paused');

        app(HaltTeamAgentsAction::class)->execute($this->team, $this->user);
        app(ResumeTeamAgentsAction::class)->execute($this->team, $this->user);

        $this->assertSame(ExperimentStatus::Paused, $this->experimentStatus($manual));
        $this->assertSame(CrewExecutionStatus::Paused, $this->executionStatus($manualExecution));
        Bus::assertNotDispatched(ExecuteCrewJob::class);
    }

    public function test_resume_restarts_crew_execution_recorded_during_the_halt(): void
    {
        app(HaltTeamAgentsAction::class)->execute($this->team, $this->user);

        // Paused later by CheckKillSwitch while the team was halted.
        $execution = $this->makeExecution('paused');
        HaltTeamAgentsAction::recordPausedCrewExecution($this->team->id, $execution->id);

        app(ResumeTeamAgentsAction::class)->execute($this->team, $this->user);

        $this->assertSame(CrewExecutionStatus::Executing, $this->executionStatus($execution));
        Bus::assertDispatched(ExecuteCrewJob::class, fn (ExecuteCrewJob $job) => $job->crewExecutionId === $execution->id);
    }

    public function test_resume_when_not_halted_changes_nothing(): void
    {
        $execution = $this->makeExecution('paused');

        $result = app(ResumeTeamAgentsAction::class)->execute($this->team, $this->user);

        $this->assertSame(['was_halted' => false], $result);
        $this->assertSame(CrewExecutionStatus::Paused, $this->executionStatus($execution));
        Bus::assertNotDispatched(ExecuteCrewJob::class);
        $this->assertSame(0, AuditEntry::withoutGlobalScopes()->where('event', 'team.agents_resumed')->count());
    }
}
