<?php

namespace Tests\Feature\Domain\Experiment;

use App\Domain\Experiment\Actions\TransitionExperimentAction;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Enums\ExperimentTrack;
use App\Domain\Experiment\Jobs\StartExperimentExecutionJob;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\ExperimentStateTransition;
use App\Domain\Experiment\Models\PlaybookStep;
use App\Domain\Experiment\Pipeline\PlaybookExecutor;
use App\Domain\Shared\Models\Team;
use App\Domain\Workflow\Models\Workflow;
use App\Domain\Workflow\Services\WorkflowGraphExecutor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class StartExperimentExecutionJobTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->team = Team::create([
            'name' => 'T', 'slug' => 't-'.Str::random(6),
            'owner_id' => $this->owner->id, 'settings' => [],
        ]);
    }

    private function makeExperiment(ExperimentStatus $status, bool $withWorkflow = false): Experiment
    {
        $attributes = [
            'team_id' => $this->team->id,
            'track' => ExperimentTrack::Growth,
            'status' => $status,
            'constraints' => [],
            'title' => 'x',
            'current_iteration' => 2,
            'max_iterations' => 10,
        ];

        if ($withWorkflow) {
            $workflow = Workflow::factory()->create(['team_id' => $this->team->id, 'user_id' => $this->owner->id]);
            $attributes['workflow_id'] = $workflow->id;
            $attributes['constraints'] = ['workflow_graph' => ['nodes' => [['id' => 'start']], 'edges' => []]];
        }

        return Experiment::factory()->create($attributes);
    }

    private function makeStep(Experiment $experiment, string $status = 'pending', ?array $output = null): PlaybookStep
    {
        return PlaybookStep::create([
            'experiment_id' => $experiment->id,
            'order' => 1,
            'status' => $status,
            'output' => $output,
        ]);
    }

    private function runJob(Experiment|string $experiment): void
    {
        $id = $experiment instanceof Experiment ? $experiment->id : $experiment;

        (new StartExperimentExecutionJob($id, $this->team->id))->handle();
    }

    private function forbidExecutors(): void
    {
        $graph = Mockery::mock(WorkflowGraphExecutor::class);
        $graph->shouldNotReceive('execute');
        $this->app->instance(WorkflowGraphExecutor::class, $graph);

        $playbook = Mockery::mock(PlaybookExecutor::class);
        $playbook->shouldNotReceive('execute');
        $this->app->instance(PlaybookExecutor::class, $playbook);
    }

    public function test_listener_queues_job_instead_of_running_iteration_inline(): void
    {
        Queue::fake();
        $experiment = $this->makeExperiment(ExperimentStatus::Evaluating);

        app(TransitionExperimentAction::class)->execute(
            experiment: $experiment,
            toState: ExperimentStatus::Iterating,
            reason: 'iterate',
        );

        $this->assertSame(ExperimentStatus::Iterating, $experiment->fresh()?->status);
        Queue::assertPushed(
            StartExperimentExecutionJob::class,
            fn (StartExperimentExecutionJob $job) => $job->experimentId === $experiment->id
                && $job->teamId === $this->team->id
                && $job->queue === 'experiments',
        );
    }

    public function test_iterating_non_workflow_experiment_transitions_to_planning(): void
    {
        Queue::fake();
        $experiment = $this->makeExperiment(ExperimentStatus::Iterating);

        $this->runJob($experiment);

        $this->assertSame(ExperimentStatus::Planning, $experiment->fresh()?->status);
        $this->assertTrue(ExperimentStateTransition::withoutGlobalScopes()
            ->where('experiment_id', $experiment->id)
            ->where('from_state', 'iterating')
            ->where('to_state', 'planning')
            ->where('reason', 'Iteration 2: re-entering planning')
            ->exists());
    }

    public function test_iterating_workflow_experiment_resets_steps_and_transitions_to_executing(): void
    {
        Queue::fake();
        $experiment = $this->makeExperiment(ExperimentStatus::Iterating, withWorkflow: true);
        $step = $this->makeStep($experiment, 'completed', ['result' => 'done']);

        $this->runJob($experiment);

        $step->refresh();
        $this->assertSame('pending', $step->status);
        $this->assertNull($step->output);
        $this->assertSame(ExperimentStatus::Executing, $experiment->fresh()?->status);
        $this->assertTrue(ExperimentStateTransition::withoutGlobalScopes()
            ->where('experiment_id', $experiment->id)
            ->where('to_state', 'executing')
            ->where('reason', 'Iteration 2: re-executing workflow')
            ->exists());
        // The nested Executing transition queues the next run instead of executing inline.
        Queue::assertPushed(StartExperimentExecutionJob::class);
    }

    public function test_executing_workflow_experiment_runs_graph_executor(): void
    {
        $experiment = $this->makeExperiment(ExperimentStatus::Executing, withWorkflow: true);
        $this->makeStep($experiment);

        $graph = Mockery::mock(WorkflowGraphExecutor::class);
        $graph->shouldReceive('execute')->once();
        $this->app->instance(WorkflowGraphExecutor::class, $graph);
        $playbook = Mockery::mock(PlaybookExecutor::class);
        $playbook->shouldNotReceive('execute');
        $this->app->instance(PlaybookExecutor::class, $playbook);

        $this->runJob($experiment);
    }

    public function test_executing_legacy_playbook_runs_playbook_executor(): void
    {
        $experiment = $this->makeExperiment(ExperimentStatus::Executing);
        $this->makeStep($experiment);

        $graph = Mockery::mock(WorkflowGraphExecutor::class);
        $graph->shouldNotReceive('execute');
        $this->app->instance(WorkflowGraphExecutor::class, $graph);
        $playbook = Mockery::mock(PlaybookExecutor::class);
        $playbook->shouldReceive('execute')->once();
        $this->app->instance(PlaybookExecutor::class, $playbook);

        $this->runJob($experiment);
    }

    public function test_state_guard_skips_when_status_changed(): void
    {
        Queue::fake();
        $this->forbidExecutors();

        foreach ([ExperimentStatus::Killed, ExperimentStatus::Completed] as $status) {
            $experiment = $this->makeExperiment($status, withWorkflow: true);
            $this->makeStep($experiment);

            $this->runJob($experiment);

            $this->assertSame($status, $experiment->fresh()?->status);
            $this->assertFalse(ExperimentStateTransition::withoutGlobalScopes()
                ->where('experiment_id', $experiment->id)
                ->exists());
        }
    }

    public function test_job_is_dispatched_after_commit(): void
    {
        $this->assertTrue((new StartExperimentExecutionJob('x', null))->afterCommit);
    }

    public function test_failed_marks_executing_experiment_execution_failed(): void
    {
        Queue::fake();
        $experiment = $this->makeExperiment(ExperimentStatus::Executing, withWorkflow: true);

        (new StartExperimentExecutionJob($experiment->id, $this->team->id))
            ->failed(new \RuntimeException('executor exploded'));

        $this->assertSame(ExperimentStatus::ExecutionFailed, $experiment->fresh()?->status);
        $this->assertTrue(ExperimentStateTransition::withoutGlobalScopes()
            ->where('experiment_id', $experiment->id)
            ->where('from_state', 'executing')
            ->where('to_state', 'execution_failed')
            ->where('reason', 'Execution start failed: executor exploded')
            ->exists());
    }

    public function test_failed_leaves_non_executing_experiment_untouched(): void
    {
        Queue::fake();
        $experiment = $this->makeExperiment(ExperimentStatus::Iterating);

        (new StartExperimentExecutionJob($experiment->id, $this->team->id))
            ->failed(new \RuntimeException('boom'));

        $this->assertSame(ExperimentStatus::Iterating, $experiment->fresh()?->status);
    }

    public function test_missing_experiment_is_noop(): void
    {
        Queue::fake();
        $this->forbidExecutors();

        $this->runJob((string) Str::uuid());

        $this->assertSame(0, ExperimentStateTransition::withoutGlobalScopes()->count());
    }
}
