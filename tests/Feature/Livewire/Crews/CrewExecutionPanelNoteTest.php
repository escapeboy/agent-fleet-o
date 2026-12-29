<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewChatMessage;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CrewExecutionPanel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CrewExecutionPanelNoteTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['name' => 'Olive Operator']);
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
    }

    public function test_submitting_stores_the_note_and_shows_it_with_its_author(): void
    {
        $execution = $this->makeRun(CrewExecutionStatus::Executing);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->set('note', 'Use <b>metric</b> units')
            ->call('addNote')
            ->assertHasNoErrors()
            ->assertSet('note', '')
            ->assertSee('Use <b>metric</b> units')
            ->assertSee('Olive Operator');

        $this->assertSame('Use <b>metric</b> units', CrewChatMessage::query()->sole()->content);
    }

    public function test_empty_and_too_long_text_show_a_validation_error(): void
    {
        $execution = $this->makeRun(CrewExecutionStatus::Executing);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->set('note', '   ')
            ->call('addNote')
            ->assertHasErrors('note')
            ->set('note', str_repeat('a', 2001))
            ->call('addNote')
            ->assertHasErrors('note');

        $this->assertSame(0, CrewChatMessage::query()->count());
    }

    public function test_form_is_shown_for_open_runs_only(): void
    {
        foreach ([CrewExecutionStatus::Executing, CrewExecutionStatus::Paused] as $status) {
            Livewire::test(CrewExecutionPanel::class, ['executionId' => $this->makeRun($status)->id])
                ->assertSeeHtml('wire:submit="addNote"');
        }

        foreach ([CrewExecutionStatus::Completed, CrewExecutionStatus::Failed, CrewExecutionStatus::Terminated] as $status) {
            Livewire::test(CrewExecutionPanel::class, ['executionId' => $this->makeRun($status)->id])
                ->assertDontSeeHtml('wire:submit="addNote"');
        }

        $chatRoom = $this->makeRun(CrewExecutionStatus::Executing, CrewProcessType::ChatRoom);
        Livewire::test(CrewExecutionPanel::class, ['executionId' => $chatRoom->id])
            ->assertDontSeeHtml('wire:submit="addNote"');
    }

    public function test_refused_submit_shows_the_reason_when_the_run_has_ended(): void
    {
        $execution = $this->makeRun(CrewExecutionStatus::Executing);
        $page = Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id]);
        $execution->update(['status' => CrewExecutionStatus::Completed]);

        $page->set('note', 'Too late')
            ->call('addNote')
            ->assertHasErrors('note')
            ->assertDontSeeHtml('wire:submit="addNote"')
            ->assertSee($page->errors()->first('note'));

        $this->assertSame(0, CrewChatMessage::query()->count());
    }

    public function test_other_team_run_takes_no_note(): void
    {
        $otherTeam = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        $execution = $this->makeRun(CrewExecutionStatus::Executing, team: $otherTeam);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->set('note', 'Hello')
            ->call('addNote')
            ->assertSee('Execution not found.');

        $this->assertSame(0, CrewChatMessage::query()->count());
    }

    private function makeRun(
        CrewExecutionStatus $status,
        CrewProcessType $type = CrewProcessType::Sequential,
        ?Team $team = null,
    ): CrewExecution {
        $team ??= $this->team;
        $agent = Agent::factory()->for($team)->create();
        $crew = Crew::factory()->for($team)->create([
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);

        return CrewExecution::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'crew_id' => $crew->id,
            'goal' => 'Panel notes',
            'status' => $status,
            'config_snapshot' => ['process_type' => $type->value],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);
    }
}
