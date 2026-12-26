<?php

namespace Tests\Feature\Domain\Experiment;

use App\Domain\Experiment\Actions\RetryFromStepAction;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Enums\ExperimentTrack;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\PlaybookStep;
use App\Domain\Experiment\Pipeline\ExecutePlaybookStepJob;
use App\Domain\Experiment\Pipeline\PlaybookExecutor;
use App\Domain\Shared\Models\Team;
use App\Domain\Workflow\Models\Workflow;
use App\Domain\Workflow\Models\WorkflowNode;
use App\Domain\Workflow\Services\WorkflowGraphExecutor;
use App\Domain\Workflow\Services\WorkflowNodeDispatcher;
use App\Jobs\Middleware\CheckKillSwitch;
use App\Models\User;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Testing\Fakes\BatchFake;
use Tests\TestCase;

class UsageLimitWaitBatchTest extends TestCase
{
    use RefreshDatabase;

    private Experiment $experiment;

    private PlaybookStep $first;

    private PlaybookStep $second;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'Batch Team',
            'slug' => 'batch-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $this->experiment = Experiment::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'title' => 'Batch Experiment',
            'thesis' => 'Test',
            'track' => ExperimentTrack::Workflow,
            'status' => ExperimentStatus::Executing,
            'constraints' => [],
        ]);
        $this->first = $this->makeStep(1);
        $this->second = $this->makeStep(2);
    }

    private function makeStep(int $order): PlaybookStep
    {
        return PlaybookStep::create([
            'experiment_id' => $this->experiment->id,
            'order' => $order,
            'status' => 'pending',
            'input_mapping' => [],
        ]);
    }

    private function wait(PlaybookStep $step, int $minutes = 60): void
    {
        $step->update([
            'error_message' => 'Waiting for Claude Code usage limit reset',
            'error_metadata' => ['usage_limit_wait_token' => 'T'],
            'resume_at' => now()->addMinutes($minutes),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function graph(): array
    {
        return [
            'nodes' => [['id' => 'n1', 'type' => 'agent'], ['id' => 'n2', 'type' => 'agent']],
            'edges' => [['source_node_id' => 'n1', 'target_node_id' => 'n2']],
        ];
    }

    private function dispatchWorkflowNode(): void
    {
        app(WorkflowNodeDispatcher::class)->dispatchBatch($this->experiment, ['n1'], $this->graph(), ['n1' => $this->first]);
    }

    private function runThenCallbacks(PendingBatch $pending, bool $cancelled): void
    {
        $batch = new BatchFake('id', 'name', 1, 0, 0, [], [], now()->toImmutable(), $cancelled ? now()->toImmutable() : null);

        foreach ($pending->thenCallbacks() as $callback) {
            $callback($batch);
        }
    }

    public function test_playbook_then_callback_of_a_cancelled_batch_starts_nothing(): void
    {
        Bus::fake();
        app(PlaybookExecutor::class)->execute($this->experiment);
        $pending = Bus::dispatchedBatches()[0] ?? $this->fail('No batch.');

        $this->runThenCallbacks($pending, true);
        Bus::assertBatchCount(1);

        $this->runThenCallbacks($pending, false);
        Bus::assertBatchCount(2);
    }

    public function test_workflow_then_callback_of_a_cancelled_batch_starts_nothing(): void
    {
        Bus::fake();
        $this->dispatchWorkflowNode();
        $pending = Bus::dispatchedBatches()[0] ?? $this->fail('No batch.');
        $executor = $this->mock(WorkflowGraphExecutor::class);
        $executor->shouldReceive('continueAfterBatch')->once();

        $this->runThenCallbacks($pending, true);
        $executor->shouldNotHaveReceived('continueAfterBatch');

        $this->runThenCallbacks($pending, false);
    }

    public function test_playbook_resume_before_the_reset_dispatches_no_second_job(): void
    {
        $this->wait($this->first);
        Bus::fake();

        app(PlaybookExecutor::class)->execute($this->experiment);

        Bus::assertBatchCount(0);
    }

    public function test_workflow_resume_before_the_reset_dispatches_no_second_job(): void
    {
        $this->wait($this->first);
        Bus::fake();

        $this->dispatchWorkflowNode();

        Bus::assertBatchCount(0);
    }

    /**
     * start -> A -> E and start -> B -> D. A waits in batch "old", B has completed.
     *
     * @return array<string, PlaybookStep>
     */
    private function makeForkedWorkflow(): array
    {
        $workflow = Workflow::factory()->create(['team_id' => $this->experiment->team_id]);
        $steps = [];
        $nodes = [['id' => 'start', 'type' => 'start']];

        foreach (['A', 'B', 'D', 'E'] as $order => $name) {
            $node = WorkflowNode::factory()->create(['workflow_id' => $workflow->id]);
            $steps[$name] = $this->makeStep($order + 10);
            $steps[$name]->update(['workflow_node_id' => $node->id]);
            $nodes[] = ['id' => $node->id, 'type' => 'agent'];
        }

        $edges = array_map(fn (array $edge) => ['source_node_id' => $edge[0], 'target_node_id' => $edge[1]], [
            ['start', $steps['A']->workflow_node_id],
            ['start', $steps['B']->workflow_node_id],
            [$steps['A']->workflow_node_id, $steps['E']->workflow_node_id],
            [$steps['B']->workflow_node_id, $steps['D']->workflow_node_id],
        ]);

        PlaybookStep::whereKey([$this->first->id, $this->second->id])->update(['status' => 'skipped']);
        $this->experiment->update(['constraints' => ['workflow_graph' => ['nodes' => $nodes, 'edges' => $edges]]]);

        $steps['A']->update([
            'error_metadata' => ['usage_limit_wait_token' => 'T', 'usage_limit_wait_batch_id' => 'old'],
            'resume_at' => now()->addHour(),
        ]);
        $steps['B']->update(['status' => 'completed', 'output' => ['result' => 'b'], 'completed_at' => now()]);

        return $steps;
    }

    /**
     * @return list<string>
     */
    private function batchedStepIds(): array
    {
        return collect(Bus::dispatchedBatches())
            ->flatMap(fn (PendingBatch $pending) => $pending->jobs->pluck('stepId'))
            ->sort()->values()->all();
    }

    public function test_downstream_step_run_by_a_resume_does_not_run_again_after_the_wait(): void
    {
        $steps = $this->makeForkedWorkflow();
        Bus::fake();

        app(WorkflowGraphExecutor::class)->execute($this->experiment);
        $this->assertSame([$steps['D']->id], $this->batchedStepIds());

        // D finishes, then A runs after the reset and its original batch completes.
        $steps['D']->update(['status' => 'completed', 'output' => ['result' => 'd'], 'completed_at' => now()]);
        $steps['A']->fresh()?->update(['status' => 'completed', 'output' => ['result' => 'a'], 'resume_at' => null]);
        WorkflowGraphExecutor::continueAfterBatchStatic(
            $this->experiment->id,
            [$steps['A']->workflow_node_id, $steps['B']->workflow_node_id],
            'old',
        );

        $expected = [$steps['D']->id, $steps['E']->id];
        sort($expected);
        $this->assertSame($expected, $this->batchedStepIds());
        $this->assertSame('completed', $steps['D']->fresh()?->status);
        $this->assertSame(['result' => 'd'], $steps['D']->fresh()->output);
        $this->assertSame(0, (int) $steps['D']->fresh()->loop_count);
    }

    public function test_batch_continues_every_node_when_there_was_no_resume_during_the_wait(): void
    {
        $steps = $this->makeForkedWorkflow();
        $steps['A']->update(['status' => 'completed', 'output' => ['result' => 'a'], 'resume_at' => null]);
        Bus::fake();

        WorkflowGraphExecutor::continueAfterBatchStatic(
            $this->experiment->id,
            [$steps['A']->workflow_node_id, $steps['B']->workflow_node_id],
            'old',
        );

        $expected = [$steps['D']->id, $steps['E']->id];
        sort($expected);
        $this->assertSame($expected, $this->batchedStepIds());
    }

    public function test_step_still_running_at_resume_stays_with_its_original_batch(): void
    {
        $steps = $this->makeForkedWorkflow();
        $steps['B']->update(['status' => 'running', 'output' => null, 'completed_at' => null]);
        Bus::fake();

        app(WorkflowGraphExecutor::class)->execute($this->experiment);

        $this->assertSame([], $this->batchedStepIds());
        $this->assertNotContains($steps['B']->workflow_node_id, $steps['A']->fresh()?->nodesTakenOverFrom('old'));
        $this->assertSame([], $steps['A']->fresh()?->nodesTakenOverFrom('another batch'));
    }

    /**
     * @param  array<string, PlaybookStep>  $steps
     */
    private function finishBatch(array $steps, string $batchId, string ...$names): void
    {
        WorkflowGraphExecutor::continueAfterBatchStatic(
            $this->experiment->id,
            array_map(fn (string $name) => $steps[$name]->workflow_node_id, $names),
            $batchId,
        );
    }

    /** A's delayed copy comes due while the experiment is paused. */
    private function dropWaitDuringPause(PlaybookStep $step): BatchFake
    {
        $this->experiment->update(['status' => ExperimentStatus::Paused]);
        $copy = new ExecutePlaybookStepJob($step->id, $this->experiment->id);
        $copy->limitWaits = 1;
        $copy->limitWaitToken = 'T';
        [, $batch] = $copy->withFakeBatch();
        (new CheckKillSwitch)->handle($copy, fn () => $this->fail('A dropped copy must not run.'));

        return $batch;
    }

    public function test_sibling_running_through_a_pause_is_continued_by_its_batch(): void
    {
        $steps = $this->makeForkedWorkflow();
        $steps['B']->update(['status' => 'running', 'output' => null, 'completed_at' => null]);

        $this->assertFalse($this->dropWaitDuringPause($steps['A'])->cancelled());

        // Resume while B is still running: only A is dispatched.
        $this->experiment->update(['status' => ExperimentStatus::Executing]);
        Bus::fake();
        app(WorkflowGraphExecutor::class)->execute($this->experiment);
        $this->assertSame([$steps['A']->id], $this->batchedStepIds());

        // B completes in the old batch: its successor D runs, A's successor E does not yet.
        $steps['B']->update(['status' => 'completed', 'output' => ['result' => 'b'], 'completed_at' => now()]);
        $this->finishBatch($steps, 'old', 'A', 'B');
        $this->assertEqualsCanonicalizing([$steps['A']->id, $steps['D']->id], $this->batchedStepIds());

        // A completes in its new batch: E runs, D is not dispatched again.
        $steps['A']->fresh()?->update(['status' => 'completed', 'output' => ['result' => 'a']]);
        $this->finishBatch($steps, 'new', 'A');
        $this->assertEqualsCanonicalizing([$steps['A']->id, $steps['D']->id, $steps['E']->id], $this->batchedStepIds());
    }

    public function test_batch_finished_during_a_pause_leaves_everything_to_the_resume(): void
    {
        $steps = $this->makeForkedWorkflow();
        $this->dropWaitDuringPause($steps['A']);
        Bus::fake();

        $this->finishBatch($steps, 'old', 'A', 'B');
        $this->assertSame([], $this->batchedStepIds());

        // Resumed, but the executor has not run yet: still nothing.
        $this->experiment->update(['status' => ExperimentStatus::Executing]);
        $this->finishBatch($steps, 'old', 'A', 'B');
        $this->assertSame([], $this->batchedStepIds());

        app(WorkflowGraphExecutor::class)->execute($this->experiment);
        $this->assertEqualsCanonicalizing([$steps['A']->id, $steps['D']->id], $this->batchedStepIds());
    }

    public function test_dropping_one_workflow_copy_keeps_the_wait_of_its_sibling(): void
    {
        $steps = $this->makeForkedWorkflow();
        $steps['B']->update([
            'status' => 'pending',
            'output' => null,
            'completed_at' => null,
            'error_metadata' => ['usage_limit_wait_token' => 'S', 'usage_limit_wait_batch_id' => 'old'],
            'resume_at' => now()->addHours(2),
        ]);
        $this->dropWaitDuringPause($steps['A']);
        $this->assertTrue($steps['B']->fresh()?->isWaitingForUsageLimit());

        $this->experiment->update(['status' => ExperimentStatus::Executing]);
        Bus::fake();
        app(WorkflowGraphExecutor::class)->execute($this->experiment);
        $this->assertSame([$steps['A']->id], $this->batchedStepIds());

        $steps['B']->refresh()->update(['status' => 'completed', 'output' => ['result' => 'b'], 'resume_at' => null]);
        $this->finishBatch($steps, 'old', 'A', 'B');
        $this->assertEqualsCanonicalizing([$steps['A']->id, $steps['D']->id], $this->batchedStepIds());
    }

    public function test_resume_after_a_dropped_copy_dispatches_the_step_again(): void
    {
        $this->wait($this->first);
        $this->first->update(['resume_at' => null]);
        Bus::fake();

        app(PlaybookExecutor::class)->execute($this->experiment);
        $this->dispatchWorkflowNode();

        Bus::assertBatchCount(2);
        Bus::assertBatched(fn (PendingBatch $batch) => $batch->jobs->first() instanceof ExecutePlaybookStepJob);
    }

    public function test_sibling_failure_clears_waits_in_a_workflow(): void
    {
        $this->wait($this->first);
        $this->second->update(['status' => 'failed']);

        WorkflowGraphExecutor::handleBatchFailureStatic($this->experiment->id);

        $this->assertNull($this->first->fresh()?->resume_at);
        $this->assertNull($this->first->fresh()?->error_message);
    }

    public function test_sibling_failure_clears_waits_in_a_playbook(): void
    {
        $this->wait($this->first);
        Bus::fake();
        $this->first->update(['resume_at' => null]);
        app(PlaybookExecutor::class)->execute($this->experiment);
        $pending = Bus::dispatchedBatches()[0] ?? $this->fail('No batch.');
        $this->wait($this->first);

        foreach ($pending->catchCallbacks() as $callback) {
            $callback(new BatchFake('id', 'name', 1, 0, 1, [], [], now()->toImmutable()), new \RuntimeException('boom'));
        }

        $this->assertNull($this->first->fresh()?->resume_at);
    }

    public function test_retry_from_step_clears_waits(): void
    {
        $this->wait($this->first);
        Bus::fake();

        app(RetryFromStepAction::class)->execute($this->experiment, $this->first);

        $this->assertNull($this->first->fresh()?->resume_at);
        Bus::assertBatchCount(1);
    }

    public function test_a_job_added_to_a_batch_keeps_its_delay_on_the_database_queue(): void
    {
        config(['queue.default' => 'database']);
        $batch = Bus::batch([new ExecutePlaybookStepJob($this->first->id, $this->experiment->id)])
            ->onQueue('ai-calls')
            ->dispatch();
        $copy = new ExecutePlaybookStepJob($this->second->id, $this->experiment->id);
        $copy->delay(3600);

        $batch->add([$copy]);

        $delays = DB::table('jobs')->get()
            ->map(fn (object $row) => $row->available_at - $row->created_at)
            ->sort()->values()->all();
        $this->assertSame([0, 3600], array_map('intval', $delays));
    }

    public function test_only_a_recent_wait_with_a_token_counts_as_waiting(): void
    {
        $this->wait($this->first);
        $this->assertTrue($this->first->fresh()?->isWaitingForUsageLimit());

        $this->wait($this->first, -61);
        $this->assertFalse($this->first->fresh()?->isWaitingForUsageLimit());

        // A time gate that was reset to pending keeps its old resume_at, without a token.
        $this->second->update(['resume_at' => now()]);
        $this->assertFalse($this->second->fresh()?->isWaitingForUsageLimit());
    }
}
