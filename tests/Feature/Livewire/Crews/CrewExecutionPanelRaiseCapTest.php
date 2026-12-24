<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Services\BudgetCapPermission;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CrewExecutionPanelRaiseCapTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private CrewExecution $execution;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $owner->id]);
        $owner->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner);

        $agent = Agent::factory()->for($this->team)->create();
        $crew = Crew::factory()->for($this->team)->create([
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);
        $this->execution = CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $crew->id,
            'goal' => 'Capped run',
            'status' => CrewExecutionStatus::Failed,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'error_message' => 'Crew run budget exceeded: spent 120 of 100 credits.',
            'error_metadata' => ['reason' => 'run_budget_exceeded', 'spent' => 120, 'cap' => 100],
            'max_credits_per_run' => 100,
            'total_cost_credits' => 120,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);

        // Fake after the fixtures: agent creation queues an unrelated CredentialScanJob.
        Bus::fake();
    }

    public function test_owner_sees_the_form_and_a_higher_cap_resumes_the_run(): void
    {
        Livewire::test(CrewExecutionPanel::class, ['executionId' => $this->execution->id])
            ->assertSeeHtml('wire:submit="raiseCapAndResume"')
            ->assertSeeHtml('min="121"')
            ->assertSee('Raise cap and resume')
            ->set('newRunCap', '300')
            ->call('raiseCapAndResume')
            ->assertHasNoErrors()
            ->assertSet('newRunCap', '')
            ->assertDontSeeHtml('wire:submit="raiseCapAndResume"');

        $fresh = $this->execution->fresh();
        $this->assertSame(CrewExecutionStatus::Executing, $fresh?->status);
        $this->assertSame(300, $fresh->max_credits_per_run);
        Bus::assertDispatched(ExecuteCrewJob::class);
    }

    public function test_member_does_not_see_the_form_and_cannot_call_it(): void
    {
        $member = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($member, ['role' => 'member']);
        $this->actingAs($member);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $this->execution->id])
            ->assertDontSeeHtml('wire:submit="raiseCapAndResume"')
            ->set('newRunCap', '300')
            ->call('raiseCapAndResume')
            ->assertHasErrors('newRunCap')
            ->assertSee(BudgetCapPermission::DENIED_MESSAGE);

        $this->assertUnchanged();
    }

    /** @return array<string, array{string}> */
    public static function invalidCaps(): array
    {
        return [
            'empty' => [''],
            'not an integer' => ['12.5'],
            'too large' => ['2147483648'],
            'not above spent' => ['120'],
        ];
    }

    #[DataProvider('invalidCaps')]
    public function test_invalid_cap_shows_an_error_and_changes_nothing(string $cap): void
    {
        Livewire::test(CrewExecutionPanel::class, ['executionId' => $this->execution->id])
            ->set('newRunCap', $cap)
            ->call('raiseCapAndResume')
            ->assertHasErrors('newRunCap');

        $this->assertUnchanged();
    }

    private function assertUnchanged(): void
    {
        $fresh = $this->execution->fresh();
        $this->assertSame(CrewExecutionStatus::Failed, $fresh?->status);
        $this->assertSame(100, $fresh->max_credits_per_run);
        Bus::assertNothingDispatched();
    }
}
