<?php

namespace Tests\Feature\Console;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Jobs\CoordinatorDecisionJob;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Jobs\ValidateCrewTaskJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Crew\Notifications\StuckCrewExecutionNotification;
use App\Domain\Crew\Services\CrewOrchestrator;
use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Infrastructure\AI\Services\ProviderResolver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecoverStalledCrewFlowTest extends TestCase
{
    use RefreshDatabase;

    private QueueFake $queueFake;

    private Team $team;

    private User $creator;

    private User $owner;

    private User $admin;

    private User $member;

    private Agent $agent;

    private Crew $crew;

    protected function setUp(): void
    {
        parent::setUp();

        $this->queueFake = Queue::fake();
        Notification::fake();

        $this->owner = User::factory()->create();
        $this->creator = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->member = User::factory()->create();

        $this->team = Team::factory()->create(['owner_id' => $this->owner->id]);
        $this->team->users()->attach($this->owner, ['role' => TeamRole::Owner->value]);
        $this->team->users()->attach($this->creator, ['role' => TeamRole::Admin->value]);
        $this->team->users()->attach($this->admin, ['role' => TeamRole::Admin->value]);
        $this->team->users()->attach($this->member, ['role' => TeamRole::Member->value]);

        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->crew = Crew::forceCreate([
            'team_id' => $this->team->id,
            'user_id' => $this->creator->id,
            'name' => 'Stall crew',
            'slug' => 'stall-crew-'.bin2hex(random_bytes(3)),
            'description' => 'fixture',
            'process_type' => CrewProcessType::Hierarchical,
            'max_task_iterations' => 3,
            'quality_threshold' => 0.7,
            'status' => CrewStatus::Active,
            'settings' => [],
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);
    }

    public function test_coordinator_stall_redispatches_one_coordinator_job(): void
    {
        $execution = $this->makeExecution();
        $this->makeTask($execution, CrewTaskStatus::Validated);

        $this->failCoordinatorJob($execution);
        $this->assertNotNull($this->runValue($execution, 'stalled_at'));

        $this->runCommand();

        $this->assertCount(1, $this->queueFake->pushed(CoordinatorDecisionJob::class));
        $this->queueFake->assertNotPushed(ExecuteCrewJob::class);
        $this->queueFake->assertNotPushed(ExecuteCrewTaskJob::class);
        $this->assertSame(1, $this->runValue($execution, 'recovery_attempts'));
        $this->assertNull($this->runValue($execution, 'stalled_at'));

        $this->runCommand();
        $this->assertCount(1, $this->queueFake->pushed(CoordinatorDecisionJob::class));
    }

    public function test_qa_stall_redispatches_only_the_quality_check(): void
    {
        $execution = $this->makeExecution();
        $task = $this->makeTask($execution, CrewTaskStatus::Completed, [
            'output' => ['result' => 'done'],
            'completed_at' => now(),
        ]);

        $this->failQaJob($task);
        $this->runCommand();

        $pushed = $this->queueFake->pushed(ValidateCrewTaskJob::class);
        $this->assertCount(1, $pushed);
        /** @var ValidateCrewTaskJob $job */
        $job = $pushed->first();
        $this->assertSame($task->id, $job->taskExecutionId);
        $this->assertSame($execution->id, $job->crewExecutionId);
        $this->queueFake->assertNotPushed(ExecuteCrewTaskJob::class);
        $this->queueFake->assertNotPushed(ExecuteCrewJob::class);
        $this->assertSame(['result' => 'done'], $this->reload($task)->output);
        $this->assertSame(1, $this->reload($task)->recovery_attempts);
        $this->assertNull($this->reload($task)->getAttribute('stalled_at'));
    }

    public function test_synthesis_stall_continues_the_run_after_the_quiet_period(): void
    {
        $execution = $this->makeExecution();
        $this->makeTask($execution, CrewTaskStatus::Validated);
        $last = $this->makeTask($execution, CrewTaskStatus::Validated);

        $this->failQaJob($last);
        $this->runCommand();

        $this->queueFake->assertNotPushed(ExecuteCrewJob::class);
        $this->assertNotNull($this->reload($last)->getAttribute('stalled_at'));

        $this->travel((int) config('crew.recovery.flow_quiet_minutes') + 1)->minutes();
        $this->runCommand();
        $this->runCommand();

        $pushed = $this->queueFake->pushed(ExecuteCrewJob::class);
        $this->assertCount(1, $pushed);
        /** @var ExecuteCrewJob $job */
        $job = $pushed->first();
        $this->assertTrue($job->resume);
        $this->assertSame($execution->id, $job->crewExecutionId);
        $this->queueFake->assertNotPushed(ValidateCrewTaskJob::class);
        $this->queueFake->assertNotPushed(CoordinatorDecisionJob::class);
        $this->assertSame(2, CrewTaskExecution::where('crew_execution_id', $execution->id)->count());
        $this->assertSame(1, $this->runValue($execution, 'recovery_attempts'));
        $this->assertNull($this->reload($last)->getAttribute('stalled_at'));
    }

    public function test_coordinator_and_continuation_markers_queue_one_step_only(): void
    {
        $execution = $this->makeExecution();
        $task = $this->makeTask($execution, CrewTaskStatus::Validated);
        $this->failQaJob($task);
        $this->failCoordinatorJob($execution);

        $this->travel((int) config('crew.recovery.flow_quiet_minutes') + 1)->minutes();
        $this->runCommand();

        $this->assertCount(1, $this->queueFake->pushed(CoordinatorDecisionJob::class));
        $this->queueFake->assertNotPushed(ExecuteCrewJob::class);
        $this->assertNull($this->reload($task)->getAttribute('stalled_at'));
    }

    /** @return array<string, array{string, string}> */
    public static function stalls(): array
    {
        return [
            'coordinator' => ['coordinator', 'coordinator decision'],
            'quality check' => ['qa', 'quality check'],
            'synthesis' => ['synthesis', 'continuing the run'],
        ];
    }

    #[DataProvider('stalls')]
    public function test_stall_at_retry_limit_pauses_and_notifies(string $stall, string $stepName): void
    {
        $max = (int) config('crew.recovery.max_retry_attempts');
        $execution = $this->makeExecution();
        $task = $this->makeTask(
            $execution,
            $stall === 'qa' ? CrewTaskStatus::Completed : CrewTaskStatus::Validated,
        );

        if ($stall === 'coordinator') {
            $this->failCoordinatorJob($execution);
        } else {
            $this->failQaJob($task);
        }

        if ($stall === 'qa') {
            CrewTaskExecution::whereKey($task->id)->update(['recovery_attempts' => $max]);
        } else {
            CrewExecution::whereKey($execution->id)->update(['recovery_attempts' => $max]);
        }

        $this->travel((int) config('crew.recovery.flow_quiet_minutes') + 1)->minutes();
        $this->runCommand();

        $this->queueFake->assertNotPushed(CoordinatorDecisionJob::class);
        $this->queueFake->assertNotPushed(ValidateCrewTaskJob::class);
        $this->queueFake->assertNotPushed(ExecuteCrewJob::class);
        $this->queueFake->assertNotPushed(ExecuteCrewTaskJob::class);
        $this->assertSame(CrewExecutionStatus::Paused, $execution->fresh()?->status);
        $this->assertNull($this->runValue($execution, 'stalled_at'));
        if ($stall !== 'coordinator') {
            $this->assertNotNull($this->reload($task)->getAttribute('stalled_at'));
        }

        foreach ([$this->creator, $this->owner, $this->admin] as $user) {
            Notification::assertSentToTimes($user, StuckCrewExecutionNotification::class, 1);
        }
        Notification::assertNotSentTo($this->member, StuckCrewExecutionNotification::class);
        Notification::assertSentTo(
            $this->creator,
            StuckCrewExecutionNotification::class,
            fn (StuckCrewExecutionNotification $n) => ($n->toArray($this->creator)['stalled_step'] ?? null) === $stepName
                && str_contains($n->toArray($this->creator)['message'], $stepName),
        );

        $rows = UserNotification::withoutGlobalScopes()->where('type', 'crew.stuck')->get();
        $this->assertEqualsCanonicalizing(
            [$this->creator->id, $this->owner->id, $this->admin->id],
            $rows->pluck('user_id')->all(),
        );
        foreach ($rows as $row) {
            $this->assertStringContainsString($stepName, $row->title);
            $this->assertStringContainsString($stepName, $row->body);
        }
    }

    public function test_unmarked_work_is_left_alone(): void
    {
        $execution = $this->makeExecution();
        $task = $this->makeTask($execution, CrewTaskStatus::Completed);

        $this->travel(3)->days();
        $this->runCommand();

        $this->assertNothingQueued();
        $this->assertSame(CrewExecutionStatus::Executing, $execution->fresh()?->status);
        $this->assertSame(CrewTaskStatus::Completed, $this->reload($task)->status);
    }

    public function test_coordinator_marker_is_dropped_when_a_task_is_in_flight(): void
    {
        $execution = $this->makeExecution();
        $this->failCoordinatorJob($execution);
        $this->makeTask($execution, CrewTaskStatus::Assigned);

        $this->runCommand();

        $this->assertNothingQueued();
        $this->assertNull($this->runValue($execution, 'stalled_at'));
        $this->assertSame(0, $this->runValue($execution, 'recovery_attempts'));
    }

    public function test_qa_marker_of_an_older_attempt_is_dropped(): void
    {
        $execution = $this->makeExecution();
        $task = $this->makeTask($execution, CrewTaskStatus::Completed, ['completed_at' => now()]);
        $this->failQaJob($task);
        CrewTaskExecution::whereKey($task->id)->update(['completed_at' => now()->addMinute()]);

        $this->runCommand();

        $this->assertNothingQueued();
        $this->assertNull($this->reload($task)->getAttribute('stalled_at'));
        $this->assertSame(0, $this->reload($task)->recovery_attempts);
    }

    public function test_recovery_can_be_disabled(): void
    {
        config(['crew.recovery.enabled' => false]);
        $execution = $this->makeExecution();
        $this->failCoordinatorJob($execution);

        $this->runCommand();

        $this->assertNothingQueued();
        $this->assertNotNull($this->runValue($execution, 'stalled_at'));
    }

    public function test_coordinator_failure_marks_only_an_idle_executing_run(): void
    {
        $busy = $this->makeExecution();
        $this->makeTask($busy, CrewTaskStatus::Running);
        $paused = $this->makeExecution(CrewExecutionStatus::Paused);
        $idle = $this->makeExecution();

        foreach ([$busy, $paused, $idle] as $execution) {
            $this->failCoordinatorJob($execution);
        }

        $this->assertNull($this->runValue($busy, 'stalled_at'));
        $this->assertNull($this->runValue($paused, 'stalled_at'));
        $this->assertNotNull($this->runValue($idle, 'stalled_at'));
    }

    public function test_qa_failure_does_not_mark_a_newer_attempt(): void
    {
        $execution = $this->makeExecution();
        $assigned = $this->makeTask($execution, CrewTaskStatus::Assigned);
        $running = $this->makeTask($execution, CrewTaskStatus::Running);
        $terminated = $this->makeTask($this->makeExecution(CrewExecutionStatus::Terminated), CrewTaskStatus::Completed);
        $paused = $this->makeTask($this->makeExecution(CrewExecutionStatus::Paused), CrewTaskStatus::Completed);

        foreach ([$assigned, $running, $terminated, $paused] as $task) {
            $this->failQaJob($task);
        }

        $this->assertNull($this->reload($assigned)->getAttribute('stalled_at'));
        $this->assertNull($this->reload($running)->getAttribute('stalled_at'));
        $this->assertNull($this->reload($terminated)->getAttribute('stalled_at'));
        $this->assertNotNull($this->reload($paused)->getAttribute('stalled_at'));
    }

    public function test_successful_delegation_resets_the_recovery_attempts(): void
    {
        $execution = $this->makeExecution();
        CrewExecution::whereKey($execution->id)->update(['recovery_attempts' => 2]);

        $this->handleCoordinatorJob(
            $execution,
            '{"action":"delegate","task":{"title":"Next","description":"More"},"assigned_to":"self"}',
        );

        $this->queueFake->assertPushed(ExecuteCrewTaskJob::class);
        $this->assertSame(0, $this->runValue($execution, 'recovery_attempts'));
    }

    public function test_complete_decision_keeps_the_recovery_attempts(): void
    {
        $execution = $this->makeExecution();
        CrewExecution::whereKey($execution->id)->update(['recovery_attempts' => 2]);
        $this->mock(CrewOrchestrator::class, function (MockInterface $mock) {
            $mock->shouldReceive('synthesizeAndComplete')->once();
        });

        $this->handleCoordinatorJob($execution, '{"action":"complete","summary":"done"}');

        $this->assertSame(2, $this->runValue($execution, 'recovery_attempts'));
    }

    private function handleCoordinatorJob(CrewExecution $execution, string $content): void
    {
        $this->mock(AiGatewayInterface::class, function (MockInterface $mock) use ($content) {
            $mock->shouldReceive('complete')->once()->andReturn(new AiResponseDTO(
                content: $content,
                parsedOutput: null,
                usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
                provider: 'anthropic',
                model: 'test-model',
                latencyMs: 1,
            ));
        });

        (new CoordinatorDecisionJob($execution->id, $this->team->id))
            ->handle(app(AiGatewayInterface::class), app(ProviderResolver::class));
    }

    private function failCoordinatorJob(CrewExecution $execution): void
    {
        (new CoordinatorDecisionJob($execution->id, $this->team->id))->failed(new \RuntimeException('timed out'));
    }

    private function failQaJob(CrewTaskExecution $task): void
    {
        (new ValidateCrewTaskJob($task->crew_execution_id, $task->id, $this->team->id))
            ->failed(new \RuntimeException('timed out'));
    }

    private function makeExecution(CrewExecutionStatus $status = CrewExecutionStatus::Executing): CrewExecution
    {
        return CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'goal' => 'Do the work',
            'status' => $status,
            'config_snapshot' => [
                'process_type' => CrewProcessType::Hierarchical->value,
                'coordinator' => ['id' => $this->agent->id],
                'workers' => [],
            ],
            'coordinator_iterations' => 0,
            'total_cost_credits' => 0,
            'started_at' => now()->subMinutes(30),
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function makeTask(CrewExecution $execution, CrewTaskStatus $status, array $attributes = []): CrewTaskExecution
    {
        $task = CrewTaskExecution::create([
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->agent->id,
            'title' => 'Write the report',
            'description' => 'Summarise the findings',
            'status' => $status,
            'sort_order' => 0,
            'attempt_number' => 1,
            'max_attempts' => 3,
        ]);
        $task->forceFill($attributes)->save();

        return $task;
    }

    private function reload(CrewTaskExecution $task): CrewTaskExecution
    {
        return CrewTaskExecution::query()->findOrFail($task->id);
    }

    private function runValue(CrewExecution $execution, string $column): mixed
    {
        return CrewExecution::withoutGlobalScopes()->findOrFail($execution->id)->getAttribute($column);
    }

    private function assertNothingQueued(): void
    {
        $this->queueFake->assertNotPushed(CoordinatorDecisionJob::class);
        $this->queueFake->assertNotPushed(ValidateCrewTaskJob::class);
        $this->queueFake->assertNotPushed(ExecuteCrewJob::class);
        $this->queueFake->assertNotPushed(ExecuteCrewTaskJob::class);
    }

    private function runCommand(): void
    {
        $this->artisan('tasks:recover-stuck')->assertExitCode(0);
    }
}
