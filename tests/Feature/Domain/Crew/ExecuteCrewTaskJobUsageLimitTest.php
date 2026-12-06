<?php

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Services\ClaudeSessionContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * A crew task whose Claude Code agent hit its usage limit waits for the reset
 * (task back to Assigned, delayed fresh job) instead of failing.
 */
class ExecuteCrewTaskJobUsageLimitTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    private Crew $crew;

    protected function setUp(): void
    {
        parent::setUp();

        $now = CarbonImmutable::parse('2026-01-10 10:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        Carbon::setTestNow($now);

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Usage Limit Team',
            'slug' => 'usage-limit-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);

        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->crew = Crew::factory()->create([
            'team_id' => $this->team->id,
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_usage_limit_puts_task_back_and_queues_delayed_job(): void
    {
        $task = $this->makeTask();
        $resetsAt = CarbonImmutable::now()->addHours(2);

        $this->runJob($task, function () use ($resetsAt) {
            $context = app(ClaudeSessionContext::class);
            $context->record('S1', 'H1');
            $context->recordRateLimit($resetsAt);

            return $this->failedResult();
        });

        $fresh = $task->fresh();
        $this->assertSame(CrewTaskStatus::Assigned, $fresh?->status);
        $this->assertNull($fresh->started_at);
        $this->assertStringContainsString('Waiting for Claude Code usage limit reset until 12:01 UTC (2026-01-10)', (string) $fresh->error_message);
        $this->assertSame('S1', $fresh->claude_session_id);
        $this->assertSame('H1', $fresh->claude_session_hash);
        $this->assertSame(1, $fresh->attempt_number);

        Bus::assertDispatched(ExecuteCrewTaskJob::class, function (ExecuteCrewTaskJob $job) use ($task) {
            return $job->taskExecutionId === $task->id
                && $job->crewExecutionId === $task->crew_execution_id
                && $job->teamId === $this->team->id
                && $job->limitWaits === 1
                && $job->delay === 2 * 3600 + ExecuteCrewTaskJob::LIMIT_RESET_BUFFER_SECONDS;
        });
    }

    public function test_unknown_reset_time_uses_default_wait(): void
    {
        $task = $this->makeTask();

        $this->runJob($task, function () {
            app(ClaudeSessionContext::class)->recordRateLimit(null);

            return $this->failedResult();
        });

        $this->assertSame(CrewTaskStatus::Assigned, $task->fresh()?->status);
        Bus::assertDispatched(ExecuteCrewTaskJob::class, fn (ExecuteCrewTaskJob $job) => $job->delay === ExecuteCrewTaskJob::DEFAULT_LIMIT_WAIT_SECONDS);
    }

    public function test_far_reset_time_is_capped(): void
    {
        $task = $this->makeTask();

        $this->runJob($task, function () {
            app(ClaudeSessionContext::class)->recordRateLimit(CarbonImmutable::now()->addDays(9));

            return $this->failedResult();
        });

        Bus::assertDispatched(ExecuteCrewTaskJob::class, fn (ExecuteCrewTaskJob $job) => $job->delay === ExecuteCrewTaskJob::MAX_LIMIT_WAIT_SECONDS);
    }

    public function test_max_waits_fails_task_as_before(): void
    {
        $task = $this->makeTask();

        $this->runJob($task, function () {
            app(ClaudeSessionContext::class)->recordRateLimit(CarbonImmutable::now()->addHour());

            return $this->failedResult();
        }, ExecuteCrewTaskJob::MAX_LIMIT_WAITS);

        $fresh = $task->fresh();
        $this->assertSame(CrewTaskStatus::Failed, $fresh?->status);
        $this->assertSame('Usage limit reached', $fresh->error_message);
        Bus::assertNotDispatched(ExecuteCrewTaskJob::class);
    }

    public function test_other_failure_still_fails_task(): void
    {
        $task = $this->makeTask();

        $this->runJob($task, fn () => $this->failedResult());

        $fresh = $task->fresh();
        $this->assertSame(CrewTaskStatus::Failed, $fresh?->status);
        $this->assertSame('Usage limit reached', $fresh->error_message);
        Bus::assertNotDispatched(ExecuteCrewTaskJob::class);
    }

    public function test_fallback_output_completes_task_normally(): void
    {
        $task = $this->makeTask();

        $this->runJob($task, function () {
            app(ClaudeSessionContext::class)->recordRateLimit(CarbonImmutable::now()->addHour());

            return ['output' => ['result' => 'from fallback'], 'execution' => (object) ['cost_credits' => 0]];
        });

        $fresh = $task->fresh();
        $this->assertSame(CrewTaskStatus::Completed, $fresh?->status);
        $this->assertNull($fresh->error_message);
        Bus::assertNotDispatched(ExecuteCrewTaskJob::class);
    }

    /**
     * @return array{output: null, execution: object}
     */
    private function failedResult(): array
    {
        return ['output' => null, 'execution' => (object) ['cost_credits' => 0, 'error_message' => 'Usage limit reached']];
    }

    private function makeTask(): CrewTaskExecution
    {
        $execution = CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'status' => CrewExecutionStatus::Executing,
            'goal' => 'Test usage limit',
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'started_at' => now(),
        ]);

        // No orchestrator retry, so a failure stays Failed and queues nothing.
        return CrewTaskExecution::create([
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->agent->id,
            'title' => 'Task 1',
            'description' => 'Task 1 description',
            'status' => CrewTaskStatus::Assigned,
            'depends_on' => [],
            'sort_order' => 1,
            'attempt_number' => 1,
            'max_attempts' => 1,
        ]);
    }

    private function runJob(CrewTaskExecution $task, callable $execute, int $limitWaits = 0): void
    {
        $this->mock(ExecuteAgentAction::class, function (MockInterface $mock) use ($execute) {
            $mock->shouldReceive('execute')->once()->andReturnUsing(
                fn (...$args) => $execute($args),
            );
        });

        $job = new ExecuteCrewTaskJob(
            crewExecutionId: $task->crew_execution_id,
            taskExecutionId: $task->id,
            teamId: $this->team->id,
            limitWaits: $limitWaits,
        );

        Bus::fake();

        $job->handle(app(ExecuteAgentAction::class));
    }
}
