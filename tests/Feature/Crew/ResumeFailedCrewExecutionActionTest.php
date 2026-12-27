<?php

declare(strict_types=1);

namespace Tests\Feature\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Budget\Services\BudgetCapPermission;
use App\Domain\Crew\Actions\ResumeFailedCrewExecutionAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Jobs\ValidateCrewTaskJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ResumeFailedCrewExecutionActionTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private ?Agent $agent = null;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    /** @return array<string, array{CrewExecutionStatus}> */
    public static function nonFailedStatuses(): array
    {
        return [
            'paused' => [CrewExecutionStatus::Paused],
            'executing' => [CrewExecutionStatus::Executing],
            'completed' => [CrewExecutionStatus::Completed],
            'terminated' => [CrewExecutionStatus::Terminated],
        ];
    }

    /** @return array<string, array{string}> */
    public static function nonResumableProcessTypes(): array
    {
        return [
            'chat_room' => [CrewProcessType::ChatRoom->value],
            'fanout' => [CrewProcessType::Fanout->value],
        ];
    }

    public function test_failed_run_resumes_keeping_validated_tasks(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Failed, [
            'error_message' => 'Worker crashed',
            'completed_at' => now(),
            'duration_ms' => 1234,
        ]);
        $validated = $this->makeTask($execution, CrewTaskStatus::Validated, 0, ['output' => ['result' => 'kept']]);
        $failed = $this->makeTask($execution, CrewTaskStatus::Failed, 1, [
            'output' => ['result' => 'broken'],
            'attempt_number' => 3,
            'max_attempts' => 3,
            'error_message' => 'Task timed out',
        ]);
        Bus::fake();

        $result = app(ResumeFailedCrewExecutionAction::class)->execute($execution);

        $this->assertSame(CrewExecutionStatus::Executing, $result->status);
        $fresh = $execution->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame(CrewExecutionStatus::Executing, $fresh->status);
        $this->assertNull($fresh->error_message);
        $this->assertNull($fresh->completed_at);
        $this->assertNull($fresh->duration_ms);
        $metadata = $fresh->getAttribute('error_metadata');
        $this->assertIsArray($metadata);
        $this->assertSame('Worker crashed', $metadata['resumed_after_failure']['previous_error'] ?? null);

        $validated = $this->reload($validated);
        $this->assertSame(CrewTaskStatus::Validated, $validated->status);
        $this->assertSame(['result' => 'kept'], $validated->output);

        $failed = $this->reload($failed);
        $this->assertSame(CrewTaskStatus::Pending, $failed->status);
        $this->assertSame(1, $failed->attempt_number);
        $this->assertNull($failed->output);
        $this->assertNull($failed->error_message);

        Bus::assertDispatched(
            ExecuteCrewJob::class,
            fn (ExecuteCrewJob $job) => $job->crewExecutionId === $execution->id && $job->resume === true,
        );
        Bus::assertNotDispatched(ValidateCrewTaskJob::class);
    }

    public function test_unfinished_tasks_reset_and_blocked_or_skipped_unchanged(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Failed);
        $reset = [
            $this->makeTask($execution, CrewTaskStatus::Running, 0, ['started_at' => now()]),
            $this->makeTask($execution, CrewTaskStatus::Assigned, 1),
            $this->makeTask($execution, CrewTaskStatus::NeedsRevision, 2),
            $this->makeTask($execution, CrewTaskStatus::QaFailed, 3, ['output' => ['result' => 'bad']]),
        ];
        $blocked = $this->makeTask($execution, CrewTaskStatus::Blocked, 4);
        $skipped = $this->makeTask($execution, CrewTaskStatus::Skipped, 5);
        Bus::fake();

        app(ResumeFailedCrewExecutionAction::class)->execute($execution);

        foreach ($reset as $task) {
            $task = $this->reload($task);
            $this->assertSame(CrewTaskStatus::Pending, $task->status);
            $this->assertNull($task->started_at);
            $this->assertNull($task->output);
        }
        $this->assertSame(CrewTaskStatus::Blocked, $this->reload($blocked)->status);
        $this->assertSame(CrewTaskStatus::Skipped, $this->reload($skipped)->status);
    }

    public function test_completed_task_waiting_for_qa_is_kept_and_revalidated(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Failed);
        $completed = $this->makeTask($execution, CrewTaskStatus::Completed, 0, ['output' => ['result' => 'awaiting qa']]);
        Bus::fake();

        app(ResumeFailedCrewExecutionAction::class)->execute($execution);

        $fresh = $this->reload($completed);
        $this->assertSame(CrewTaskStatus::Completed, $fresh->status);
        $this->assertSame(['result' => 'awaiting qa'], $fresh->output);
        Bus::assertDispatched(
            ValidateCrewTaskJob::class,
            fn (ValidateCrewTaskJob $job) => $job->crewExecutionId === $execution->id
                && $job->taskExecutionId === $completed->id
                && $job->teamId === $this->team->id,
        );
    }

    public function test_resume_clears_stall_markers(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Failed, [
            'stalled_at' => now(),
            'recovery_attempts' => 2,
        ]);
        $completed = $this->makeTask($execution, CrewTaskStatus::Completed, 0, ['stalled_at' => now()]);
        $validated = $this->makeTask($execution, CrewTaskStatus::Validated, 1, ['stalled_at' => now()]);
        Bus::fake();

        app(ResumeFailedCrewExecutionAction::class)->execute($execution);

        $fresh = CrewExecution::withoutGlobalScopes()->findOrFail($execution->id);
        $this->assertNull($fresh->getAttribute('stalled_at'));
        $this->assertSame(0, $fresh->getAttribute('recovery_attempts'));
        $this->assertNull($this->reload($completed)->getAttribute('stalled_at'));
        $this->assertNull($this->reload($validated)->getAttribute('stalled_at'));

        $this->artisan('tasks:recover-stuck')->assertExitCode(0);
        Bus::assertDispatchedTimes(ValidateCrewTaskJob::class, 1);
    }

    #[DataProvider('nonFailedStatuses')]
    public function test_rejects_non_failed_run(CrewExecutionStatus $status): void
    {
        $execution = $this->makeExecution($status);
        $task = $this->makeTask($execution, CrewTaskStatus::Running, 0);
        Bus::fake();

        try {
            app(ResumeFailedCrewExecutionAction::class)->execute($execution);
            $this->fail('Expected InvalidCrewExecutionStateException');
        } catch (InvalidCrewExecutionStateException $e) {
            $this->assertStringContainsString("Cannot resume execution in status '{$status->value}'", $e->getMessage());
        }

        $this->assertSame($status, $execution->fresh()?->status);
        $this->assertSame(CrewTaskStatus::Running, $this->reload($task)->status);
        Bus::assertNothingDispatched();
    }

    #[DataProvider('nonResumableProcessTypes')]
    public function test_rejects_failed_run_of_non_resumable_process_type(string $processType): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Failed, [
            'config_snapshot' => ['process_type' => $processType],
        ]);
        Bus::fake();

        $this->expectException(InvalidCrewExecutionStateException::class);

        try {
            app(ResumeFailedCrewExecutionAction::class)->execute($execution);
        } finally {
            $this->assertSame(CrewExecutionStatus::Failed, $execution->fresh()?->status);
            Bus::assertNothingDispatched();
        }
    }

    public function test_uses_database_status_when_model_is_stale_executing(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Executing);
        CrewExecution::withoutGlobalScopes()->whereKey($execution->id)
            ->update(['status' => CrewExecutionStatus::Failed->value]);
        Bus::fake();

        app(ResumeFailedCrewExecutionAction::class)->execute($execution);

        $this->assertSame(CrewExecutionStatus::Executing, $execution->fresh()?->status);
        Bus::assertDispatched(ExecuteCrewJob::class);
    }

    public function test_uses_database_status_when_model_is_stale_failed(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Failed);
        CrewExecution::withoutGlobalScopes()->whereKey($execution->id)
            ->update(['status' => CrewExecutionStatus::Completed->value]);
        Bus::fake();

        $this->expectException(InvalidCrewExecutionStateException::class);

        try {
            app(ResumeFailedCrewExecutionAction::class)->execute($execution);
        } finally {
            $this->assertSame(CrewExecutionStatus::Completed, $execution->fresh()?->status);
            Bus::assertNothingDispatched();
        }
    }

    public function test_rejects_failed_run_that_reached_its_credit_cap(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Failed, [
            'max_credits_per_run' => 100,
            'total_cost_credits' => 100,
        ]);
        $failed = $this->makeTask($execution, CrewTaskStatus::Failed, 0, ['output' => ['result' => 'partial']]);
        Bus::fake();

        $this->assertFalse(ResumeFailedCrewExecutionAction::canResume($execution));
        $this->expectException(InvalidCrewExecutionStateException::class);

        try {
            app(ResumeFailedCrewExecutionAction::class)->execute($execution);
        } finally {
            $this->assertSame(CrewExecutionStatus::Failed, $execution->fresh()?->status);
            $this->assertSame(CrewTaskStatus::Failed, $this->reload($failed)->status);
            Bus::assertNothingDispatched();
        }
    }

    public function test_budget_stopped_run_resumes_only_after_credits_are_added(): void
    {
        $this->addLedgerEntry('purchase', 10, 10);
        $this->addLedgerEntry('deduction', 10, 0);
        $execution = $this->makeExecution(CrewExecutionStatus::Failed, [
            'error_message' => 'Out of credits',
            'error_metadata' => ['reason' => 'team_credits_exhausted', 'balance' => 0],
        ]);
        $failed = $this->makeTask($execution, CrewTaskStatus::Assigned, 0);
        Bus::fake();

        $this->assertResumeRefused($execution, $failed, CrewTaskStatus::Assigned);

        $this->addLedgerEntry('purchase', 50, 50);
        $this->assertTrue(ResumeFailedCrewExecutionAction::canResume($execution));
        app(ResumeFailedCrewExecutionAction::class)->execute($execution);

        $fresh = $execution->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame(CrewExecutionStatus::Executing, $fresh->status);
        $metadata = $fresh->getAttribute('error_metadata');
        $this->assertIsArray($metadata);
        $this->assertArrayNotHasKey('reason', $metadata);
        $this->assertArrayNotHasKey('balance', $metadata);
        $this->assertSame('team_credits_exhausted', data_get($metadata, 'resumed_after_failure.previous_reason'));
        $this->assertSame(CrewTaskStatus::Pending, $this->reload($failed)->status);
    }

    public function test_run_stopped_by_experiment_cap_resumes_after_the_cap_is_raised(): void
    {
        $experiment = Experiment::factory()->create([
            'team_id' => $this->team->id,
            'budget_cap_credits' => 50,
            'budget_spent_credits' => 50,
        ]);
        $execution = $this->makeExecution(CrewExecutionStatus::Failed, [
            'experiment_id' => $experiment->id,
            'error_metadata' => ['reason' => 'experiment_budget_exceeded', 'spent' => 50, 'cap' => 50],
        ]);
        $task = $this->makeTask($execution, CrewTaskStatus::Failed, 0);
        Bus::fake();

        $this->assertResumeRefused($execution, $task, CrewTaskStatus::Failed);

        $experiment->update(['budget_cap_credits' => 500]);
        app(ResumeFailedCrewExecutionAction::class)->execute($execution);

        $metadata = $execution->fresh()?->getAttribute('error_metadata');
        $this->assertIsArray($metadata);
        $this->assertArrayNotHasKey('spent', $metadata);
        $this->assertArrayNotHasKey('cap', $metadata);
        $this->assertSame('experiment_budget_exceeded', data_get($metadata, 'resumed_after_failure.previous_reason'));
    }

    public function test_run_that_failed_during_planning_resumes_after_top_up(): void
    {
        $this->addLedgerEntry('purchase', 10, 10);
        $this->addLedgerEntry('deduction', 10, 0);
        $execution = $this->makeExecution(CrewExecutionStatus::Failed, [
            'error_metadata' => ['reason' => 'team_credits_exhausted', 'balance' => 0],
        ]);
        $this->addLedgerEntry('purchase', 50, 50);
        Bus::fake();

        app(ResumeFailedCrewExecutionAction::class)->execute($execution);

        Bus::assertDispatched(
            ExecuteCrewJob::class,
            fn (ExecuteCrewJob $job) => $job->crewExecutionId === $execution->id && $job->resume === true,
        );
    }

    public function test_owner_raises_the_cap_and_resumes_a_capped_run(): void
    {
        $execution = $this->makeCappedExecution();
        $validated = $this->makeTask($execution, CrewTaskStatus::Validated, 0, ['output' => ['result' => 'kept']]);
        $failed = $this->makeTask($execution, CrewTaskStatus::Failed, 1, ['output' => ['result' => 'partial']]);
        $owner = User::query()->findOrFail($this->team->owner_id);
        Bus::fake();

        $this->assertTrue(ResumeFailedCrewExecutionAction::canRaiseCapAndResume($execution));
        app(ResumeFailedCrewExecutionAction::class)->execute($execution, 300, $owner);

        $fresh = $execution->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame(CrewExecutionStatus::Executing, $fresh->status);
        $this->assertSame(300, $fresh->max_credits_per_run);
        $this->assertSame(120, $fresh->total_cost_credits);
        $validated = $this->reload($validated);
        $this->assertSame(CrewTaskStatus::Validated, $validated->status);
        $this->assertSame(['result' => 'kept'], $validated->output);
        $this->assertSame(CrewTaskStatus::Pending, $this->reload($failed)->status);
        Bus::assertDispatched(
            ExecuteCrewJob::class,
            fn (ExecuteCrewJob $job) => $job->crewExecutionId === $execution->id && $job->resume === true,
        );

        $entry = AuditEntry::withoutGlobalScopes()->where('event', 'crew.execution_cap_raised')->sole();
        $this->assertSame($this->team->id, $entry->getAttribute('team_id'));
        $this->assertSame($owner->id, $entry->user_id);
        $this->assertSame(CrewExecution::class, $entry->subject_type);
        $this->assertSame($execution->id, $entry->subject_id);
        $this->assertEquals(['old_cap' => 100, 'new_cap' => 300, 'spent' => 120], $entry->getAttribute('properties'));
    }

    public function test_member_cannot_raise_the_cap(): void
    {
        $execution = $this->makeCappedExecution();
        $member = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($member, ['role' => 'member']);
        Bus::fake();

        foreach ([$member, null] as $actor) {
            try {
                app(ResumeFailedCrewExecutionAction::class)->execute($execution, 300, $actor);
                $this->fail('Expected AuthorizationException');
            } catch (AuthorizationException $e) {
                $this->assertSame(BudgetCapPermission::DENIED_MESSAGE, $e->getMessage());
            }
        }

        $this->assertCapUnchanged($execution);
    }

    public function test_new_cap_must_be_above_the_spent_credits(): void
    {
        $execution = $this->makeCappedExecution();
        $owner = User::query()->findOrFail($this->team->owner_id);
        Bus::fake();

        try {
            app(ResumeFailedCrewExecutionAction::class)->execute($execution, 120, $owner);
            $this->fail('Expected InvalidCrewExecutionStateException');
        } catch (InvalidCrewExecutionStateException $e) {
            $this->assertStringContainsString('120', $e->getMessage());
        }

        $this->assertCapUnchanged($execution);
    }

    public function test_cap_cannot_be_changed_on_a_run_that_did_not_reach_it(): void
    {
        $execution = $this->makeCappedExecution(['total_cost_credits' => 50]);
        $owner = User::query()->findOrFail($this->team->owner_id);
        Bus::fake();

        $this->assertFalse(ResumeFailedCrewExecutionAction::canRaiseCapAndResume($execution));

        try {
            app(ResumeFailedCrewExecutionAction::class)->execute($execution, 300, $owner);
            $this->fail('Expected InvalidCrewExecutionStateException');
        } catch (InvalidCrewExecutionStateException) {
        }

        $this->assertCapUnchanged($execution);
    }

    public function test_capped_run_without_a_new_cap_says_the_cap_must_be_raised(): void
    {
        $execution = $this->makeCappedExecution();
        Bus::fake();

        try {
            app(ResumeFailedCrewExecutionAction::class)->execute($execution);
            $this->fail('Expected InvalidCrewExecutionStateException');
        } catch (InvalidCrewExecutionStateException $e) {
            $this->assertStringContainsString('cap must be raised', $e->getMessage());
        }

        $this->assertCapUnchanged($execution);
    }

    public function test_raising_the_cap_is_refused_while_credits_are_empty(): void
    {
        $this->addLedgerEntry('purchase', 10, 10);
        $this->addLedgerEntry('deduction', 10, 0);
        $execution = $this->makeCappedExecution();
        $owner = User::query()->findOrFail($this->team->owner_id);
        Bus::fake();

        $this->assertFalse(ResumeFailedCrewExecutionAction::canRaiseCapAndResume($execution));

        try {
            app(ResumeFailedCrewExecutionAction::class)->execute($execution, 300, $owner);
            $this->fail('Expected InvalidCrewExecutionStateException');
        } catch (InvalidCrewExecutionStateException $e) {
            $this->assertStringContainsString('before resuming', $e->getMessage());
        }

        $this->assertCapUnchanged($execution);
    }

    public function test_new_cap_on_a_non_failed_run_reports_its_status(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Completed);
        $owner = User::query()->findOrFail($this->team->owner_id);
        Bus::fake();

        $this->expectException(InvalidCrewExecutionStateException::class);
        $this->expectExceptionMessage("Cannot resume execution in status 'completed'");

        app(ResumeFailedCrewExecutionAction::class)->execute($execution, 300, $owner);
    }

    /** @param  array<string, mixed>  $attributes */
    private function makeCappedExecution(array $attributes = []): CrewExecution
    {
        return $this->makeExecution(CrewExecutionStatus::Failed, array_merge([
            'max_credits_per_run' => 100,
            'total_cost_credits' => 120,
        ], $attributes));
    }

    private function assertCapUnchanged(CrewExecution $execution): void
    {
        $fresh = $execution->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame(CrewExecutionStatus::Failed, $fresh->status);
        $this->assertSame(100, $fresh->max_credits_per_run);
        $this->assertSame(0, AuditEntry::withoutGlobalScopes()->where('event', 'crew.execution_cap_raised')->count());
        Bus::assertNothingDispatched();
    }

    private function assertResumeRefused(CrewExecution $execution, CrewTaskExecution $task, CrewTaskStatus $expected): void
    {
        $this->assertFalse(ResumeFailedCrewExecutionAction::canResume($execution));

        try {
            app(ResumeFailedCrewExecutionAction::class)->execute($execution);
            $this->fail('Expected InvalidCrewExecutionStateException');
        } catch (InvalidCrewExecutionStateException $e) {
            $this->assertStringContainsString('before resuming', $e->getMessage());
        }

        $this->assertSame(CrewExecutionStatus::Failed, $execution->fresh()?->status);
        $this->assertSame($expected, $this->reload($task)->status);
        Bus::assertNothingDispatched();
    }

    private function addLedgerEntry(string $type, int $amount, int $balanceAfter): void
    {
        CreditLedger::create([
            'team_id' => $this->team->id,
            'user_id' => $this->team->owner_id,
            'type' => $type,
            'amount' => $amount,
            'balance_after' => $balanceAfter,
            'description' => $type,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function makeExecution(CrewExecutionStatus $status, array $attributes = []): CrewExecution
    {
        $this->agent = Agent::factory()->for($this->team)->create();
        $crew = Crew::factory()->for($this->team)->create([
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);

        $execution = CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $crew->id,
            'goal' => 'Resume the failed work',
            'status' => $status,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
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
    private function makeTask(CrewExecution $execution, CrewTaskStatus $status, int $sortOrder, array $attributes = []): CrewTaskExecution
    {
        $task = CrewTaskExecution::create([
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->agent?->id,
            'title' => "Task {$sortOrder}",
            'description' => 'Do part of the work',
            'status' => $status,
            'input_context' => [],
            'depends_on' => [],
            'attempt_number' => 1,
            'max_attempts' => 3,
            'sort_order' => $sortOrder,
        ]);

        if ($attributes !== []) {
            $task->forceFill($attributes)->save();
        }

        return $task;
    }

    private function reload(CrewTaskExecution $task): CrewTaskExecution
    {
        return CrewTaskExecution::query()->findOrFail($task->id);
    }
}
