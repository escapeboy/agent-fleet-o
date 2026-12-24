<?php

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\AgentChatProtocol\Enums\ExternalAgentStatus;
use App\Domain\AgentChatProtocol\Models\ExternalAgent;
use App\Domain\Crew\Actions\DecomposeGoalAction;
use App\Domain\Crew\Actions\SynthesizeResultAction;
use App\Domain\Crew\Actions\ValidateTaskOutputAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewMemberRole;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Jobs\CoordinatorDecisionJob;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Jobs\ValidateCrewTaskJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewChatMessage;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Crew\Services\CrewChatRoomOrchestrator;
use App\Domain\Crew\Services\CrewExecutionScope;
use App\Domain\Crew\Services\CrewExternalMemberDispatcher;
use App\Domain\Crew\Services\CrewOrchestrator;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Infrastructure\AI\Services\ProviderResolver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Sleep;
use Mockery\MockInterface;
use Tests\TestCase;

class CrewTerminateStopsWorkTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    private Crew $crew;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->crew = Crew::factory()->create([
            'team_id' => $this->team->id,
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);
    }

    public function test_task_job_does_not_call_agent_for_terminated_run(): void
    {
        $this->mock(ExecuteAgentAction::class, fn (MockInterface $m) => $m->shouldNotReceive('execute'));
        $execution = $this->makeExecution(CrewExecutionStatus::Terminated);
        $task = $this->makeTask($execution, CrewTaskStatus::Assigned);
        Bus::fake();

        $this->runTaskJob($execution, $task);

        $this->assertSame(CrewTaskStatus::Assigned, $task->fresh()?->status);
        Bus::assertNothingDispatched();
    }

    public function test_in_flight_task_keeps_output_and_cost_but_is_not_validated(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Executing);
        $task = $this->makeTask($execution, CrewTaskStatus::Assigned);
        $this->mock(ExecuteAgentAction::class, function (MockInterface $m) use ($execution) {
            $m->shouldReceive('execute')->once()->andReturnUsing(function () use ($execution) {
                $this->terminate($execution);

                return ['output' => ['response' => 'done'], 'execution' => (object) ['cost_credits' => 7]];
            });
        });
        Bus::fake();

        $this->runTaskJob($execution, $task);

        $this->assertSame(['response' => 'done'], $task->fresh()?->output);
        $fresh = $execution->fresh();
        $this->assertSame(7, $fresh?->total_cost_credits);
        $this->assertSame(CrewExecutionStatus::Terminated, $fresh->status);
        Bus::assertNotDispatched(ValidateCrewTaskJob::class);
    }

    public function test_validate_job_does_not_call_qa_for_terminated_run(): void
    {
        $this->mock(ValidateTaskOutputAction::class, function (MockInterface $m) {
            $m->shouldNotReceive('execute');
            $m->shouldNotReceive('executeParallel');
        });
        $execution = $this->makeExecution(CrewExecutionStatus::Terminated);
        $task = $this->makeTask($execution, CrewTaskStatus::Completed);
        Bus::fake();

        (new ValidateCrewTaskJob($execution->id, $task->id, $this->team->id))
            ->handle(app(ValidateTaskOutputAction::class), app(CrewOrchestrator::class));

        $this->assertSame(CrewTaskStatus::Completed, $task->fresh()?->status);
        Bus::assertNothingDispatched();
    }

    public function test_task_callbacks_dispatch_nothing_for_terminated_run(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Terminated);
        $done = $this->makeTask($execution, CrewTaskStatus::Validated);
        $blocked = $this->makeTask($execution, CrewTaskStatus::Blocked, 2, [$done->id]);
        $rejected = $this->makeTask($execution, CrewTaskStatus::NeedsRevision, 3);
        $failed = $this->makeTask($execution, CrewTaskStatus::Failed, 4);
        Bus::fake();

        $orchestrator = app(CrewOrchestrator::class);
        $orchestrator->onTaskValidated($execution, $done);
        $orchestrator->onTaskRejected($execution, $rejected);
        $orchestrator->onTaskFailed($execution, $failed);

        Bus::assertNothingDispatched();
        $this->assertSame(CrewTaskStatus::Blocked, $blocked->fresh()?->status);
        $this->assertSame(CrewTaskStatus::NeedsRevision, $rejected->fresh()?->status);
        $this->assertSame(CrewTaskStatus::Failed, $failed->fresh()?->status);
    }

    public function test_run_terminated_during_planning_stays_terminated(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Planning);
        $this->mock(DecomposeGoalAction::class, function (MockInterface $m) {
            $m->shouldReceive('execute')->once()->andReturnUsing(function (CrewExecution $e) {
                $task = $this->makeTask($e, CrewTaskStatus::Pending);
                $this->terminate($e);

                return [$task];
            });
        });
        Bus::fake();

        app(CrewOrchestrator::class)->run($execution);

        $this->assertSame(CrewExecutionStatus::Terminated, $execution->fresh()?->status);
        Bus::assertNothingDispatched();
    }

    public function test_planning_failure_after_terminate_does_not_overwrite_status(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Planning);
        $this->mock(DecomposeGoalAction::class, function (MockInterface $m) {
            $m->shouldReceive('execute')->once()->andReturnUsing(function (CrewExecution $e) {
                $this->terminate($e);

                throw new \RuntimeException('planner down');
            });
        });
        Bus::fake();

        app(CrewOrchestrator::class)->run($execution);

        $this->assertSame(CrewExecutionStatus::Terminated, $execution->fresh()?->status);
    }

    public function test_crew_job_failure_does_not_overwrite_terminated(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Terminated);

        (new ExecuteCrewJob($execution->id, $this->team->id))->failed(new \RuntimeException('timeout'));

        $this->assertSame(CrewExecutionStatus::Terminated, $execution->fresh()?->status);
    }

    public function test_synthesis_is_not_started_for_terminated_run(): void
    {
        $this->mock(SynthesizeResultAction::class, fn (MockInterface $m) => $m->shouldNotReceive('execute'));
        $execution = $this->makeExecution(CrewExecutionStatus::Terminated);

        app(CrewOrchestrator::class)->synthesizeAndComplete($execution);

        $this->assertSame(CrewExecutionStatus::Terminated, $execution->fresh()?->status);
    }

    public function test_terminate_during_synthesis_keeps_cost_and_skips_final_qa(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Executing);
        $this->mock(SynthesizeResultAction::class, function (MockInterface $m) {
            $m->shouldReceive('execute')->once()->andReturnUsing(function (CrewExecution $e) {
                $this->terminate($e);

                return ['result' => ['response' => 'all'], 'cost' => 5];
            });
        });
        $this->mock(ValidateTaskOutputAction::class, fn (MockInterface $m) => $m->shouldNotReceive('execute'));

        app(CrewOrchestrator::class)->synthesizeAndComplete($execution);

        $fresh = $execution->fresh();
        $this->assertSame(CrewExecutionStatus::Terminated, $fresh?->status);
        $this->assertSame(5, $fresh->total_cost_credits);
    }

    public function test_terminate_during_final_qa_does_not_complete_the_run(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Executing);
        $this->mock(SynthesizeResultAction::class, function (MockInterface $m) {
            $m->shouldReceive('execute')->once()->andReturn(['result' => ['response' => 'all'], 'cost' => 5]);
        });
        $this->mock(ValidateTaskOutputAction::class, function (MockInterface $m) use ($execution) {
            $m->shouldReceive('execute')->once()->andReturnUsing(function () use ($execution) {
                $this->terminate($execution);

                return ['passed' => true, 'score' => 0.9, 'feedback' => '', 'issues' => []];
            });
        });

        app(CrewOrchestrator::class)->synthesizeAndComplete($execution);

        $this->assertSame(CrewExecutionStatus::Terminated, $execution->fresh()?->status);
    }

    public function test_failed_final_qa_is_not_retried_after_terminate(): void
    {
        Sleep::fake();
        $execution = $this->makeExecution(CrewExecutionStatus::Executing);
        $this->mock(SynthesizeResultAction::class, function (MockInterface $m) {
            $m->shouldReceive('execute')->once()->andReturn(['result' => ['response' => 'all'], 'cost' => 5]);
        });
        $this->mock(ValidateTaskOutputAction::class, function (MockInterface $m) use ($execution) {
            $m->shouldReceive('execute')->once()->andReturnUsing(function () use ($execution) {
                $this->terminate($execution);

                throw new \RuntimeException('qa down');
            });
        });

        app(CrewOrchestrator::class)->synthesizeAndComplete($execution);

        $this->assertSame(CrewExecutionStatus::Terminated, $execution->fresh()?->status);
    }

    public function test_fanout_stops_calling_members_after_terminate(): void
    {
        foreach (['one', 'two'] as $i => $name) {
            $external = ExternalAgent::create([
                'team_id' => $this->team->id,
                'name' => "Remote {$name}",
                'slug' => "remote-{$name}",
                'endpoint_url' => "https://example.com/{$name}",
                'status' => ExternalAgentStatus::Active,
            ]);
            CrewMember::create([
                'crew_id' => $this->crew->id,
                'agent_id' => null,
                'external_agent_id' => $external->id,
                'member_kind' => 'external',
                'role' => CrewMemberRole::Worker,
                'sort_order' => $i,
            ]);
        }
        CrewMember::create([
            'crew_id' => $this->crew->id,
            'agent_id' => $this->agent->id,
            'role' => CrewMemberRole::Worker,
            'sort_order' => 2,
            'config' => [],
        ]);
        $execution = $this->makeExecution(CrewExecutionStatus::Executing, CrewProcessType::Fanout);
        $this->mock(CrewExternalMemberDispatcher::class, function (MockInterface $m) use ($execution) {
            $m->shouldReceive('dispatch')->once()->andReturnUsing(fn () => $this->terminate($execution));
        });
        Bus::fake();

        app(CrewOrchestrator::class)->dispatchFanout($execution, new CrewExecutionScope($execution));

        Bus::assertBatchCount(0);
        $this->assertSame(CrewExecutionStatus::Terminated, $execution->fresh()?->status);
    }

    public function test_fanout_queues_no_internal_member_when_terminated_during_the_last_external_call(): void
    {
        $external = ExternalAgent::create([
            'team_id' => $this->team->id,
            'name' => 'Remote only',
            'slug' => 'remote-only',
            'endpoint_url' => 'https://example.com/only',
            'status' => ExternalAgentStatus::Active,
        ]);
        CrewMember::create([
            'crew_id' => $this->crew->id,
            'agent_id' => null,
            'external_agent_id' => $external->id,
            'member_kind' => 'external',
            'role' => CrewMemberRole::Worker,
            'sort_order' => 0,
        ]);
        CrewMember::create([
            'crew_id' => $this->crew->id,
            'agent_id' => $this->agent->id,
            'role' => CrewMemberRole::Worker,
            'sort_order' => 1,
            'config' => [],
        ]);
        $execution = $this->makeExecution(CrewExecutionStatus::Executing, CrewProcessType::Fanout);
        $this->mock(CrewExternalMemberDispatcher::class, function (MockInterface $m) use ($execution) {
            $m->shouldReceive('dispatch')->once()->andReturnUsing(fn () => $this->terminate($execution));
        });
        Bus::fake();

        app(CrewOrchestrator::class)->dispatchFanout($execution, new CrewExecutionScope($execution));

        Bus::assertBatchCount(0);
    }

    public function test_coordinator_creates_no_task_after_terminate(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Executing, CrewProcessType::Hierarchical);
        $this->mock(AiGatewayInterface::class, function (MockInterface $m) use ($execution) {
            $m->shouldReceive('complete')->once()->andReturnUsing(function () use ($execution) {
                $this->terminate($execution);

                return new AiResponseDTO(
                    content: '{"action":"delegate","task":{"title":"Next","description":"More"},"assigned_to":"self"}',
                    parsedOutput: null,
                    usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 3),
                    provider: 'anthropic',
                    model: 'test-model',
                    latencyMs: 1,
                );
            });
        });
        Bus::fake();

        (new CoordinatorDecisionJob($execution->id, $this->team->id))
            ->handle(app(AiGatewayInterface::class), app(ProviderResolver::class));

        $this->assertSame(0, CrewTaskExecution::where('crew_execution_id', $execution->id)->count());
        $this->assertSame(3, $execution->fresh()?->total_cost_credits);
        Bus::assertNothingDispatched();
    }

    public function test_coordinator_error_does_not_overwrite_terminated(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Executing, CrewProcessType::Hierarchical);
        $this->mock(AiGatewayInterface::class, function (MockInterface $m) use ($execution) {
            $m->shouldReceive('complete')->once()->andReturnUsing(function () use ($execution) {
                $this->terminate($execution);

                throw new \RuntimeException('provider down');
            });
        });

        (new CoordinatorDecisionJob($execution->id, $this->team->id))
            ->handle(app(AiGatewayInterface::class), app(ProviderResolver::class));

        $this->assertSame(CrewExecutionStatus::Terminated, $execution->fresh()?->status);
    }

    public function test_chat_room_stops_after_terminate_and_saves_cost(): void
    {
        foreach ([$this->agent, Agent::factory()->create(['team_id' => $this->team->id])] as $i => $worker) {
            CrewMember::create([
                'crew_id' => $this->crew->id,
                'agent_id' => $worker->id,
                'role' => CrewMemberRole::Worker,
                'sort_order' => $i,
                'config' => [],
            ]);
        }
        $execution = $this->makeExecution(CrewExecutionStatus::Executing, CrewProcessType::ChatRoom);
        $this->mock(ExecuteAgentAction::class, function (MockInterface $m) use ($execution) {
            $m->shouldReceive('execute')->once()->andReturnUsing(function () use ($execution) {
                $this->terminate($execution);

                return ['output' => ['response' => 'hello'], 'execution' => (object) ['cost_credits' => 4, 'duration_ms' => 1]];
            });
        });

        app(CrewChatRoomOrchestrator::class)->start($execution);

        $fresh = $execution->fresh();
        $this->assertSame(CrewExecutionStatus::Terminated, $fresh?->status);
        $this->assertSame(4, $fresh->total_cost_credits);
        $this->assertNull($fresh->final_output);
        $this->assertSame(2, CrewChatMessage::where('crew_execution_id', $execution->id)->count());
    }

    private function runTaskJob(CrewExecution $execution, CrewTaskExecution $task): void
    {
        (new ExecuteCrewTaskJob($execution->id, $task->id, $this->team->id))
            ->handle(app(ExecuteAgentAction::class));
    }

    private function terminate(CrewExecution $execution): void
    {
        CrewExecution::withoutGlobalScopes()->whereKey($execution->id)
            ->update(['status' => CrewExecutionStatus::Terminated]);
    }

    private function makeExecution(
        CrewExecutionStatus $status,
        CrewProcessType $processType = CrewProcessType::Sequential,
    ): CrewExecution {
        return CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'status' => $status,
            'goal' => 'Test terminate',
            'config_snapshot' => [
                'process_type' => $processType->value,
                'coordinator' => ['id' => $this->agent->id],
                'workers' => [],
            ],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'started_at' => now(),
        ]);
    }

    /**
     * @param  list<string>  $dependsOn
     */
    private function makeTask(CrewExecution $execution, CrewTaskStatus $status, int $order = 1, array $dependsOn = []): CrewTaskExecution
    {
        return CrewTaskExecution::create([
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->agent->id,
            'title' => "Task {$order}",
            'description' => "Task {$order} description",
            'status' => $status,
            'depends_on' => $dependsOn,
            'sort_order' => $order,
        ]);
    }
}
