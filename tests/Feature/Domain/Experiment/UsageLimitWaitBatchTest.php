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
use App\Domain\Workflow\Services\WorkflowGraphExecutor;
use App\Domain\Workflow\Services\WorkflowNodeDispatcher;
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
