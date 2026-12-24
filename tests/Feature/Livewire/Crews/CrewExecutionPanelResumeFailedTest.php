<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Models\CreditLedger;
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

class CrewExecutionPanelResumeFailedTest extends TestCase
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

    public function test_failed_run_shows_resume_and_resumes_it(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Failed, CrewProcessType::Sequential);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->assertSeeHtml('wire:click="resumeFailedExecution"')
            ->call('resumeFailedExecution')
            ->assertHasNoErrors();

        $this->assertSame(CrewExecutionStatus::Executing, $execution->fresh()?->status);
        Bus::assertDispatched(
            ExecuteCrewJob::class,
            fn (ExecuteCrewJob $job) => $job->crewExecutionId === $execution->id && $job->resume === true,
        );
    }

    public function test_completed_run_hides_resume_and_call_is_a_no_op(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Completed, CrewProcessType::Sequential);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->assertDontSeeHtml('wire:click="resumeFailedExecution"')
            ->call('resumeFailedExecution')
            ->assertHasNoErrors();

        $this->assertSame(CrewExecutionStatus::Completed, $execution->fresh()?->status);
        Bus::assertNothingDispatched();
    }

    public function test_failed_chat_room_run_hides_resume(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Failed, CrewProcessType::ChatRoom);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->assertDontSeeHtml('wire:click="resumeFailedExecution"')
            ->call('resumeFailedExecution')
            ->assertHasNoErrors();

        $this->assertSame(CrewExecutionStatus::Failed, $execution->fresh()?->status);
        Bus::assertNothingDispatched();
    }

    public function test_cannot_resume_other_team_failed_run(): void
    {
        $otherOwner = User::factory()->create();
        $otherTeam = Team::factory()->create(['owner_id' => $otherOwner->id]);
        $execution = $this->makeExecution(CrewExecutionStatus::Failed, CrewProcessType::Sequential, $otherTeam);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->call('resumeFailedExecution');

        $this->assertSame(
            CrewExecutionStatus::Failed,
            CrewExecution::withoutGlobalScopes()->find($execution->id)?->status,
        );
        Bus::assertNothingDispatched();
    }

    public function test_failed_run_shows_its_error_message(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Failed, CrewProcessType::Sequential);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->assertSee('Worker crashed');
    }

    public function test_resume_is_hidden_while_credits_are_empty_and_shown_after_top_up(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Failed, CrewProcessType::Sequential);
        $this->addLedgerEntry('purchase', 10, 10);
        $this->addLedgerEntry('deduction', 10, 0);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->assertDontSeeHtml('wire:click="resumeFailedExecution"');

        $this->addLedgerEntry('purchase', 50, 50);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->assertSeeHtml('wire:click="resumeFailedExecution"');
    }

    private function addLedgerEntry(string $type, int $amount, int $balanceAfter): void
    {
        CreditLedger::create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'type' => $type,
            'amount' => $amount,
            'balance_after' => $balanceAfter,
            'description' => $type,
        ]);
    }

    private function makeExecution(CrewExecutionStatus $status, CrewProcessType $processType, ?Team $team = null): CrewExecution
    {
        $team ??= $this->team;
        $agent = Agent::factory()->for($team)->create();
        $crew = Crew::factory()->for($team)->create([
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);

        $execution = CrewExecution::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'crew_id' => $crew->id,
            'goal' => 'Panel resume failed run',
            'status' => $status,
            'config_snapshot' => ['process_type' => $processType->value],
            'error_message' => $status === CrewExecutionStatus::Failed ? 'Worker crashed' : null,
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);

        // Fake after the fixtures: agent creation queues an unrelated CredentialScanJob.
        Bus::fake();

        return $execution;
    }
}
