<?php

namespace Tests\Feature\Domain\Shared;

use App\Domain\Agent\Models\Agent;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Actions\HaltTeamAgentsAction;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class HaltTeamAgentsActionTest extends TestCase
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
            'name' => 'Halt Team',
            'slug' => 'halt-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->crew = $this->makeCrew($this->team);
    }

    private function makeCrew(Team $team): Crew
    {
        $agent = Agent::factory()->create(['team_id' => $team->id]);

        return Crew::factory()->create([
            'team_id' => $team->id,
            'user_id' => $this->user->id,
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);
    }

    private function makeExperiment(string $status, ?Team $team = null): Experiment
    {
        return Experiment::create([
            'team_id' => ($team ?? $this->team)->id,
            'user_id' => $this->user->id,
            'title' => 'Experiment '.$status,
            'status' => $status,
            'track' => 'growth',
            'budget_cap_credits' => 0,
            'budget_spent_credits' => 0,
        ]);
    }

    private function makeExecution(string $status, ?Team $team = null, ?Crew $crew = null): CrewExecution
    {
        return CrewExecution::create([
            'team_id' => ($team ?? $this->team)->id,
            'crew_id' => ($crew ?? $this->crew)->id,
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

    public function test_halt_sets_flag_and_pauses_running_work(): void
    {
        $executing = $this->makeExperiment('executing');
        $planningExecution = $this->makeExecution('planning');
        $executingExecution = $this->makeExecution('executing');

        $result = app(HaltTeamAgentsAction::class)->execute($this->team, $this->user, 'Runaway agent');

        $team = Team::withoutGlobalScopes()->findOrFail($this->team->id);
        $this->assertNotNull($team->agents_halted_at);
        $this->assertSame($this->user->id, $team->agents_halted_by_user_id);
        $this->assertTrue($team->isAgentsHalted());
        $this->assertTrue(Team::isHaltedById($this->team->id));

        $fresh = Experiment::withoutGlobalScopes()->findOrFail($executing->id);
        $this->assertSame(ExperimentStatus::Paused, $fresh->status);
        $this->assertSame('executing', $fresh->paused_from_status);

        $this->assertSame(CrewExecutionStatus::Paused, $this->executionStatus($planningExecution));
        $this->assertSame(CrewExecutionStatus::Paused, $this->executionStatus($executingExecution));

        $this->assertFalse($result['already_halted']);
        $this->assertSame(1, $result['paused_experiments']);
        $this->assertSame(2, $result['paused_crew_executions']);
    }

    public function test_halt_leaves_draft_terminal_and_other_team_work_alone(): void
    {
        $draft = $this->makeExperiment('draft');
        $completed = $this->makeExperiment('completed');
        $killed = $this->makeExperiment('killed');
        $failedExecution = $this->makeExecution('failed');
        $completedExecution = $this->makeExecution('completed');

        $otherTeam = Team::factory()->create();
        $otherExperiment = $this->makeExperiment('executing', $otherTeam);
        $otherExecution = $this->makeExecution('executing', $otherTeam, $this->makeCrew($otherTeam));

        app(HaltTeamAgentsAction::class)->execute($this->team, $this->user);

        $this->assertSame(ExperimentStatus::Draft, $this->experimentStatus($draft));
        $this->assertSame(ExperimentStatus::Completed, $this->experimentStatus($completed));
        $this->assertSame(ExperimentStatus::Killed, $this->experimentStatus($killed));
        $this->assertSame(CrewExecutionStatus::Failed, $this->executionStatus($failedExecution));
        $this->assertSame(CrewExecutionStatus::Completed, $this->executionStatus($completedExecution));

        $this->assertSame(ExperimentStatus::Executing, $this->experimentStatus($otherExperiment));
        $this->assertSame(CrewExecutionStatus::Executing, $this->executionStatus($otherExecution));
        $this->assertFalse(Team::isHaltedById($otherTeam->id));
    }

    public function test_halt_writes_audit_entry_with_reason_and_ids(): void
    {
        $experiment = $this->makeExperiment('executing');
        $execution = $this->makeExecution('executing');

        app(HaltTeamAgentsAction::class)->execute($this->team, $this->user, 'Runaway agent');

        $entry = AuditEntry::withoutGlobalScopes()
            ->where('team_id', $this->team->id)
            ->where('event', 'team.agents_halted')
            ->sole();

        $this->assertSame($this->user->id, $entry->user_id);
        $this->assertSame('team', $entry->subject_type);
        $this->assertSame($this->team->id, $entry->subject_id);
        $this->assertNotNull($entry->ocsf_class_uid);
        /** @var array<string, mixed> $properties */
        $properties = $entry->getAttribute('properties');
        $this->assertSame('Runaway agent', $properties['reason']);
        $this->assertSame([$experiment->id], $properties['paused_experiment_ids']);
        $this->assertSame([$execution->id], $properties['paused_crew_execution_ids']);
    }

    public function test_halt_again_returns_already_halted_without_changes(): void
    {
        app(HaltTeamAgentsAction::class)->execute($this->team, $this->user);
        $haltedAt = Team::withoutGlobalScopes()->findOrFail($this->team->id)->agents_halted_at;

        $later = $this->makeExperiment('executing');

        $this->travel(5)->minutes();
        $result = app(HaltTeamAgentsAction::class)->execute($this->team, $this->user);

        $this->assertSame(['already_halted' => true], $result);
        $this->assertSame(ExperimentStatus::Executing, $this->experimentStatus($later));
        $this->assertEquals($haltedAt, Team::withoutGlobalScopes()->findOrFail($this->team->id)->agents_halted_at);
        $this->assertSame(1, AuditEntry::withoutGlobalScopes()->where('event', 'team.agents_halted')->count());
    }

    public function test_is_halted_by_id_is_false_for_unknown_or_null_team(): void
    {
        $this->assertFalse(Team::isHaltedById(null));
        $this->assertFalse(Team::isHaltedById($this->team->id));
    }
}
