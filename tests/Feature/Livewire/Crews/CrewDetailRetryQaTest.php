<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Jobs\RetryCrewFinalQaJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CrewDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Tests\TestCase;

class CrewDetailRetryQaTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Crew $crew;

    private CrewExecution $execution;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);

        [$this->crew, $this->execution] = $this->makeRun();
        Bus::fake();
    }

    public function test_owner_retries_the_quality_check(): void
    {
        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->assertSee('Retry quality check')
            ->assertSeeHtml("retryFinalQa('{$this->execution->id}')")
            ->call('retryFinalQa', $this->execution->id)
            ->assertHasNoErrors()
            ->assertSee('Checking quality')
            // The row polls now; without a key a new run would take over its expanded state.
            ->assertSeeHtml('wire:key="run-'.$this->execution->id.'"')
            ->assertDontSee('Retry quality check')
            ->assertDontSee('QA unavailable');

        Bus::assertDispatched(RetryCrewFinalQaJob::class);
    }

    public function test_no_button_for_a_normal_or_a_failed_run(): void
    {
        foreach ([
            ['status' => CrewExecutionStatus::Completed, 'error_metadata' => null, 'quality_score' => 0.9],
            ['status' => CrewExecutionStatus::Failed, 'error_metadata' => ['qa_error' => ['message' => 'x']], 'quality_score' => null],
        ] as $attributes) {
            $this->execution->update($attributes);

            Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
                ->set('activeTab', 'executions')
                ->assertDontSeeHtml('retryFinalQa(');
        }
    }

    public function test_a_score_of_zero_is_shown(): void
    {
        $this->execution->update(['error_metadata' => null, 'quality_score' => 0.0]);

        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->assertSee('QA: 0%');
    }

    public function test_a_refusal_shows_its_message(): void
    {
        $this->team->forceFill(['agents_halted_at' => now()])->save();

        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->call('retryFinalQa', $this->execution->id)
            ->assertHasErrors('rerun')
            ->assertSee('emergency stop');

        Bus::assertNotDispatched(RetryCrewFinalQaJob::class);
    }

    public function test_viewer_sees_no_button_and_is_forbidden(): void
    {
        $viewer = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer);

        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->assertDontSeeHtml('retryFinalQa(')
            ->call('retryFinalQa', $this->execution->id)
            ->assertForbidden();

        Bus::assertNotDispatched(RetryCrewFinalQaJob::class);
    }

    public function test_run_of_another_crew_is_not_found(): void
    {
        [, $otherExecution] = $this->makeRun();

        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->call('retryFinalQa', $otherExecution->id)
            ->assertNotFound();

        Bus::assertNotDispatched(RetryCrewFinalQaJob::class);
    }

    /** @return array{Crew, CrewExecution} */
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
            'goal' => 'Retry from the page',
            'status' => CrewExecutionStatus::Completed,
            'config_snapshot' => ['process_type' => 'sequential', 'qa_agent' => ['id' => $agent->id]],
            'final_output' => ['result' => 'final'],
            'error_metadata' => ['qa_error' => ['message' => 'timeout']],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);

        return [$crew, $execution];
    }
}
