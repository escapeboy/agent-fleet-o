<?php

declare(strict_types=1);

namespace Tests\Feature\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Actions\TerminateCrewExecutionAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TerminateCrewExecutionActionTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
    }

    /** @return array<string, array{CrewExecutionStatus}> */
    public static function terminable(): array
    {
        return [
            'planning' => [CrewExecutionStatus::Planning],
            'executing' => [CrewExecutionStatus::Executing],
            'paused' => [CrewExecutionStatus::Paused],
        ];
    }

    #[DataProvider('terminable')]
    public function test_terminates_run(CrewExecutionStatus $status): void
    {
        $execution = $this->makeExecution($status, started: true);

        $result = app(TerminateCrewExecutionAction::class)->execute($execution);

        $this->assertSame(CrewExecutionStatus::Terminated, $result->getAttribute('status'));
        $this->assertSame('Terminated by user.', $result->getAttribute('error_message'));
        $this->assertNotNull($result->getAttribute('completed_at'));
        $this->assertGreaterThanOrEqual(59000, $result->getAttribute('duration_ms'));
        $this->assertDatabaseHas('activity_log', ['description' => 'crew.execution_terminated']);
    }

    public function test_duration_is_null_when_run_never_started(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Planning, started: false);

        $result = app(TerminateCrewExecutionAction::class)->execute($execution);

        $this->assertNull($result->getAttribute('duration_ms'));
    }

    public function test_duration_of_an_old_run_is_capped_to_the_integer_column(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Paused, started: true);
        $execution->update(['started_at' => now()->subDays(60)]);

        $result = app(TerminateCrewExecutionAction::class)->execute($execution);

        $this->assertSame(CrewExecutionStatus::Terminated, $result->getAttribute('status'));
        $this->assertSame(2_147_483_647, $result->getAttribute('duration_ms'));
    }

    /** @return array<string, array{CrewExecutionStatus}> */
    public static function ended(): array
    {
        return [
            'completed' => [CrewExecutionStatus::Completed],
            'failed' => [CrewExecutionStatus::Failed],
            'terminated' => [CrewExecutionStatus::Terminated],
        ];
    }

    #[DataProvider('ended')]
    public function test_ended_run_is_rejected_and_unchanged(CrewExecutionStatus $status): void
    {
        $execution = $this->makeExecution($status, started: true);

        try {
            app(TerminateCrewExecutionAction::class)->execute($execution);
            $this->fail('Expected InvalidCrewExecutionStateException.');
        } catch (InvalidCrewExecutionStateException $e) {
            $this->assertStringContainsString($status->value, $e->getMessage());
        }

        $fresh = $execution->fresh();
        $this->assertSame($status, $fresh->getAttribute('status'));
        $this->assertNull($fresh->getAttribute('error_message'));
    }

    public function test_database_status_wins_over_stale_model(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Executing, started: true);
        CrewExecution::whereKey($execution->id)->update(['status' => CrewExecutionStatus::Completed]);

        $this->expectException(InvalidCrewExecutionStateException::class);

        app(TerminateCrewExecutionAction::class)->execute($execution);
    }

    public function test_was_terminated_reads_the_database(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Executing, started: true);
        $this->assertFalse($execution->wasTerminated());

        CrewExecution::whereKey($execution->id)->update(['status' => CrewExecutionStatus::Terminated]);

        $this->assertTrue($execution->wasTerminated());
    }

    private function makeExecution(CrewExecutionStatus $status, bool $started): CrewExecution
    {
        $agent = Agent::factory()->for($this->team)->create();
        $crew = Crew::factory()->for($this->team)->create([
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);

        return CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $crew->id,
            'goal' => 'Terminate the work',
            'status' => $status,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'started_at' => $started ? now()->subMinute() : null,
        ]);
    }
}
