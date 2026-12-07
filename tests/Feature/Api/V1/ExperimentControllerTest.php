<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Experiment\Events\ExperimentTransitioned;
use App\Domain\Experiment\Jobs\StartExperimentExecutionJob;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\PlaybookStep;
use App\Domain\Workflow\Models\Workflow;
use App\Domain\Workflow\Services\WorkflowGraphExecutor;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Mockery;

class ExperimentControllerTest extends ApiTestCase
{
    private function createExperiment(array $overrides = []): Experiment
    {
        /** @var array<model-property<Experiment>, mixed> $attributes */
        $attributes = array_merge([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'title' => 'Test Experiment',
            'thesis' => 'Testing hypothesis',
            'track' => 'growth',
            'status' => 'draft',
            'constraints' => [],
            'success_criteria' => [],
            'budget_cap_credits' => 10000,
            'budget_spent_credits' => 0,
            'max_iterations' => 10,
            'current_iteration' => 1,
            'max_outbound_count' => 100,
            'outbound_count' => 0,
        ], $overrides);

        return Experiment::create($attributes);
    }

    public function test_can_list_experiments(): void
    {
        $this->actingAsApiUser();
        $this->createExperiment(['title' => 'First']);
        $this->createExperiment(['title' => 'Second']);

        $response = $this->getJson('/api/v1/experiments');

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure([
                'data' => [['id', 'title', 'status', 'track']],
            ]);
    }

    public function test_can_filter_experiments_by_status(): void
    {
        $this->actingAsApiUser();
        $this->createExperiment(['title' => 'Draft', 'status' => 'draft']);
        $this->createExperiment(['title' => 'Completed', 'status' => 'completed']);

        $response = $this->getJson('/api/v1/experiments?filter[status]=draft');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Draft');
    }

    public function test_can_show_experiment(): void
    {
        $this->actingAsApiUser();
        $experiment = $this->createExperiment();

        $response = $this->getJson("/api/v1/experiments/{$experiment->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $experiment->id)
            ->assertJsonPath('data.title', 'Test Experiment');
    }

    public function test_can_create_experiment(): void
    {
        $this->actingAsApiUser();

        $response = $this->postJson('/api/v1/experiments', [
            'title' => 'New Experiment',
            'thesis' => 'Will this work?',
            'track' => 'revenue',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.title', 'New Experiment')
            ->assertJsonPath('data.status', 'draft');

        $this->assertDatabaseHas('experiments', ['title' => 'New Experiment']);
    }

    public function test_create_experiment_validates_input(): void
    {
        $this->actingAsApiUser();

        $response = $this->postJson('/api/v1/experiments', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['title', 'thesis', 'track']);
    }

    public function test_can_transition_experiment(): void
    {
        // Fake events to prevent pipeline listeners from firing
        Event::fake([ExperimentTransitioned::class]);

        $this->actingAsApiUser();
        $experiment = $this->createExperiment(['status' => 'draft']);

        $response = $this->postJson("/api/v1/experiments/{$experiment->id}/transition", [
            'status' => 'scoring',
            'reason' => 'Starting scoring phase',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'scoring');

        Event::assertDispatched(ExperimentTransitioned::class);
    }

    public function test_invalid_transition_returns_422_with_allowed_transitions(): void
    {
        Event::fake([ExperimentTransitioned::class]);

        $this->actingAsApiUser();
        $experiment = $this->createExperiment(['status' => 'draft']);

        $response = $this->postJson("/api/v1/experiments/{$experiment->id}/transition", [
            'status' => 'completed',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('error', 'invalid_transition')
            ->assertJsonPath('current_status', 'draft');

        $allowed = $response->json('allowed_transitions');
        $this->assertIsArray($allowed);
        $this->assertTrue(array_is_list($allowed));
        foreach (['scoring', 'planning', 'executing', 'killed'] as $status) {
            $this->assertContains($status, $allowed);
        }
        $this->assertNotContains('completed', $allowed);
        $this->assertStringContainsString('Invalid transition from [draft] to [completed]', (string) $response->json('message'));

        $this->assertSame('draft', $experiment->fresh()?->status->value);
        Event::assertNotDispatched(ExperimentTransitioned::class);
    }

    public function test_transition_with_failed_prerequisite_returns_422(): void
    {
        Event::fake([ExperimentTransitioned::class]);

        $this->actingAsApiUser();
        $experiment = $this->createExperiment([
            'status' => 'draft',
            'constraints' => ['workflow_graph' => ['nodes' => [['id' => 'start']], 'edges' => []]],
        ]);

        $response = $this->postJson("/api/v1/experiments/{$experiment->id}/transition", [
            'status' => 'executing',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('error', 'invalid_transition')
            ->assertJsonPath('current_status', 'draft')
            ->assertJsonPath('message', 'Cannot transition to Executing: no playbook steps materialized from workflow.');

        $allowed = $response->json('allowed_transitions');
        $this->assertIsArray($allowed);
        // allowed_transitions mirrors the transition map: executing is allowed
        // from draft by the map, only the prerequisite blocked it.
        $this->assertTrue(array_is_list($allowed));
        $this->assertContains('executing', $allowed);
        $this->assertContains('scoring', $allowed);

        $this->assertSame('draft', $experiment->fresh()?->status->value);
    }

    public function test_transition_to_executing_with_workflow_returns_200_even_if_executor_throws(): void
    {
        Queue::fake();

        $this->actingAsApiUser();
        $workflow = Workflow::factory()->create(['team_id' => $this->team->id, 'user_id' => $this->user->id]);
        $experiment = $this->createExperiment([
            'status' => 'draft',
            'workflow_id' => $workflow->id,
            'constraints' => ['workflow_graph' => ['nodes' => [['id' => 'start']], 'edges' => []]],
        ]);
        PlaybookStep::create([
            'experiment_id' => $experiment->id,
            'order' => 1,
            'status' => 'pending',
        ]);

        $executor = Mockery::mock(WorkflowGraphExecutor::class);
        $executor->shouldReceive('execute')->andThrow(new \RuntimeException('executor exploded'));
        $this->app->instance(WorkflowGraphExecutor::class, $executor);

        $response = $this->postJson("/api/v1/experiments/{$experiment->id}/transition", [
            'status' => 'executing',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'executing');

        $this->assertSame('executing', $experiment->fresh()?->status->value);
        Queue::assertPushed(StartExperimentExecutionJob::class, fn (StartExperimentExecutionJob $job) => $job->experimentId === $experiment->id);
    }

    public function test_unauthenticated_cannot_list_experiments(): void
    {
        $response = $this->getJson('/api/v1/experiments');

        $response->assertStatus(401);
    }
}
