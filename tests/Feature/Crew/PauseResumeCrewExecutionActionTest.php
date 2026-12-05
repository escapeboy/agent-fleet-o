<?php

declare(strict_types=1);

namespace Tests\Feature\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Actions\PauseCrewExecutionAction;
use App\Domain\Crew\Actions\ResumeCrewExecutionAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PauseResumeCrewExecutionActionTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    /** @return array<string, array{CrewExecutionStatus}> */
    public static function pausableStatuses(): array
    {
        return [
            'planning' => [CrewExecutionStatus::Planning],
            'executing' => [CrewExecutionStatus::Executing],
        ];
    }

    /** @return array<string, array{CrewExecutionStatus}> */
    public static function nonPausableStatuses(): array
    {
        return [
            'paused' => [CrewExecutionStatus::Paused],
            'completed' => [CrewExecutionStatus::Completed],
            'terminated' => [CrewExecutionStatus::Terminated],
        ];
    }

    /** @return array<string, array{CrewExecutionStatus}> */
    public static function nonResumableStatuses(): array
    {
        return [
            'executing' => [CrewExecutionStatus::Executing],
            'completed' => [CrewExecutionStatus::Completed],
        ];
    }

    #[DataProvider('pausableStatuses')]
    public function test_pause_moves_active_run_to_paused(CrewExecutionStatus $status): void
    {
        $execution = $this->makeExecution($status);

        $result = app(PauseCrewExecutionAction::class)->execute($execution);

        $this->assertSame(CrewExecutionStatus::Paused, $result->status);
        $this->assertSame(CrewExecutionStatus::Paused, $execution->fresh()?->status);
        Bus::assertNothingDispatched();
    }

    #[DataProvider('nonPausableStatuses')]
    public function test_pause_rejects_non_active_run(CrewExecutionStatus $status): void
    {
        $execution = $this->makeExecution($status);

        try {
            app(PauseCrewExecutionAction::class)->execute($execution);
            $this->fail('Expected InvalidCrewExecutionStateException');
        } catch (InvalidCrewExecutionStateException $e) {
            $this->assertStringContainsString("Cannot pause execution in status '{$status->value}'", $e->getMessage());
        }

        $this->assertSame($status, $execution->fresh()?->status);
        Bus::assertNothingDispatched();
    }

    public function test_resume_moves_paused_run_to_executing_and_queues_job(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Paused);

        $result = app(ResumeCrewExecutionAction::class)->execute($execution);

        $this->assertSame(CrewExecutionStatus::Executing, $result->status);
        $this->assertSame(CrewExecutionStatus::Executing, $execution->fresh()?->status);
        Bus::assertDispatched(
            ExecuteCrewJob::class,
            fn (ExecuteCrewJob $job) => $job->crewExecutionId === $execution->id && $job->resume === true,
        );
    }

    #[DataProvider('nonResumableStatuses')]
    public function test_resume_rejects_non_paused_run(CrewExecutionStatus $status): void
    {
        $execution = $this->makeExecution($status);

        try {
            app(ResumeCrewExecutionAction::class)->execute($execution);
            $this->fail('Expected InvalidCrewExecutionStateException');
        } catch (InvalidCrewExecutionStateException $e) {
            $this->assertStringContainsString("Cannot resume execution in status '{$status->value}'", $e->getMessage());
        }

        $this->assertSame($status, $execution->fresh()?->status);
        Bus::assertNotDispatched(ExecuteCrewJob::class);
    }

    public function test_pause_uses_current_database_status_not_stale_model(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Executing);
        CrewExecution::withoutGlobalScopes()->whereKey($execution->id)
            ->update(['status' => CrewExecutionStatus::Completed]);

        $this->expectException(InvalidCrewExecutionStateException::class);

        try {
            app(PauseCrewExecutionAction::class)->execute($execution);
        } finally {
            $this->assertSame(CrewExecutionStatus::Completed, $execution->fresh()?->status);
        }
    }

    private function makeExecution(CrewExecutionStatus $status): CrewExecution
    {
        $agent = Agent::factory()->for($this->team)->create();
        $crew = Crew::factory()->for($this->team)->create([
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);

        $execution = CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $crew->id,
            'goal' => 'Pause and resume the work',
            'status' => $status,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);

        // Fake after the fixtures: agent creation queues an unrelated CredentialScanJob.
        Bus::fake();

        return $execution;
    }
}
