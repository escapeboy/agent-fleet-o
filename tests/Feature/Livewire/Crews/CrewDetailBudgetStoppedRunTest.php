<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CrewDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CrewDetailBudgetStoppedRunTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Crew $crew;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);

        $agent = Agent::factory()->for($this->team)->create();
        $this->crew = Crew::factory()->for($this->team)->create([
            'user_id' => $this->user->id,
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);

        CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'goal' => 'Budget stopped run',
            'status' => CrewExecutionStatus::Failed,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'error_message' => 'Stopped because the credits ran out',
            'error_metadata' => ['reason' => 'team_credits_exhausted', 'balance' => 0],
        ]);

        $this->addLedgerEntry('purchase', 10, 10);
        $this->addLedgerEntry('deduction', 10, 0);
    }

    public function test_shows_the_reason_without_an_error_class(): void
    {
        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->assertSee('Stopped because the credits ran out')
            ->assertDontSeeHtml('wire:click="resumeFailedExecution"');
    }

    public function test_shows_the_budget_reason_instead_of_an_older_exception(): void
    {
        // An earlier crash leaves its exception keys in the metadata of a resumed run.
        CrewExecution::query()->where('crew_id', $this->crew->id)->firstOrFail()->update([
            'error_metadata' => [
                'error_class' => 'RuntimeException',
                'error_message' => 'Old worker crash',
                'reason' => 'team_credits_exhausted',
                'balance' => 0,
            ],
        ]);

        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->assertSee('Stopped because the credits ran out')
            ->assertDontSee('Old worker crash');
    }

    public function test_other_failed_runs_still_show_the_exception_badge(): void
    {
        CrewExecution::query()->where('crew_id', $this->crew->id)->firstOrFail()->update([
            'error_metadata' => ['error_class' => 'RuntimeException', 'error_message' => 'Worker crash'],
        ]);

        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->assertSee('RuntimeException')
            ->assertSee('Worker crash');
    }

    public function test_resume_appears_on_a_fresh_load_once_credits_are_back(): void
    {
        $this->addLedgerEntry('purchase', 50, 50);

        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->assertSeeHtml('wire:click="resumeFailedExecution"')
            ->assertSee('Stopped because the credits ran out');
    }

    public function test_owner_sees_the_raise_cap_form_on_a_capped_run(): void
    {
        $this->makeRunCapped();

        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->assertSeeHtml('wire:name="crews.crew-execution-panel"')
            ->assertSee('Raise cap and resume');
    }

    public function test_member_sees_the_static_list_on_a_capped_run(): void
    {
        $this->makeRunCapped();
        $member = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($member, ['role' => 'member']);
        $this->actingAs($member);

        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->assertDontSeeHtml('wire:name="crews.crew-execution-panel"')
            ->assertDontSee('Raise cap and resume')
            ->assertSee('Capped task')
            ->assertSee('Crew run budget exceeded');
    }

    private function makeRunCapped(): void
    {
        $this->addLedgerEntry('purchase', 50, 50);

        $execution = CrewExecution::query()->where('crew_id', $this->crew->id)->firstOrFail();
        $execution->update([
            'error_message' => 'Crew run budget exceeded: spent 120 of 100 credits.',
            'error_metadata' => ['reason' => 'run_budget_exceeded', 'spent' => 120, 'cap' => 100],
            'max_credits_per_run' => 100,
            'total_cost_credits' => 120,
        ]);

        CrewTaskExecution::create([
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->crew->coordinator_agent_id,
            'title' => 'Capped task',
            'description' => 'Do part of the work',
            'status' => CrewTaskStatus::Failed,
            'input_context' => [],
            'depends_on' => [],
            'attempt_number' => 1,
            'max_attempts' => 3,
            'sort_order' => 0,
        ]);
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
}
