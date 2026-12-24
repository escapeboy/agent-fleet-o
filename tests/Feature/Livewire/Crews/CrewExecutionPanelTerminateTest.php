<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CrewExecutionPanel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class CrewExecutionPanelTerminateTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);
    }

    public function test_terminate_uses_shared_action(): void
    {
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Executing);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->call('terminateExecution')
            ->assertHasNoErrors();

        $fresh = $execution->fresh();
        $this->assertSame(CrewExecutionStatus::Terminated, $fresh?->status);
        $this->assertNotNull($fresh->duration_ms);
    }

    public function test_terminating_completed_run_is_a_no_op(): void
    {
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Completed);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->call('terminateExecution')
            ->assertHasNoErrors();

        $this->assertSame(CrewExecutionStatus::Completed, $execution->fresh()?->status);
    }

    public function test_cannot_terminate_other_team_run(): void
    {
        $otherTeam = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        $execution = $this->makeExecution($otherTeam, CrewExecutionStatus::Executing);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->call('terminateExecution');

        $this->assertSame(
            CrewExecutionStatus::Executing,
            CrewExecution::withoutGlobalScopes()->find($execution->id)?->status,
        );
    }

    public function test_terminate_is_refused_when_edit_content_is_denied(): void
    {
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Executing);
        Gate::define('edit-content', fn () => false);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->call('terminateExecution')
            ->assertForbidden();

        $this->assertSame(CrewExecutionStatus::Executing, $execution->fresh()?->status);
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
            'goal' => 'Panel terminate',
            'status' => $status,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
            'started_at' => now()->subMinute(),
        ]);

        // Fake after the fixtures: agent creation queues an unrelated CredentialScanJob.
        Bus::fake();

        return $execution;
    }
}
