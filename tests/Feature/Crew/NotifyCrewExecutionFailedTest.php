<?php

declare(strict_types=1);

namespace Tests\Feature\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Actions\CollectCrewArtifactsAction;
use App\Domain\Crew\Actions\SynthesizeResultAction;
use App\Domain\Crew\Actions\ValidateTaskOutputAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Events\CrewExecuted;
use App\Domain\Crew\Jobs\CoordinatorDecisionJob;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Crew\Services\CrewChatRoomOrchestrator;
use App\Domain\Crew\Services\CrewOrchestrator;
use App\Domain\Shared\Jobs\SendPushNotificationJob;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Domain\Shared\Notifications\AlertEmailNotification;
use App\Domain\Shared\Services\NotificationService;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\Services\ProviderResolver;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class NotifyCrewExecutionFailedTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private User $owner;

    private User $admin;

    private User $member;

    private Team $team;

    private Agent $agent;

    private Crew $crew;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Notification::fake();

        $this->owner = User::factory()->create();
        $this->creator = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->member = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->owner->id]);
        $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
        $this->team->users()->attach($this->creator->id, ['role' => 'member']);
        $this->team->users()->attach($this->admin->id, ['role' => 'admin']);
        $this->team->users()->attach($this->member->id, ['role' => 'member']);

        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->crew = Crew::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->creator->id,
            'name' => 'Alert crew',
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);
    }

    public function test_run_whose_tasks_all_failed_alerts_creator_owner_and_admin(): void
    {
        $execution = $this->makeExecution();
        $task = CrewTaskExecution::create([
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->agent->id,
            'title' => 'Only task',
            'description' => 'Do it',
            'status' => CrewTaskStatus::Completed,
            'depends_on' => [],
            'sort_order' => 0,
            'attempt_number' => 3,
            'max_attempts' => 3,
        ]);

        app(CrewOrchestrator::class)->onTaskRejected($execution, $task);

        $fresh = $this->reload($execution);
        $this->assertSame(CrewExecutionStatus::Failed, $fresh->status);
        $this->assertAlerted([$this->creator, $this->owner, $this->admin]);

        $row = $this->alerts()->firstOrFail();
        $this->assertSame('Crew Execution Failed', $row->title);
        $this->assertStringContainsString('Alert crew', $row->body);
        $this->assertStringContainsString((string) $fresh->error_message, $row->body);
        $this->assertSame("/crews/{$this->crew->id}", $row->action_url);
        $this->assertSame($execution->id, data_get($row->data, 'crew_execution_id'));
        $this->assertSame("/crews/{$this->crew->id}", data_get($row->data, 'url'));
        Queue::assertPushed(SendPushNotificationJob::class, 3);
        Notification::assertSentToTimes($this->owner, AlertEmailNotification::class, 1);
        Notification::assertNotSentTo($this->member, AlertEmailNotification::class);
    }

    public function test_creator_who_is_owner_gets_one_alert(): void
    {
        $this->crew->update(['user_id' => $this->owner->id]);

        $this->failRun($this->makeExecution(), 'boom');

        $this->assertAlerted([$this->owner, $this->admin]);
    }

    public function test_creator_no_longer_in_the_team_gets_none(): void
    {
        $this->team->users()->detach($this->creator->id);

        $this->failRun($this->makeExecution(), 'boom');

        $this->assertAlerted([$this->owner, $this->admin]);
    }

    public function test_owner_without_membership_row_still_gets_the_alert(): void
    {
        $this->team->users()->detach($this->owner->id);

        $this->failRun($this->makeExecution(), 'boom');

        $this->assertAlerted([$this->creator, $this->owner, $this->admin]);
    }

    public function test_switched_off_channels_are_respected(): void
    {
        $this->owner->update(['notification_preferences' => ['crew.execution.failed' => []]]);
        $this->admin->update(['notification_preferences' => ['crew.execution.failed' => ['in_app']]]);

        $this->failRun($this->makeExecution(), 'boom');

        $this->assertAlerted([$this->creator, $this->admin]);
        Queue::assertPushed(SendPushNotificationJob::class, 1);
        Queue::assertPushed(SendPushNotificationJob::class, fn (SendPushNotificationJob $job) => $job->userId === $this->creator->id);
        Notification::assertNotSentTo($this->owner, AlertEmailNotification::class);
        Notification::assertNotSentTo($this->admin, AlertEmailNotification::class);
    }

    public function test_failing_the_same_run_twice_alerts_once_and_keeps_the_first_error(): void
    {
        $execution = $this->makeExecution();
        $stale = $this->reload($execution);

        $this->failRun($execution, 'first');
        $this->failRun($execution, 'second');
        $this->failRun($stale, 'third');

        $this->assertSame('first', $this->reload($execution)->error_message);
        $this->assertAlerted([$this->creator, $this->owner, $this->admin]);
    }

    public function test_terminated_run_gives_no_alert(): void
    {
        $execution = $this->makeExecution();
        CrewExecution::withoutGlobalScopes()->whereKey($execution->id)
            ->update(['status' => CrewExecutionStatus::Terminated->value]);

        $this->failRun($execution, 'late');

        $this->assertSame(CrewExecutionStatus::Terminated, $this->reload($execution)->status);
        $this->assertAlerted([]);
    }

    public function test_late_failure_of_a_completed_run_changes_nothing_and_gives_no_alert(): void
    {
        $execution = $this->makeExecution(['coordinator' => ['id' => $this->agent->id], 'workers' => []]);
        $this->mock(AiGatewayInterface::class, function (MockInterface $mock) use ($execution) {
            $mock->shouldReceive('complete')->once()->andReturnUsing(function () use ($execution) {
                CrewExecution::withoutGlobalScopes()->whereKey($execution->id)
                    ->update(['status' => CrewExecutionStatus::Completed->value]);

                throw new RuntimeException('gateway down');
            });
        });

        $this->runCoordinator($execution);
        $this->failRun($execution, 'late');
        (new ExecuteCrewJob($execution->id, $this->team->id))->failed(new RuntimeException('worker died'));

        $fresh = $this->reload($execution);
        $this->assertSame(CrewExecutionStatus::Completed, $fresh->status);
        $this->assertNull($fresh->error_message);
        $this->assertAlerted([]);
    }

    public function test_error_after_completion_keeps_the_run_and_its_other_follow_up_steps(): void
    {
        Event::fake([CrewExecuted::class]);
        $this->mock(SynthesizeResultAction::class, function (MockInterface $mock) {
            $mock->shouldReceive('execute')->once()->andReturn(['result' => ['text' => 'ok'], 'cost' => 0]);
        });
        $this->mock(ValidateTaskOutputAction::class, function (MockInterface $mock) {
            $mock->shouldReceive('execute')->once()->andReturn(['passed' => true, 'score' => 0.8, 'feedback' => '', 'issues' => []]);
        });
        $this->mock(CollectCrewArtifactsAction::class, function (MockInterface $mock) {
            $mock->shouldReceive('execute')->once()->andThrow(new RuntimeException('storage down'));
        });
        $execution = $this->makeExecution();

        app(CrewOrchestrator::class)->synthesizeAndComplete($execution);

        $this->assertSame(CrewExecutionStatus::Completed, $this->reload($execution)->status);
        $this->assertAlerted([]);
        Event::assertDispatchedTimes(CrewExecuted::class, 1);
        $this->assertSame(4, UserNotification::withoutGlobalScopes()->where('type', 'crew.execution.completed')->count());
    }

    public function test_resumed_run_that_fails_again_alerts_again(): void
    {
        $execution = $this->makeExecution();
        $this->failRun($execution, 'first');
        CrewExecution::withoutGlobalScopes()->whereKey($execution->id)
            ->update(['status' => CrewExecutionStatus::Executing->value]);

        $this->failRun($execution, 'again');

        $this->assertSame(6, $this->alerts()->count());
    }

    public function test_missing_coordinator_agent_alerts_once(): void
    {
        $execution = $this->makeExecution(['coordinator' => ['id' => '00000000-0000-0000-0000-000000000000']]);

        $this->runCoordinator($execution);
        $this->runCoordinator($execution);

        $this->assertSame(CrewExecutionStatus::Failed, $this->reload($execution)->status);
        $this->assertAlerted([$this->creator, $this->owner, $this->admin]);
    }

    public function test_gateway_exception_in_coordinator_alerts_once(): void
    {
        $execution = $this->makeExecution(['coordinator' => ['id' => $this->agent->id], 'workers' => []]);
        $this->mock(AiGatewayInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('complete')->once()->andThrow(new RuntimeException('gateway down'));
        });

        $this->runCoordinator($execution);

        $this->assertStringContainsString('gateway down', (string) $this->reload($execution)->error_message);
        $this->assertAlerted([$this->creator, $this->owner, $this->admin]);
    }

    public function test_coordinator_exception_on_an_already_failed_run_is_not_reported_again(): void
    {
        $execution = $this->makeExecution(['coordinator' => ['id' => $this->agent->id], 'workers' => []]);
        $this->mock(AiGatewayInterface::class, function (MockInterface $mock) use ($execution) {
            $mock->shouldReceive('complete')->once()->andReturnUsing(function () use ($execution) {
                $this->failRun($this->reload($execution), 'failed elsewhere');

                throw new RuntimeException('gateway down');
            });
        });

        $this->runCoordinator($execution);

        $this->assertSame('failed elsewhere', $this->reload($execution)->error_message);
        $this->assertAlerted([$this->creator, $this->owner, $this->admin]);
    }

    public function test_execute_crew_job_failure_alerts_once(): void
    {
        $execution = $this->makeExecution();
        $job = new ExecuteCrewJob($execution->id, $this->team->id);

        $job->failed(new RuntimeException('worker died'));
        $job->failed(new RuntimeException('worker died'));

        $this->assertAlerted([$this->creator, $this->owner, $this->admin]);
    }

    public function test_chat_room_without_worker_members_alerts_once(): void
    {
        $execution = $this->makeExecution();

        app(CrewChatRoomOrchestrator::class)->start($execution);

        $this->assertSame(CrewExecutionStatus::Failed, $this->reload($execution)->status);
        $this->assertAlerted([$this->creator, $this->owner, $this->admin]);
    }

    public function test_notification_error_does_not_escape(): void
    {
        $this->mock(NotificationService::class, function (MockInterface $mock) {
            // Creator, owner and admin: an error for one does not skip the others.
            $mock->shouldReceive('notify')->times(3)->andThrow(new RuntimeException('down'));
        });
        $execution = $this->makeExecution();

        (new ExecuteCrewJob($execution->id, $this->team->id))->failed(new RuntimeException('worker died'));

        $this->assertSame(CrewExecutionStatus::Failed, $this->reload($execution)->status);
    }

    private function failRun(CrewExecution $execution, string $error): void
    {
        $orchestrator = app(CrewOrchestrator::class);

        (new ReflectionMethod($orchestrator, 'failExecution'))->invoke($orchestrator, $execution, $error);
    }

    private function runCoordinator(CrewExecution $execution): void
    {
        (new CoordinatorDecisionJob($execution->id, $this->team->id))
            ->handle(app(AiGatewayInterface::class), app(ProviderResolver::class));
    }

    /** @param  array<string, mixed>  $config */
    private function makeExecution(array $config = []): CrewExecution
    {
        return CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'goal' => 'Do the work',
            'status' => CrewExecutionStatus::Executing,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value, ...$config],
            'coordinator_iterations' => 0,
            'total_cost_credits' => 0,
            'started_at' => now(),
        ]);
    }

    private function reload(CrewExecution $execution): CrewExecution
    {
        return CrewExecution::withoutGlobalScopes()->whereKey($execution->id)->firstOrFail();
    }

    /** @return Collection<int, UserNotification> */
    private function alerts(): Collection
    {
        return UserNotification::withoutGlobalScopes()->where('type', 'crew.execution.failed')->get();
    }

    /** @param  list<User>  $users */
    private function assertAlerted(array $users): void
    {
        $this->assertEqualsCanonicalizing(
            array_map(fn (User $user) => $user->id, $users),
            $this->alerts()->pluck('user_id')->all(),
        );
    }
}
