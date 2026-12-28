<?php

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Actions\AddCrewExecutionNoteAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Mockery\MockInterface;
use Tests\TestCase;

class ExecuteCrewTaskJobOperatorNotesTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    private CrewExecution $execution;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $crew = Crew::factory()->create([
            'team_id' => $this->team->id,
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);
        $this->execution = CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $crew->id,
            'status' => CrewExecutionStatus::Executing,
            'goal' => 'Operator notes',
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'started_at' => now(),
        ]);
    }

    public function test_task_receives_the_notes_in_order_and_records_them(): void
    {
        $task = $this->makeTask(['expected_output' => 'A report']);
        $this->addNote('First note');
        $this->travel(1)->minutes();
        $this->addNote('Second note');

        $input = $this->runJob($task);

        $this->assertSame(['First note', 'Second note'], $input['operator_notes']);
        $this->assertStringContainsString('later notes take precedence', $input['operator_notes_instructions']);
        $this->assertSame(['expected_output' => 'A report'], $input['context']);
        $this->assertEquals(
            ['expected_output' => 'A report', 'operator_notes' => ['First note', 'Second note']],
            $task->fresh()?->input_context,
        );
    }

    public function test_run_without_notes_adds_no_key_and_drops_an_older_value(): void
    {
        $task = $this->makeTask(['expected_output' => 'A report', 'operator_notes' => ['Stale']]);

        $input = $this->runJob($task);

        $this->assertArrayNotHasKey('operator_notes', $input);
        $this->assertArrayNotHasKey('operator_notes_instructions', $input);
        $this->assertSame(['expected_output' => 'A report'], $input['context']);
        $this->assertSame(['expected_output' => 'A report'], $task->fresh()?->input_context);
    }

    public function test_new_attempt_replaces_the_recorded_notes(): void
    {
        $task = $this->makeTask(['operator_notes' => ['Old']]);
        $this->addNote('Current');

        $input = $this->runJob($task);

        $this->assertSame(['Current'], $input['operator_notes']);
        $this->assertSame(['operator_notes' => ['Current']], $task->fresh()?->input_context);
    }

    private function addNote(string $note): void
    {
        app(AddCrewExecutionNoteAction::class)->execute($this->execution, $note, null);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function makeTask(array $context): CrewTaskExecution
    {
        return CrewTaskExecution::create([
            'crew_execution_id' => $this->execution->id,
            'agent_id' => $this->agent->id,
            'title' => 'Task 1',
            'description' => 'Task 1 description',
            'status' => CrewTaskStatus::Assigned,
            'input_context' => $context,
            'depends_on' => [],
            'sort_order' => 1,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function runJob(CrewTaskExecution $task): array
    {
        Bus::fake();

        $seen = [];
        $this->mock(ExecuteAgentAction::class, function (MockInterface $mock) use (&$seen) {
            $mock->shouldReceive('execute')->once()->andReturnUsing(
                function (...$args) use (&$seen) {
                    $seen = $args[1];

                    return ['output' => ['result' => 'ok'], 'execution' => (object) ['cost_credits' => 0]];
                },
            );
        });

        (new ExecuteCrewTaskJob($this->execution->id, $task->id, $this->team->id))
            ->handle(app(ExecuteAgentAction::class));

        $this->assertSame(CrewTaskStatus::Completed, $task->fresh()?->status);

        return $seen;
    }
}
