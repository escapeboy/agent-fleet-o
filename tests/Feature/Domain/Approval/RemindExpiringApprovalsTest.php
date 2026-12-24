<?php

namespace Tests\Feature\Domain\Approval;

use App\Domain\Agent\Models\Agent;
use App\Domain\Approval\Enums\ApprovalMode;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Chatbot\Enums\ChatbotType;
use App\Domain\Chatbot\Models\Chatbot;
use App\Domain\Chatbot\Models\ChatbotMessage;
use App\Domain\Chatbot\Models\ChatbotSession;
use App\Domain\Credential\Models\Credential;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Jobs\SendPushNotificationJob;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Domain\Shared\Services\NotificationService;
use App\Domain\Workflow\Enums\WorkflowNodeType;
use App\Domain\Workflow\Enums\WorkflowStatus;
use App\Domain\Workflow\Models\Workflow;
use App\Domain\Workflow\Models\WorkflowNode;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\PendingCommand;
use Mockery\MockInterface;
use Tests\TestCase;

class RemindExpiringApprovalsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $member;

    private User $viewer;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->freezeSecond();

        $this->owner = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->member = User::factory()->create();
        $this->viewer = User::factory()->create();

        $this->team = Team::create([
            'name' => 'T '.bin2hex(random_bytes(3)),
            'slug' => 't-'.bin2hex(random_bytes(3)),
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);

        foreach ([[$this->owner, 'owner'], [$this->admin, 'admin'], [$this->member, 'member'], [$this->viewer, 'viewer']] as [$user, $role]) {
            $this->team->users()->attach($user, ['role' => $role]);
            $user->update(['current_team_id' => $this->team->id]);
        }
    }

    private function experiment(ExperimentStatus $status = ExperimentStatus::Executing): Experiment
    {
        return Experiment::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->owner->id,
            'status' => $status,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function approval(array $attributes = []): ApprovalRequest
    {
        $approval = (new ApprovalRequest)->forceFill(array_merge([
            'team_id' => $this->team->id,
            'status' => ApprovalStatus::Pending,
            'context' => [],
            'expires_at' => now()->addHours(48),
        ], $attributes));
        $approval->save();

        return $approval;
    }

    /**
     * @param  list<mixed>|null  $escalationChain
     */
    private function humanTask(?array $escalationChain = null): ApprovalRequest
    {
        $workflow = Workflow::create([
            'team_id' => $this->team->id,
            'user_id' => $this->owner->id,
            'name' => 'remind-test',
            'slug' => 'remind-test-'.uniqid(),
            'status' => WorkflowStatus::Draft,
        ]);
        $node = WorkflowNode::create([
            'workflow_id' => $workflow->id,
            'type' => WorkflowNodeType::HumanTask,
            'label' => 'Review the draft',
            'position_x' => 0,
            'position_y' => 0,
            'config' => [],
            'order' => 1,
        ]);

        return $this->approval([
            'experiment_id' => $this->experiment()->id,
            'workflow_node_id' => $node->id,
            'context' => ['node_type' => 'human_task', 'node_label' => 'Review the draft'],
            'sla_deadline' => now()->addHours(24),
            'expires_at' => now()->addHours(48),
            'escalation_chain' => $escalationChain,
            'escalation_level' => 0,
        ]);
    }

    private function remind(): void
    {
        $command = $this->artisan('approvals:remind-expiring');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertExitCode(0)->run();
    }

    private function remindedFor(User $user, ?ApprovalRequest $approval = null): int
    {
        return UserNotification::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('type', 'approval.requested')
            ->get()
            ->filter(function (UserNotification $n) use ($approval): bool {
                $data = (array) $n->getAttribute('data');

                return ($data['reminder'] ?? false) === true
                    && ($approval === null || ($data['approval_id'] ?? null) === $approval->id);
            })
            ->count();
    }

    public function test_reminds_approvers_once_inside_the_window(): void
    {
        $approval = $this->approval([
            'experiment_id' => $this->experiment()->id,
            'context' => ['experiment_title' => str_repeat('Long title ', 30)],
        ]);
        $deadline = now()->addHours(48);

        $this->travel(35)->hours();
        $this->remind();
        $this->assertSame(0, UserNotification::withoutGlobalScopes()->count());

        $this->travel(2)->hours();
        $this->remind();
        $this->remind();

        foreach ([$this->owner, $this->admin, $this->member] as $user) {
            $this->assertSame(1, $this->remindedFor($user, $approval));
        }
        $this->assertSame(0, $this->remindedFor($this->viewer));

        $notification = UserNotification::withoutGlobalScopes()->where('user_id', $this->owner->id)->firstOrFail();
        $data = (array) $notification->getAttribute('data');
        $body = (string) $notification->getAttribute('body');
        $this->assertSame('Approval expires soon', $notification->getAttribute('title'));
        $this->assertSame('/approvals', $notification->getAttribute('action_url'));
        $this->assertSame('/approvals', $data['url']);
        $this->assertSame($deadline->toIso8601String(), $data['expires_at']);
        $this->assertStringStartsWith('Long title', $body);
        $this->assertStringEndsWith('Expires in 11 hours.', $body);
        $this->assertLessThanOrEqual(160, mb_strlen($body));
        Queue::assertPushed(SendPushNotificationJob::class, 3);
        $this->assertNotNull($approval->refresh()->getAttribute('expiry_reminded_at'));
    }

    public function test_short_window_uses_a_quarter_of_the_lifetime(): void
    {
        $this->approval(['expires_at' => now()->addHour()]);

        $this->travel(44)->minutes();
        $this->remind();
        $this->assertSame(0, $this->remindedFor($this->owner));

        $this->travel(2)->minutes();
        $this->remind();
        $this->assertSame(1, $this->remindedFor($this->owner));

        $body = (string) UserNotification::withoutGlobalScopes()->where('user_id', $this->owner->id)->firstOrFail()->getAttribute('body');
        $this->assertStringNotContainsString('new approval', $body);
    }

    public function test_requests_that_need_no_reminder_are_skipped(): void
    {
        $this->approval(['status' => ApprovalStatus::Approved]);
        $this->approval(['status' => ApprovalStatus::Rejected]);
        $this->approval(['status' => ApprovalStatus::Expired]);
        $this->approval(['expires_at' => now()->addHours(36)]);
        $this->approval(['mode' => ApprovalMode::OnLoop]);
        $this->approval(['experiment_id' => $this->experiment(ExperimentStatus::Killed)->id]);
        $this->approval(['chatbot_message_id' => $this->chatbotMessage()->id]);

        // 37 hours on: 11 hours left for the 48 h requests, one is already overdue.
        $this->travel(37)->hours();
        $this->remind();

        $this->assertSame(0, UserNotification::withoutGlobalScopes()->count());
        Queue::assertNotPushed(SendPushNotificationJob::class);
    }

    public function test_request_without_an_experiment_is_reminded(): void
    {
        $credential = Credential::factory()->create(['team_id' => $this->team->id]);
        $approval = $this->approval([
            'credential_id' => $credential->id,
            'context' => ['type' => 'credential_review', 'credential_name' => 'Mail key'],
        ]);

        $this->travel(37)->hours();
        $this->remind();

        $this->assertSame(1, $this->remindedFor($this->owner, $approval));
    }

    public function test_human_task_without_escalation_follows_the_sla_deadline(): void
    {
        $approval = $this->humanTask();
        $sla = now()->addHours(24);

        $this->travel(17)->hours();
        $this->remind();
        $this->assertSame(0, $this->remindedFor($this->owner));

        $this->travel(2)->hours();
        $this->remind();
        $this->assertSame(1, $this->remindedFor($this->owner, $approval));

        $data = (array) UserNotification::withoutGlobalScopes()->where('user_id', $this->owner->id)->firstOrFail()->getAttribute('data');
        $this->assertSame($sla->toIso8601String(), $data['expires_at']);
    }

    public function test_human_task_with_escalation_left_ignores_the_near_sla_deadline(): void
    {
        $this->humanTask([['role' => 'admin']]);

        $this->travel(23)->hours();
        $this->remind();

        $this->assertSame(0, $this->remindedFor($this->owner));
    }

    public function test_user_who_already_voted_is_skipped(): void
    {
        $approval = $this->approval(['required_approvals' => 2]);
        $approval->votes()->create(['user_id' => $this->admin->id, 'decision' => 'approve']);

        $this->travel(37)->hours();
        $this->remind();

        $this->assertSame(0, $this->remindedFor($this->admin));
        $this->assertSame(1, $this->remindedFor($this->owner));
        $this->assertSame(1, $this->remindedFor($this->member));
    }

    public function test_delivery_failure_does_not_stop_the_run(): void
    {
        $first = $this->approval();
        $second = $this->approval();
        $this->mock(NotificationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('notifyTeam')->twice()->andThrow(new \RuntimeException('notifications down'));
        });

        $this->travel(37)->hours();
        $this->remind();
        $this->remind();

        $this->assertNotNull($first->refresh()->getAttribute('expiry_reminded_at'));
        $this->assertNotNull($second->refresh()->getAttribute('expiry_reminded_at'));
    }

    public function test_command_is_scheduled_every_five_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event) => str_contains((string) $event->command, 'approvals:remind-expiring'));

        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(4, $event->expiresAt);
        $this->assertTrue($event->onOneServer);
    }

    private function chatbotMessage(): ChatbotMessage
    {
        $bot = Chatbot::create([
            'team_id' => $this->team->id,
            'agent_id' => Agent::factory()->create(['team_id' => $this->team->id])->id,
            'name' => 'Help',
            'slug' => 'help-'.bin2hex(random_bytes(3)),
            'type' => ChatbotType::HelpBot,
        ]);
        $session = ChatbotSession::create([
            'chatbot_id' => $bot->id,
            'team_id' => $this->team->id,
            'channel' => 'web_widget',
            'started_at' => now(),
        ]);

        return ChatbotMessage::create([
            'session_id' => $session->id,
            'chatbot_id' => $bot->id,
            'team_id' => $this->team->id,
            'role' => 'assistant',
            'content' => 'Draft',
        ]);
    }
}
