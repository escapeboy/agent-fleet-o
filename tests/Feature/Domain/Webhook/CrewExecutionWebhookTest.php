<?php

namespace Tests\Feature\Domain\Webhook;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Actions\CollectCrewArtifactsAction;
use App\Domain\Crew\Actions\FailCrewExecutionForBudgetAction;
use App\Domain\Crew\Actions\SynthesizeResultAction;
use App\Domain\Crew\Actions\ValidateTaskOutputAction;
use App\Domain\Crew\Enums\CrewBudgetBlockReason;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Events\CrewExecuted;
use App\Domain\Crew\Jobs\CoordinatorDecisionJob;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Services\CrewChatRoomOrchestrator;
use App\Domain\Crew\Services\CrewOrchestrator;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Services\NotificationService;
use App\Domain\Webhook\Actions\SendWebhookAction;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\Services\ProviderResolver;
use App\Mcp\Tools\Webhook\WebhookCreateTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Mockery;
use Spatie\WebhookServer\CallWebhookJob;
use Tests\TestCase;

/**
 * crew.execution.completed / failed fire on every path that completes or fails a
 * crew run.
 */
class CrewExecutionWebhookTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Crew $crew;

    private QueueFake $queue;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ssrf.validate_host' => false]);
        $this->queue = Queue::fake();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $coordinator = Agent::factory()->for($this->team)->create();
        $qa = Agent::factory()->for($this->team)->create();
        $this->crew = Crew::factory()->for($this->team)->create([
            'user_id' => $user->id,
            'name' => 'Research Crew',
            'coordinator_agent_id' => $coordinator->id,
            'qa_agent_id' => $qa->id,
        ]);
    }

    /**
     * @param  array<int, string>  $events
     */
    private function endpoint(array $events, ?Team $team = null, string $url = 'https://partner.test/hook'): WebhookEndpoint
    {
        return WebhookEndpoint::create([
            'team_id' => ($team ?? $this->team)->id,
            'name' => 'Partner',
            'url' => $url,
            'secret' => 'shhh',
            'events' => $events,
            'is_active' => true,
            'retry_config' => ['max_retries' => 3],
        ]);
    }

    /**
     * @param  array<model-property<CrewExecution>, mixed>  $attributes
     */
    private function makeExecution(array $attributes = []): CrewExecution
    {
        return CrewExecution::create($attributes + [
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'goal' => 'Write a report',
            'status' => CrewExecutionStatus::Executing,
            'config_snapshot' => ['process_type' => 'sequential'],
            'started_at' => now(),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function sent(): array
    {
        return $this->queue->pushed(CallWebhookJob::class)
            ->map(fn (CallWebhookJob $job): array => ['url' => $job->webhookUrl, ...$job->payload])
            ->values()
            ->all();
    }

    private function mockSynthesis(): void
    {
        Event::fake([CrewExecuted::class]);

        $synth = Mockery::mock(SynthesizeResultAction::class);
        $synth->shouldReceive('execute')->andReturn(['result' => ['text' => 'secret output'], 'cost' => 0]);
        $this->app->instance(SynthesizeResultAction::class, $synth);

        $validator = Mockery::mock(ValidateTaskOutputAction::class);
        $validator->shouldReceive('execute')->andReturn(
            ['passed' => true, 'score' => 0.8, 'feedback' => 'fb', 'issues' => [], 'unverified' => []],
        );
        $this->app->instance(ValidateTaskOutputAction::class, $validator);

        $artifacts = Mockery::mock(CollectCrewArtifactsAction::class);
        $artifacts->shouldReceive('execute')->andReturn(collect());
        $this->app->instance(CollectCrewArtifactsAction::class, $artifacts);

        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('notifyTeam');
        $this->app->instance(NotificationService::class, $notifications);
    }

    public function test_synthesis_sends_one_completed_event_without_goal_or_output(): void
    {
        $this->endpoint(['crew.execution.completed']);
        $this->mockSynthesis();
        $execution = $this->makeExecution();

        app(CrewOrchestrator::class)->synthesizeAndComplete($execution);

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('crew.execution.completed', $sent[0]['event']);
        $data = $sent[0]['data'];
        $this->assertSame($execution->id, $data['id']);
        $this->assertSame($this->crew->id, $data['crew_id']);
        $this->assertSame('Research Crew', $data['crew_name']);
        $this->assertSame('completed', $data['status']);
        $this->assertEqualsWithDelta(0.8, $data['quality_score'], 0.0001);
        $this->assertNotNull($data['completed_at']);
        $this->assertNull($data['error_message']);
        $this->assertNull($data['reason']);
        $this->assertArrayNotHasKey('final_output', $data);
        $this->assertArrayNotHasKey('goal', $data);
    }

    public function test_chat_room_without_workers_sends_failed(): void
    {
        $this->endpoint(['*']);
        $execution = $this->makeExecution();

        app(CrewChatRoomOrchestrator::class)->start($execution);

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('crew.execution.failed', $sent[0]['event']);
        $this->assertSame('No worker members for chat room.', $sent[0]['data']['error_message']);
    }

    public function test_completion_without_crew_executed_event_sends_completed(): void
    {
        $this->endpoint(['*']);

        $this->makeExecution()->update(['status' => CrewExecutionStatus::Completed, 'completed_at' => now()]);

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('crew.execution.completed', $sent[0]['event']);
    }

    public function test_job_failure_sends_failed_once(): void
    {
        $this->endpoint(['*']);
        $execution = $this->makeExecution();
        $job = new ExecuteCrewJob($execution->id, $this->team->id);

        $job->failed(new \RuntimeException(str_repeat('x', 600)));
        $job->failed(new \RuntimeException('again'));

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('crew.execution.failed', $sent[0]['event']);
        $this->assertSame(str_repeat('x', 500), $sent[0]['data']['error_message']);
    }

    public function test_run_budget_cap_sends_failed_with_reason(): void
    {
        $this->endpoint(['*']);
        $execution = $this->makeExecution(['max_credits_per_run' => 5, 'total_cost_credits' => 6]);

        $execution->markRunBudgetExceeded();

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('crew.execution.failed', $sent[0]['event']);
        $this->assertSame('run_budget_exceeded', $sent[0]['data']['reason']);
        $this->assertSame(6, $sent[0]['data']['total_cost_credits']);
    }

    public function test_orchestrator_failure_sends_failed_once(): void
    {
        $this->endpoint(['*']);
        $synth = Mockery::mock(SynthesizeResultAction::class);
        $synth->shouldReceive('execute')->andThrow(new \RuntimeException('boom'));
        $this->app->instance(SynthesizeResultAction::class, $synth);
        $execution = $this->makeExecution();

        app(CrewOrchestrator::class)->synthesizeAndComplete($execution);
        app(CrewOrchestrator::class)->synthesizeAndComplete($execution);

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('crew.execution.failed', $sent[0]['event']);
        $this->assertSame('Synthesis failed: boom', $sent[0]['data']['error_message']);
    }

    public function test_coordinator_decision_failure_sends_failed(): void
    {
        $this->endpoint(['*']);
        $execution = $this->makeExecution(['config_snapshot' => [
            'process_type' => 'hierarchical',
            'coordinator' => ['id' => $this->crew->coordinator_agent_id],
            'workers' => [],
        ]]);
        $this->mock(AiGatewayInterface::class)
            ->shouldReceive('complete')
            ->andThrow(new \RuntimeException('boom'));

        (new CoordinatorDecisionJob($execution->id, $this->team->id))
            ->handle(app(AiGatewayInterface::class), app(ProviderResolver::class));

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('crew.execution.failed', $sent[0]['event']);
        $this->assertSame('Coordinator decision failed: boom', $sent[0]['data']['error_message']);
    }

    public function test_budget_block_sends_failed_once(): void
    {
        $this->endpoint(['*']);
        $execution = $this->makeExecution();
        $action = app(FailCrewExecutionForBudgetAction::class);

        $this->assertTrue($action->execute($execution, CrewBudgetBlockReason::TeamCreditsExhausted));
        $this->assertFalse($action->execute($execution, CrewBudgetBlockReason::TeamCreditsExhausted));

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('crew.execution.failed', $sent[0]['event']);
        $this->assertSame('team_credits_exhausted', $sent[0]['data']['reason']);
    }

    public function test_pause_terminate_and_updates_of_ended_runs_send_nothing(): void
    {
        $this->endpoint(['*']);
        $ended = $this->makeExecution(['status' => CrewExecutionStatus::Completed]);
        $terminated = $this->makeExecution();

        $this->makeExecution()->update(['status' => CrewExecutionStatus::Paused]);
        $terminated->update(['status' => CrewExecutionStatus::Terminated]);
        $terminated->update(['status' => CrewExecutionStatus::Failed]);
        $ended->update(['total_cost_credits' => 3]);

        Queue::assertNotPushed(CallWebhookJob::class);
    }

    public function test_completed_to_failed_and_a_second_failure_after_resume_send_events(): void
    {
        $this->endpoint(['*']);
        $execution = $this->makeExecution(['status' => CrewExecutionStatus::Completed]);

        $execution->update(['status' => CrewExecutionStatus::Failed]);
        $execution->update(['status' => CrewExecutionStatus::Executing]);
        $execution->update(['status' => CrewExecutionStatus::Failed]);

        $this->assertSame(
            ['crew.execution.failed', 'crew.execution.failed'],
            array_column($this->sent(), 'event'),
        );
    }

    public function test_only_subscribed_endpoints_of_the_run_team_receive_it(): void
    {
        $other = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        $this->endpoint(['*'], $other, 'https://other-team.test/hook');
        $this->endpoint(['experiment.completed'], url: 'https://unsubscribed.test/hook');
        $this->endpoint(['crew.execution.failed'], url: 'https://subscribed.test/hook');
        $this->endpoint(['*'], url: 'https://wildcard.test/hook');

        $this->makeExecution()->update(['status' => CrewExecutionStatus::Failed]);

        $this->assertEqualsCanonicalizing(
            ['https://subscribed.test/hook', 'https://wildcard.test/hook'],
            array_column($this->sent(), 'url'),
        );
    }

    public function test_a_webhook_exception_does_not_affect_the_run(): void
    {
        $this->mockSynthesis();
        $sender = Mockery::mock(SendWebhookAction::class);
        $sender->shouldReceive('execute')->once()->andThrow(new \RuntimeException('boom'));
        $this->app->instance(SendWebhookAction::class, $sender);
        $execution = $this->makeExecution();

        app(CrewOrchestrator::class)->synthesizeAndComplete($execution);

        $this->assertSame(CrewExecutionStatus::Completed, $execution->refresh()->status);
    }

    public function test_webhook_create_tool_description_names_both_crew_events(): void
    {
        $description = app(WebhookCreateTool::class)->description();

        $this->assertStringContainsString('crew.execution.completed', $description);
        $this->assertStringContainsString('crew.execution.failed', $description);
    }
}
