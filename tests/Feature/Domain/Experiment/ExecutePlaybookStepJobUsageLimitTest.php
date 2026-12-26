<?php

namespace Tests\Feature\Domain\Experiment;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Experiment\Actions\ResumeFromCheckpointAction;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Enums\ExperimentTrack;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\PlaybookStep;
use App\Domain\Experiment\Pipeline\ExecutePlaybookStepJob;
use App\Domain\Experiment\Services\CheckpointManager;
use App\Domain\Experiment\Services\StepOutputBroadcaster;
use App\Domain\Experiment\Services\WorkflowSnapshotRecorder;
use App\Domain\Shared\Models\Team;
use App\Domain\Skill\Actions\ExecuteSkillAction;
use App\Domain\Skill\Models\Skill;
use App\Domain\Workflow\Models\Workflow;
use App\Domain\Workflow\Models\WorkflowNode;
use App\Infrastructure\AI\Services\ClaudeSessionContext;
use App\Infrastructure\AI\Services\ClaudeUsageLimitWait;
use App\Jobs\Middleware\CheckKillSwitch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Testing\Fakes\BatchFake;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * A playbook/workflow step whose Claude Code agent hit its usage limit waits
 * for the reset (step pending, delayed copy of the job) instead of failing.
 */
class ExecutePlaybookStepJobUsageLimitTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Experiment $experiment;

    private PlaybookStep $step;

    private Agent $agent;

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

        $this->experiment = Experiment::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'user_id' => $user->id,
            'title' => 'Test Experiment',
            'thesis' => 'Test thesis',
            'track' => ExperimentTrack::Workflow,
            'status' => ExperimentStatus::Executing,
            'constraints' => [],
        ]);

        $this->step = PlaybookStep::create([
            'experiment_id' => $this->experiment->id,
            'agent_id' => $this->agent->id,
            'order' => 1,
            'status' => 'pending',
            'input_mapping' => [],
        ]);

        $checkpointManager = $this->mock(CheckpointManager::class);
        $checkpointManager->shouldReceive('generateIdempotencyKey')->andReturn('test-key');
        $checkpointManager->shouldReceive('getIdempotentResult')->andReturnNull();
        $checkpointManager->shouldReceive('writeCheckpoint', 'flushPendingCheckpoints', 'clearCheckpoint', 'storeIdempotentResult')->andReturnNull();
        $checkpointManager->shouldReceive('startHeartbeat')->andReturn(fn () => null);

        $this->mock(StepOutputBroadcaster::class)->shouldReceive('broadcastNodeStatus')->andReturnNull();
        $this->mock(WorkflowSnapshotRecorder::class)->shouldReceive('record')->andReturnNull();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_limit_puts_step_back_and_adds_delayed_copy_to_the_batch(): void
    {
        [$job, $batch] = $this->makeJob(inputOverrides: ['clarification_answer' => 'yes'])->withFakeBatch();
        $this->runJob($job, $this->limited(CarbonImmutable::now()->addHours(2)));

        $step = $this->step->fresh();
        $this->assertSame('pending', $step?->status);
        $this->assertNull($step->started_at);
        $this->assertNull($step->idempotency_key);
        $this->assertNull($step->worker_id);
        $this->assertSame('Waiting for Claude Code usage limit reset until 12:01 UTC (2026-01-10)', $step->error_message);
        $this->assertSame('2026-01-10 12:01:00', Carbon::parse($step->resume_at)->utc()->toDateTimeString());
        $token = $step->usageLimitWaitToken();
        $this->assertNotEmpty($token);

        $this->assertInstanceOf(BatchFake::class, $batch);
        $this->assertCount(1, $batch->added);
        $copy = $batch->added[0];
        $this->assertInstanceOf(ExecutePlaybookStepJob::class, $copy);
        $this->assertSame(1, $copy->limitWaits);
        $this->assertSame($token, $copy->limitWaitToken);
        $this->assertSame(['clarification_answer' => 'yes'], $copy->inputOverrides);
        $this->assertSame($this->step->id, $copy->stepId);
        $this->assertSame(2 * 3600 + ClaudeUsageLimitWait::RESET_BUFFER_SECONDS, $copy->delay);
        Bus::assertNotDispatched(ExecutePlaybookStepJob::class);
    }

    public function test_limit_in_a_batch_cancelled_during_a_pause_leaves_the_step_for_resume(): void
    {
        [$job, $batch] = $this->makeJob()->withFakeBatch();

        $this->runJob($job, function () use ($batch) {
            $this->experiment->update(['status' => ExperimentStatus::Paused]);
            $batch->cancel();

            return $this->limited(null)();
        });

        $step = $this->step->fresh();
        $this->assertSame('pending', $step?->status);
        $this->assertFalse($step->isWaitingForUsageLimit());
        $this->assertNull($step->error_message);
        $this->assertCount(0, $batch->added);
        Bus::assertBatchCount(0);
        Bus::assertNotDispatched(ExecutePlaybookStepJob::class);
    }

    private function makeWorkflowStep(PlaybookStep $step): void
    {
        $workflow = Workflow::factory()->create(['team_id' => $this->team->id]);
        $step->update(['workflow_node_id' => WorkflowNode::factory()->create(['workflow_id' => $workflow->id])->id]);
    }

    public function test_workflow_sibling_can_still_retry_after_a_waiting_copy_is_dropped(): void
    {
        $this->makeWorkflowStep($this->step);
        $waiting = PlaybookStep::create([
            'experiment_id' => $this->experiment->id,
            'order' => 2,
            'status' => 'pending',
            'error_metadata' => ['usage_limit_wait_token' => 'T'],
            'resume_at' => now(),
        ]);
        $this->makeWorkflowStep($waiting);

        $copy = new ExecutePlaybookStepJob($waiting->id, $this->experiment->id, $this->team->id);
        $copy->limitWaits = 1;
        $copy->limitWaitToken = 'T';
        [, $batch] = $copy->withFakeBatch();
        $sibling = $this->makeJob();

        // The waiting copy comes due during a pause, while the sibling is running and then fails.
        $this->expectFailure($sibling, function () use ($copy): never {
            $this->experiment->update(['status' => ExperimentStatus::Paused]);
            (new CheckKillSwitch)->handle($copy, fn () => $this->fail('A dropped copy must not run.'));
            $this->experiment->update(['status' => ExperimentStatus::Executing]);

            throw new \RuntimeException('Temporary API error');
        });

        $this->assertFalse($batch->cancelled());
        $this->assertTrue($waiting->fresh()?->hasDroppedUsageLimitWait());

        $this->runJob($sibling, fn () => $this->succeeded());
        $this->assertSame('completed', $this->step->fresh()?->status);
    }

    public function test_outdated_workflow_copy_does_not_cancel_the_batch_of_its_siblings(): void
    {
        $this->makeWorkflowStep($this->step);
        $this->waiting('NEW');
        [$job, $batch] = $this->makeJob(1, 'OLD')->withFakeBatch();
        $this->mock(ExecuteAgentAction::class, fn (MockInterface $mock) => $mock->shouldNotReceive('execute'));

        $job->handle(app(ExecuteAgentAction::class), app(ExecuteSkillAction::class));

        $this->assertFalse($batch->cancelled());
        $this->assertTrue($this->step->fresh()?->isWaitingForUsageLimit());
    }

    public function test_redelivered_copy_of_a_completed_step_does_not_cancel_its_batch(): void
    {
        $this->waiting('T');
        $this->runJob($this->makeJob(1, 'T'), fn () => $this->succeeded());

        [$job, $batch] = $this->makeJob(1, 'T')->withFakeBatch();
        $this->mock(ExecuteAgentAction::class, fn (MockInterface $mock) => $mock->shouldNotReceive('execute'));
        $job->handle(app(ExecuteAgentAction::class), app(ExecuteSkillAction::class));

        $this->assertFalse($batch->cancelled());
        $this->assertSame('completed', $this->step->fresh()?->status);
    }

    public function test_final_failure_clears_the_wait(): void
    {
        $this->waiting('T');

        $this->makeJob(1, 'T')->failed(new \RuntimeException('boom'));

        $this->assertSame('failed', $this->step->fresh()?->status);
        $this->assertNull($this->step->fresh()->resume_at);
    }

    private function assertResumeFromCheckpointDispatchesTheStep(): void
    {
        $this->step->fresh()?->update(['checkpoint_data' => ['phase' => 'failed']]);
        Bus::fake();

        $result = app(ResumeFromCheckpointAction::class)->execute($this->experiment);

        $this->assertTrue($result['resumed']);
        Bus::assertBatched(fn (PendingBatch $pending) => $pending->jobs->pluck('stepId')->all() === [$this->step->id]);
    }

    public function test_resume_from_checkpoint_runs_a_step_that_used_up_its_waits(): void
    {
        $this->waiting('T');
        $job = $this->makeJob(ClaudeUsageLimitWait::MAX_WAITS, 'T');
        $job->tries = 1; // The final attempt.

        $this->expectFailure($job, $this->limited(null));

        $this->assertSame('failed', $this->step->fresh()?->status);
        $this->assertNull($this->step->fresh()->resume_at);
        $this->assertResumeFromCheckpointDispatchesTheStep();
    }

    public function test_resume_from_checkpoint_runs_a_step_whose_copy_died_while_running(): void
    {
        $this->waiting('T');
        $this->step->update(['status' => 'running', 'started_at' => now(), 'error_message' => null]);

        $this->assertResumeFromCheckpointDispatchesTheStep();
    }

    public function test_without_a_batch_the_copy_is_dispatched_with_the_default_delay(): void
    {
        $this->runJob($this->makeJob(), $this->limited(null));

        Bus::assertDispatched(ExecutePlaybookStepJob::class, fn (ExecutePlaybookStepJob $job) => $job->limitWaits === 1
            && $job->delay === ClaudeUsageLimitWait::DEFAULT_WAIT_SECONDS);
    }

    public function test_skill_only_step_waits_too(): void
    {
        $skill = Skill::create([
            'team_id' => $this->team->id,
            'name' => 'Test Skill',
            'slug' => 'test-skill-'.uniqid(),
            'type' => 'llm',
            'status' => 'active',
            'configuration' => [],
        ]);
        $this->step->update(['agent_id' => null, 'skill_id' => $skill->id]);
        $this->mock(ExecuteSkillAction::class, fn (MockInterface $mock) => $mock->shouldReceive('execute')->once()->andReturnUsing($this->limited(null)));
        Bus::fake();

        $this->makeJob()->handle(app(ExecuteAgentAction::class), app(ExecuteSkillAction::class));

        $this->assertSame('pending', $this->step->fresh()?->status);
        Bus::assertDispatched(ExecutePlaybookStepJob::class);
    }

    public function test_fallback_output_completes_step_normally(): void
    {
        $this->runJob($this->makeJob(), function () {
            app(ClaudeSessionContext::class)->recordRateLimit(CarbonImmutable::now()->addHour());

            return $this->succeeded();
        });

        $this->assertSame('completed', $this->step->fresh()?->status);
        Bus::assertNotDispatched(ExecutePlaybookStepJob::class);
    }

    public function test_max_waits_fails_as_before(): void
    {
        $this->step->update(['error_metadata' => ['usage_limit_wait_token' => 'T'], 'resume_at' => now()]);

        $this->expectFailure($this->makeJob(ClaudeUsageLimitWait::MAX_WAITS, 'T'), $this->limited(null));

        $this->assertStringContainsString('Usage limit reached', (string) $this->step->fresh()?->error_message);
        Bus::assertNotDispatched(ExecutePlaybookStepJob::class);
    }

    public function test_failed_experiment_gets_the_ordinary_failure(): void
    {
        $this->expectFailure($this->makeJob(), function () {
            $this->experiment->update(['status' => ExperimentStatus::ExecutionFailed]);

            return $this->limited(null)();
        });

        $this->assertNull($this->step->fresh()?->resume_at);
        Bus::assertNotDispatched(ExecutePlaybookStepJob::class);
    }

    public function test_ordinary_failure_is_unchanged(): void
    {
        $this->expectFailure($this->makeJob(), fn () => $this->failedResult());

        $this->assertNull($this->step->fresh()?->resume_at);
        Bus::assertNotDispatched(ExecutePlaybookStepJob::class);
    }

    public function test_current_copy_runs_and_clears_the_wait_on_success(): void
    {
        $this->waiting('T');
        $this->experiment->newQuery()->withoutGlobalScopes()->whereKey($this->experiment->id)->toBase()->update(['updated_at' => now()->subDay()]);

        $this->runJob($this->makeJob(1, 'T'), function () {
            $this->assertNull($this->step->fresh()?->error_message);

            return $this->succeeded();
        });

        $step = $this->step->fresh();
        $this->assertSame('completed', $step?->status);
        $this->assertNull($step->resume_at);
        $this->assertTrue($this->experiment->fresh()?->updated_at->equalTo(now()));
    }

    public function test_framework_retry_of_a_copy_still_runs(): void
    {
        $this->waiting('T');
        $job = $this->makeJob(1, 'T');

        $this->expectFailure($job, function (): never {
            throw new \RuntimeException('Temporary API error');
        });
        $this->runJob($job, fn () => $this->succeeded());

        $this->assertSame('completed', $this->step->fresh()?->status);
    }

    public function test_outdated_copy_does_not_call_the_agent_and_cancels_its_batch(): void
    {
        $this->waiting('NEW');
        [$job, $batch] = $this->makeJob(1, 'OLD')->withFakeBatch();
        $this->mock(ExecuteAgentAction::class, fn (MockInterface $mock) => $mock->shouldNotReceive('execute'));

        $job->handle(app(ExecuteAgentAction::class), app(ExecuteSkillAction::class));

        $this->assertTrue($batch->cancelled());
        $this->assertSame('pending', $this->step->fresh()?->status);
    }

    private function waiting(string $token): void
    {
        $this->step->update([
            'error_message' => 'Waiting for Claude Code usage limit reset until 10:00 UTC (2026-01-10)',
            'error_metadata' => ['usage_limit_wait_token' => $token],
            'resume_at' => now(),
        ]);
    }

    private function makeJob(int $limitWaits = 0, ?string $token = null, array $inputOverrides = []): ExecutePlaybookStepJob
    {
        $job = new ExecutePlaybookStepJob($this->step->id, $this->experiment->id, $this->team->id, $inputOverrides);
        $job->limitWaits = $limitWaits;
        $job->limitWaitToken = $token;

        return $job;
    }

    private function limited(?CarbonImmutable $resetsAt): \Closure
    {
        return function () use ($resetsAt) {
            app(ClaudeSessionContext::class)->recordRateLimit($resetsAt);

            return $this->failedResult();
        };
    }

    private function failedResult(): array
    {
        return ['output' => null, 'execution' => (object) ['cost_credits' => 0, 'duration_ms' => 1, 'error_message' => 'Usage limit reached']];
    }

    private function succeeded(): array
    {
        return ['output' => ['result' => 'ok'], 'execution' => (object) ['cost_credits' => 0, 'duration_ms' => 1, 'error_message' => null]];
    }

    private function runJob(ExecutePlaybookStepJob $job, \Closure $execute): void
    {
        $this->mock(ExecuteAgentAction::class, fn (MockInterface $mock) => $mock->shouldReceive('execute')->once()->andReturnUsing(fn () => $execute()));
        Bus::fake();

        $job->handle(app(ExecuteAgentAction::class), app(ExecuteSkillAction::class));
    }

    private function expectFailure(ExecutePlaybookStepJob $job, \Closure $execute): void
    {
        try {
            $this->runJob($job, $execute);
            $this->fail('Expected the job to throw.');
        } catch (\RuntimeException) {
            // The framework retries or fails the job.
        }
    }
}
