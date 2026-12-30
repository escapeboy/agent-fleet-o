<?php

declare(strict_types=1);

namespace Tests\Feature\Crew;

use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Crew\Actions\RerunCrewTaskAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Domain\Website\Models\Website;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RerunCrewTaskActionTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
        $this->agent = Agent::factory()->for($this->team)->create();
    }

    public function test_rerun_resets_the_task_and_its_dependents_only(): void
    {
        $execution = $this->makeExecution([
            'final_output' => ['result' => 'old final'],
            'quality_score' => 0.9,
            'total_cost_credits' => 40,
            'duration_ms' => 5000,
            'completed_at' => now(),
            'error_metadata' => ['qa_error' => ['message' => 'x'], 'qa_retry' => ['token' => 't'], 'other' => 'kept'],
        ]);
        $a = $this->makeTask($execution, 'A', 0);
        $b = $this->makeTask($execution, 'B', 1, ['depends_on' => [$a->id]]);
        $c = $this->makeTask($execution, 'C', 2, ['depends_on' => [$b->id]]);
        $d = $this->makeTask($execution, 'D', 3);
        Bus::fake();

        $rerunnable = app(RerunCrewTaskAction::class)->rerunnableTasks($execution);
        $this->assertSame([$a->id => 2, $b->id => 1, $c->id => 0, $d->id => 0], $rerunnable);

        $result = app(RerunCrewTaskAction::class)->execute($execution, $a->id);

        $this->assertSame(CrewExecutionStatus::Executing, $result->status);
        $this->assertSame(['result' => 'old final'], $result->final_output);
        $this->assertSame(0.9, $result->quality_score);
        $this->assertSame(40, $result->total_cost_credits);
        $this->assertNull($result->completed_at);
        $this->assertNull($result->duration_ms);
        $this->assertNotNull($result->started_at);
        $metadata = $result->getAttribute('error_metadata');
        $this->assertIsArray($metadata);
        $this->assertArrayNotHasKey('qa_error', $metadata);
        $this->assertArrayNotHasKey('qa_retry', $metadata);
        $this->assertSame('kept', $metadata['other']);
        $this->assertSame($a->id, $metadata['task_rerun']['task_id']);
        $this->assertSame([$a->id, $b->id, $c->id], $metadata['task_rerun']['reset_task_ids']);

        foreach ([[$a, CrewTaskStatus::Pending], [$b, CrewTaskStatus::Blocked], [$c, CrewTaskStatus::Blocked]] as [$task, $status]) {
            $task = $this->reload($task);
            $this->assertSame($status, $task->status);
            $this->assertNull($task->output);
            $this->assertNull($task->qa_feedback);
            $this->assertNull($task->qa_score);
            $this->assertNull($task->claude_session_id);
            $this->assertNull($task->claude_session_hash);
            $this->assertNull($task->started_at);
            $this->assertNull($task->completed_at);
            $this->assertNull($task->duration_ms);
            $this->assertSame(1, $task->attempt_number);
            $this->assertSame(7, $task->cost_credits);
        }

        $d = $this->reload($d);
        $this->assertSame(CrewTaskStatus::Validated, $d->status);
        $this->assertSame(['result' => 'D output'], $d->output);
        $this->assertSame('session', $d->claude_session_id);

        Bus::assertDispatchedTimes(ExecuteCrewJob::class, 1);
        Bus::assertDispatched(
            ExecuteCrewJob::class,
            fn (ExecuteCrewJob $job) => $job->crewExecutionId === $execution->id && $job->resume === true,
        );
    }

    public function test_rerun_of_a_middle_task_keeps_upstream_and_refreshes_dependency_outputs(): void
    {
        $execution = $this->makeExecution();
        $a = $this->makeTask($execution, 'A', 0);
        $b = $this->makeTask($execution, 'B', 1, [
            'depends_on' => [$a->id],
            'input_context' => ['expected_output' => 'x', 'dependency_outputs' => ['A' => ['result' => 'stale']]],
        ]);
        $c = $this->makeTask($execution, 'C', 2, [
            'depends_on' => [$b->id],
            'input_context' => ['expected_output' => 'y', 'dependency_outputs' => ['B' => ['result' => 'stale']]],
        ]);
        Bus::fake();

        app(RerunCrewTaskAction::class)->execute($execution, $b->id);

        $a = $this->reload($a);
        $this->assertSame(CrewTaskStatus::Validated, $a->status);
        $this->assertSame(['result' => 'A output'], $a->output);

        $b = $this->reload($b);
        $this->assertSame(CrewTaskStatus::Pending, $b->status);
        $rerunId = data_get($b->getAttribute('input_context'), 'rerun_id');
        $this->assertIsString($rerunId);
        $this->assertEquals(
            ['expected_output' => 'x', 'dependency_outputs' => ['A' => ['result' => 'A output']], 'rerun_id' => $rerunId],
            $b->input_context,
        );

        $c = $this->reload($c);
        $this->assertSame(CrewTaskStatus::Blocked, $c->status);
        $this->assertEquals(['expected_output' => 'y', 'rerun_id' => $rerunId], $c->input_context);
    }

    public function test_every_rerun_changes_the_prompt_context_so_no_stored_answer_is_replayed(): void
    {
        $execution = $this->makeExecution();
        $a = $this->makeTask($execution, 'A', 0, ['input_context' => ['expected_output' => 'x']]);
        Bus::fake();

        app(RerunCrewTaskAction::class)->execute($execution, $a->id);
        $first = $this->reload($a)->getAttribute('input_context');

        $this->updateTask($execution, 'A', ['status' => CrewTaskStatus::Validated, 'output' => ['result' => 'A output']]);
        $execution->update(['status' => CrewExecutionStatus::Completed]);
        app(RerunCrewTaskAction::class)->execute($execution, $a->id);
        $second = $this->reload($a)->getAttribute('input_context');

        $this->assertNotEquals(['expected_output' => 'x'], $first);
        $this->assertNotEquals($first, $second);
    }

    /** @return array<string, array{Closure}> */
    public static function refusals(): array
    {
        $run = fn (array $attributes) => [function (self $test, CrewExecution $execution) use ($attributes): void {
            $execution->forceFill($attributes)->save();
        }];

        return [
            'failed' => $run(['status' => CrewExecutionStatus::Failed]),
            'paused' => $run(['status' => CrewExecutionStatus::Paused]),
            'executing' => $run(['status' => CrewExecutionStatus::Executing]),
            'hierarchical' => $run(['config_snapshot' => ['process_type' => CrewProcessType::Hierarchical->value]]),
            'adversarial' => $run(['config_snapshot' => ['process_type' => CrewProcessType::Adversarial->value]]),
            'fanout' => $run(['config_snapshot' => ['process_type' => CrewProcessType::Fanout->value]]),
            'chat room' => $run(['config_snapshot' => ['process_type' => CrewProcessType::ChatRoom->value]]),
            'credit cap reached' => $run(['max_credits_per_run' => 10, 'total_cost_credits' => 10]),
            'no team credits' => [fn (self $test) => $test->exhaustCredits()],
            'experiment run' => [fn (self $test, CrewExecution $execution) => $test->linkExperiment($execution)],
            'website run' => [fn (self $test, CrewExecution $execution) => $test->linkWebsite($execution)],
            'deleted crew' => [fn (self $test, CrewExecution $execution) => Crew::withoutGlobalScopes()->findOrFail($execution->crew_id)->delete()],
            'task without agent' => [fn (self $test, CrewExecution $execution) => $test->updateTask($execution, 'B', ['agent_id' => null])],
            'unfinished task outside the set' => [fn (self $test, CrewExecution $execution) => $test->updateTask($execution, 'D', ['status' => CrewTaskStatus::Pending])],
            'failed upstream of a dependent' => [fn (self $test, CrewExecution $execution) => $test->failOtherDependency($execution)],
            'disabled agent' => [fn (self $test) => $test->agent->update(['status' => AgentStatus::Disabled])],
            'disabled agent of a dependent' => [fn (self $test, CrewExecution $execution) => $test->updateTask($execution, 'B', [
                'agent_id' => Agent::factory()->for($test->team)->disabled()->create()->id,
            ])],
            'agent budget cap reached' => [fn (self $test) => $test->agent->forceFill(['budget_cap_credits' => 0])->save()],
            'member credit limit reached' => [fn (self $test, CrewExecution $execution) => CrewMember::factory()->create([
                'crew_id' => $execution->crew_id,
                'agent_id' => $test->agent->id,
                'config' => ['max_credits' => 21],
            ])],
            'qa agent gone' => $run(['config_snapshot' => [
                'process_type' => CrewProcessType::Parallel->value,
                'qa_agent' => ['id' => '01900000-0000-7000-8000-000000000000'],
            ]]),
            'self-claim with a disabled first worker' => [fn (self $test, CrewExecution $execution) => $execution->forceFill(['config_snapshot' => [
                'process_type' => CrewProcessType::SelfClaim->value,
                'workers' => [
                    ['id' => Agent::factory()->for($test->team)->disabled()->create()->id],
                    ['id' => $test->agent->id],
                ],
            ]])->save()],
            'running target' => [fn (self $test, CrewExecution $execution) => $test->updateTask($execution, 'A', ['status' => CrewTaskStatus::Running])],
        ];
    }

    #[DataProvider('refusals')]
    public function test_refuses_and_changes_nothing(Closure $arrange): void
    {
        $execution = $this->makeExecution();
        $a = $this->makeTask($execution, 'A', 0);
        $this->makeTask($execution, 'B', 1, ['depends_on' => [$a->id]]);
        $this->makeTask($execution, 'D', 2);
        $arrange($this, $execution);
        $before = $this->snapshot($execution);
        Bus::fake();

        $this->assertArrayNotHasKey($a->id, app(RerunCrewTaskAction::class)->rerunnableTasks($execution->refresh()));

        $this->assertRefused($execution, $a->id);
        $this->assertSame($before, $this->snapshot($execution));
    }

    public function test_refuses_a_task_of_another_run(): void
    {
        $execution = $this->makeExecution();
        $this->makeTask($execution, 'A', 0);
        $other = $this->makeExecution();
        $foreign = $this->makeTask($other, 'A', 0);
        $before = $this->snapshot($execution);
        Bus::fake();

        $this->assertRefused($execution, $foreign->id);
        $this->assertSame($before, $this->snapshot($execution));
        $this->assertSame(CrewTaskStatus::Validated, $this->reload($foreign)->status);
    }

    public function test_second_call_with_a_stale_completed_model_is_refused(): void
    {
        $execution = $this->makeExecution();
        $a = $this->makeTask($execution, 'A', 0);
        $stale = CrewExecution::query()->findOrFail($execution->id);
        Bus::fake();

        app(RerunCrewTaskAction::class)->execute($execution, $a->id);
        $this->assertSame(CrewExecutionStatus::Completed, $stale->status);
        $this->assertRefused($stale, $a->id, expectNoJobs: false);

        Bus::assertDispatchedTimes(ExecuteCrewJob::class, 1);
    }

    public function exhaustCredits(): void
    {
        foreach ([['purchase', 10], ['deduction', 0]] as [$type, $balanceAfter]) {
            CreditLedger::create([
                'team_id' => $this->team->id,
                'user_id' => $this->team->owner_id,
                'type' => $type,
                'amount' => 10,
                'balance_after' => $balanceAfter,
                'description' => $type,
            ]);
        }
    }

    public function linkExperiment(CrewExecution $execution): void
    {
        $experiment = Experiment::factory()->create(['team_id' => $this->team->id]);
        $execution->forceFill(['experiment_id' => $experiment->id])->save();
    }

    public function linkWebsite(CrewExecution $execution): void
    {
        Website::create([
            'team_id' => $this->team->id,
            'name' => 'Site',
            'slug' => 'site',
            'status' => 'draft',
            'settings' => [],
            'crew_execution_id' => $execution->id,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    public function updateTask(CrewExecution $execution, string $title, array $attributes): void
    {
        CrewTaskExecution::query()
            ->where('crew_execution_id', $execution->id)
            ->where('title', $title)
            ->firstOrFail()
            ->forceFill($attributes)
            ->save();
    }

    public function failOtherDependency(CrewExecution $execution): void
    {
        $failed = $this->makeTask($execution, 'E', 3, ['status' => CrewTaskStatus::QaFailed]);
        $a = CrewTaskExecution::query()->where('crew_execution_id', $execution->id)->where('title', 'A')->firstOrFail();
        $this->updateTask($execution, 'B', ['depends_on' => [$a->id, $failed->id]]);
    }

    private function assertRefused(CrewExecution $execution, string $taskId, bool $expectNoJobs = true): void
    {
        try {
            app(RerunCrewTaskAction::class)->execute($execution, $taskId);
            $this->fail('Expected InvalidCrewExecutionStateException');
        } catch (InvalidCrewExecutionStateException $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        if ($expectNoJobs) {
            Bus::assertNothingDispatched();
        }
    }

    /** @return array<int, mixed> */
    private function snapshot(CrewExecution $execution): array
    {
        return [
            CrewExecution::withoutGlobalScopes()->findOrFail($execution->id)->getAttributes(),
            CrewTaskExecution::query()->where('crew_execution_id', $execution->id)
                ->orderBy('sort_order')->get()
                ->map(fn (CrewTaskExecution $task) => $task->getAttributes())->all(),
        ];
    }

    /** @param  array<string, mixed>  $attributes */
    private function makeExecution(array $attributes = []): CrewExecution
    {
        $crew = Crew::factory()->for($this->team)->create([
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);

        $execution = CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $crew->id,
            'goal' => 'Re-run one task',
            'status' => CrewExecutionStatus::Completed,
            'config_snapshot' => ['process_type' => CrewProcessType::Parallel->value],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);

        if ($attributes !== []) {
            $execution->forceFill($attributes)->save();
        }

        return $execution;
    }

    /** @param  array<string, mixed>  $attributes */
    private function makeTask(CrewExecution $execution, string $title, int $sortOrder, array $attributes = []): CrewTaskExecution
    {
        $task = new CrewTaskExecution;
        $task->forceFill(array_merge([
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->agent->id,
            'title' => $title,
            'description' => 'Do part of the work',
            'status' => CrewTaskStatus::Validated,
            'input_context' => [],
            'output' => ['result' => "{$title} output"],
            'qa_feedback' => ['feedback' => 'ok'],
            'qa_score' => 0.8,
            'depends_on' => [],
            'attempt_number' => 2,
            'max_attempts' => 3,
            'sort_order' => $sortOrder,
            'cost_credits' => 7,
            'duration_ms' => 100,
            'started_at' => now(),
            'completed_at' => now(),
            'claude_session_id' => 'session',
            'claude_session_hash' => 'hash',
        ], $attributes))->save();

        return $task;
    }

    private function reload(CrewTaskExecution $task): CrewTaskExecution
    {
        return CrewTaskExecution::query()->findOrFail($task->id);
    }
}
