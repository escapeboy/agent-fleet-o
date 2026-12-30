<?php

namespace Tests\Feature\Domain\Project;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Assistant\Models\AssistantConversation;
use App\Domain\Crew\Actions\FailCrewExecutionForBudgetAction;
use App\Domain\Crew\Actions\TerminateCrewExecutionAction;
use App\Domain\Crew\Enums\CrewBudgetBlockReason;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Jobs\CoordinatorDecisionJob;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Crew\Services\CrewChatRoomOrchestrator;
use App\Domain\Crew\Services\CrewOrchestrator;
use App\Domain\Outbound\Actions\SendOutboundAction;
use App\Domain\Outbound\Models\OutboundAction;
use App\Domain\Outbound\Models\OutboundProposal;
use App\Domain\Project\Actions\SyncProjectRunWithCrewExecutionAction;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Enums\ProjectStatus;
use App\Domain\Project\Jobs\DeliverWorkflowResultsJob;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Services\NotificationService;
use App\Domain\Webhook\Actions\SendWebhookAction;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Models\Artifact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Mockery;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class SyncProjectRunWithCrewExecutionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Crew $crew;

    /** @var list<array{event: string, data: array<string, mixed>}> */
    private array $webhooks = [];

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->crew = Crew::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);

        $sender = Mockery::mock(SendWebhookAction::class);
        $sender->shouldReceive('execute')->andReturnUsing(function (string $event, array $data): int {
            // The run's own crew.execution.* events are covered by CrewExecutionWebhookTest.
            if (! str_starts_with($event, 'crew.execution.')) {
                $this->webhooks[] = ['event' => $event, 'data' => $data];
            }

            return 1;
        });
        $this->app->instance(SendWebhookAction::class, $sender);

        Bus::fake();
    }

    public function test_completed_execution_completes_the_run_once(): void
    {
        [$project, $run, $execution] = $this->makeRun(['delivery_config' => ['channel' => 'webhook']]);

        $execution->update([
            'status' => CrewExecutionStatus::Completed,
            'total_cost_credits' => 42,
            'final_output' => ['response' => 'The digest'],
        ]);
        app(SyncProjectRunWithCrewExecutionAction::class)->execute($execution);

        $run = $run->fresh();
        $this->assertSame(ProjectRunStatus::Completed, $run->status);
        $this->assertSame(42, $run->spend_credits);
        $this->assertSame('The digest', $run->output_summary);
        $this->assertNotNull($run->completed_at);
        $this->assertSame(1, $project->fresh()->successful_runs);
        $this->assertSame(42, $project->fresh()->total_spend_credits);
        $this->assertSame(ProjectStatus::Completed, $project->fresh()->status);
        Bus::assertDispatchedTimes(DeliverWorkflowResultsJob::class, 1);
        $this->assertCount(1, $this->webhooks);
        $this->assertSame('project.run.completed', $this->webhooks[0]['event']);
        $this->assertNull($this->webhooks[0]['data']['experiment_id']);
        $this->assertSame($execution->id, $this->webhooks[0]['data']['crew_execution_id']);
        $this->assertSame(42, $this->webhooks[0]['data']['cost_credits']);
        $this->assertSame(1, Activity::query()->where('description', 'project.run.completed')->count());
    }

    public function test_failed_execution_fails_the_run_and_notifies_the_conversation(): void
    {
        [$project, $run, $execution] = $this->makeRun();
        $conversation = AssistantConversation::create(['team_id' => $this->team->id, 'user_id' => $this->user->id]);
        $run->update(['triggered_by_conversation_id' => $conversation->id]);
        $this->mock(NotificationService::class)
            ->shouldReceive('notify')
            ->once()
            ->withArgs(fn (...$args) => in_array('delegation_complete', $args, true));

        $execution->update(['status' => CrewExecutionStatus::Failed, 'error_message' => 'QA broke']);

        $this->assertSame(ProjectRunStatus::Failed, $run->fresh()->status);
        $this->assertSame('QA broke', $run->fresh()->error_message);
        $this->assertSame(1, $project->fresh()->failed_runs);
        $this->assertSame('project.run.failed', $this->webhooks[0]['event']);
    }

    public function test_budget_failure_and_termination_sync_without_model_events(): void
    {
        [$project, $run, $execution] = $this->makeRun(type: 'continuous');
        app(FailCrewExecutionForBudgetAction::class)->execute($execution, CrewBudgetBlockReason::TeamCreditsExhausted);
        $this->assertSame(ProjectRunStatus::Failed, $run->fresh()->status);

        [, $second, $other] = $this->makeRun(project: $project);
        app(TerminateCrewExecutionAction::class)->execute($other);
        $this->assertSame(ProjectRunStatus::Failed, $second->fresh()->status);
        $this->assertSame(2, $project->fresh()->failed_runs);
    }

    public function test_orchestrator_failure_syncs_the_run_at_once(): void
    {
        [$project, $run, $execution] = $this->makeRun(type: 'continuous');
        $validated = $this->makeTask($execution, 1, CrewTaskStatus::Validated);
        $failed = $this->makeTask($execution, 2, CrewTaskStatus::QaFailed);
        $this->makeTask($execution, 3, CrewTaskStatus::Blocked, [$failed->id]);

        app(CrewOrchestrator::class)->onTaskValidated($execution, $validated);

        $this->assertSame(CrewExecutionStatus::Failed, $execution->getAttribute('status'));
        $this->assertSame(ProjectRunStatus::Failed, $run->fresh()->status);
        $this->assertSame($execution->error_message, $run->fresh()->error_message);
        $this->assertSame(1, $project->fresh()->failed_runs);
        $this->assertCount(1, $this->webhooks);
    }

    public function test_coordinator_failure_syncs_the_run_at_once(): void
    {
        [$project, $run, $execution] = $this->makeRun(type: 'continuous');
        $execution->update(['config_snapshot' => [
            'process_type' => CrewProcessType::Hierarchical->value,
            'coordinator' => ['id' => $this->crew->coordinator_agent_id],
            'workers' => [],
        ]]);
        $this->mock(AiGatewayInterface::class)->shouldReceive('complete')->andThrow(new \RuntimeException('Gateway down'));

        app()->call([new CoordinatorDecisionJob($execution->id, $this->team->id), 'handle']);

        $this->assertSame(ProjectRunStatus::Failed, $run->fresh()->status);
        $this->assertSame('Coordinator decision failed: Gateway down', $run->fresh()->error_message);
        $this->assertSame(1, $project->fresh()->failed_runs);
        $this->assertCount(1, $this->webhooks);
    }

    public function test_reopened_execution_reverses_the_recorded_result(): void
    {
        [$project, $run, $execution] = $this->makeRun(type: 'continuous');
        $execution->update(['status' => CrewExecutionStatus::Completed, 'total_cost_credits' => 10]);

        $execution->update(['status' => CrewExecutionStatus::Executing]);

        $run = $run->fresh();
        $this->assertSame(ProjectRunStatus::Running, $run->status);
        $this->assertNull($run->completed_at);
        $this->assertSame(0, $run->spend_credits);
        $this->assertSame(0, $project->fresh()->successful_runs);
        $this->assertSame(0, $project->fresh()->total_spend_credits);

        $execution->update(['status' => CrewExecutionStatus::Paused]);
        $this->assertSame(ProjectRunStatus::Running, $run->fresh()->status);
    }

    public function test_reopen_after_project_restart_keeps_the_counters(): void
    {
        [$project, , $execution] = $this->makeRun(type: 'continuous');
        $execution->update(['status' => CrewExecutionStatus::Completed, 'total_cost_credits' => 10]);
        $project->update(['started_at' => now()->addMinute(), 'successful_runs' => 0, 'total_spend_credits' => 5]);

        $execution->update(['status' => CrewExecutionStatus::Executing]);

        $this->assertSame(5, $project->fresh()->total_spend_credits);
    }

    public function test_cost_of_a_task_in_flight_at_termination_reaches_the_project(): void
    {
        [$project, $run, $execution] = $this->makeRun(type: 'continuous');
        $execution->update(['total_cost_credits' => 5]);
        $task = $this->makeTask($execution, 1, CrewTaskStatus::Assigned);
        $this->mock(ExecuteAgentAction::class)->shouldReceive('execute')->once()->andReturnUsing(function () use ($execution): array {
            app(TerminateCrewExecutionAction::class)->execute(CrewExecution::withoutGlobalScopes()->findOrFail($execution->id));

            return ['output' => ['response' => 'late'], 'execution' => (object) ['cost_credits' => 7, 'duration_ms' => 1]];
        });

        app()->call([new ExecuteCrewTaskJob($execution->id, $task->id, $this->team->id), 'handle']);

        $this->assertSame(ProjectRunStatus::Failed, $run->fresh()->status);
        $this->assertSame(12, $run->fresh()->spend_credits);
        $this->assertSame(12, $project->fresh()->total_spend_credits);
        $this->assertSame(12, $project->fresh()->periodSpend('daily'));
        $this->assertSame(1, $project->fresh()->failed_runs);
        $this->assertCount(1, $this->webhooks);
    }

    public function test_cost_of_a_chat_room_turn_in_flight_at_termination_reaches_the_project(): void
    {
        [$project, $run, $execution] = $this->makeRun(type: 'continuous');
        CrewMember::factory()->create([
            'crew_id' => $this->crew->id,
            'agent_id' => $this->crew->coordinator_agent_id,
            'role' => 'worker',
        ]);
        $this->mock(ExecuteAgentAction::class)->shouldReceive('execute')->once()->andReturnUsing(function () use ($execution): array {
            app(TerminateCrewExecutionAction::class)->execute(CrewExecution::withoutGlobalScopes()->findOrFail($execution->id));

            return ['output' => ['response' => 'late'], 'execution' => (object) ['cost_credits' => 4, 'duration_ms' => 1]];
        });

        app(CrewChatRoomOrchestrator::class)->start($execution);

        $this->assertSame(ProjectRunStatus::Failed, $run->fresh()->status);
        $this->assertSame(4, $run->fresh()->spend_credits);
        $this->assertSame(4, $project->fresh()->total_spend_credits);
    }

    public function test_late_cost_after_a_project_restart_stays_out_of_the_new_total(): void
    {
        [$project, $run, $execution] = $this->makeRun(type: 'continuous');
        $execution->update(['status' => CrewExecutionStatus::Completed, 'total_cost_credits' => 10]);
        $project->fresh()->update(['started_at' => now()->addMinute(), 'total_spend_credits' => 0]);

        $execution->increment('total_cost_credits', 3);

        $this->assertSame(13, $run->fresh()->spend_credits);
        $this->assertSame(0, $project->fresh()->total_spend_credits);
    }

    public function test_delivery_sends_the_final_output_of_a_crew_run(): void
    {
        [$project, $run, $execution] = $this->makeRun([
            'delivery_config' => ['channel' => 'webhook', 'target' => 'https://example.com/hook'],
        ]);
        $execution->update(['status' => CrewExecutionStatus::Completed, 'final_output' => ['response' => 'The digest']]);
        Artifact::create([
            'team_id' => $this->team->id,
            'type' => 'report',
            'name' => 'Unrelated artifact',
            'current_version' => 1,
        ]);
        $this->mock(SendOutboundAction::class)->shouldReceive('execute')->once()->andReturn(new OutboundAction);

        app()->call([new DeliverWorkflowResultsJob($run->id), 'handle']);

        $proposal = OutboundProposal::withoutGlobalScopes()->sole();
        $this->assertSame($project->team_id, $proposal->team_id);
        $this->assertNull($proposal->experiment_id);
        $this->assertSame('The digest', $proposal->content['body']);
        $this->assertSame('https://example.com/hook', $proposal->target['url']);
    }

    public function test_recovery_command_syncs_stale_crew_runs(): void
    {
        [, $run, $execution] = $this->makeRun();
        CrewExecution::withoutGlobalScopes()->whereKey($execution->id)
            ->update(['status' => CrewExecutionStatus::Completed->value]);

        $this->artisan('tasks:recover-stuck')->assertSuccessful();

        $this->assertSame(ProjectRunStatus::Completed, $run->fresh()->status);
    }

    public function test_standalone_execution_is_ignored(): void
    {
        [, , $execution] = $this->makeRun();
        ProjectRun::query()->delete();

        $this->assertFalse(app(SyncProjectRunWithCrewExecutionAction::class)->execute($execution));
    }

    /** @param  list<string>  $dependsOn */
    private function makeTask(CrewExecution $execution, int $order, CrewTaskStatus $status, array $dependsOn = []): CrewTaskExecution
    {
        return CrewTaskExecution::create([
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->crew->coordinator_agent_id,
            'title' => "Task {$order}",
            'description' => 'Work',
            'status' => $status,
            'depends_on' => $dependsOn,
            'sort_order' => $order,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{Project, ProjectRun, CrewExecution}
     */
    private function makeRun(array $attributes = [], string $type = 'one_shot', ?Project $project = null): array
    {
        $project ??= Project::factory()->active()->create($attributes + [
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'crew_id' => $this->crew->id,
            'type' => $type,
        ]);

        $execution = CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'goal' => 'Sync test',
            'status' => CrewExecutionStatus::Executing,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'total_cost_credits' => 0,
            'started_at' => now(),
        ]);

        $run = ProjectRun::factory()->create([
            'project_id' => $project->id,
            'run_number' => $project->runs()->count() + 1,
            'status' => ProjectRunStatus::Running,
            'crew_execution_id' => $execution->id,
            'started_at' => now(),
        ]);

        return [$project, $run, $execution];
    }
}
