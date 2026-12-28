<?php

namespace Tests\Feature\Domain\Approval;

use App\Domain\Approval\Actions\CreateActionProposalAction;
use App\Domain\Approval\Actions\CreateApprovalRequestAction;
use App\Domain\Approval\Actions\CreateCredentialApprovalRequestAction;
use App\Domain\Approval\Actions\CreateHumanTaskAction;
use App\Domain\Approval\Enums\ActionProposalStatus;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Jobs\ReviewActionProposalJob;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Approval\Services\ActionProposalModelReviewer;
use App\Domain\Credential\Enums\CredentialSource;
use App\Domain\Credential\Models\Credential;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\PlaybookStep;
use App\Domain\Shared\Jobs\SendPushNotificationJob;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Domain\Shared\Notifications\AlertEmailNotification;
use App\Domain\Shared\Services\NotificationService;
use App\Domain\Workflow\Enums\WorkflowNodeType;
use App\Domain\Workflow\Enums\WorkflowStatus;
use App\Domain\Workflow\Models\Workflow;
use App\Domain\Workflow\Models\WorkflowNode;
use App\Domain\Workflow\Services\WorkflowGraphExecutor;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class PendingApprovalNotificationTest extends TestCase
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

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function requestedFor(User $user): int
    {
        return UserNotification::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('type', 'approval.requested')
            ->count();
    }

    private function dataOf(?UserNotification $notification, string $key): mixed
    {
        $data = $notification?->getAttribute('data');

        return is_array($data) ? ($data[$key] ?? null) : null;
    }

    private function totalRequested(): int
    {
        return UserNotification::withoutGlobalScopes()->where('type', 'approval.requested')->count();
    }

    private function experiment(): Experiment
    {
        return Experiment::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->owner->id,
            'status' => ExperimentStatus::Executing,
        ]);
    }

    private function proposal(string $riskLevel, array $payload, ?string $actorUserId = null): ActionProposal
    {
        return app(CreateActionProposalAction::class)->execute(
            teamId: $this->team->id,
            targetType: 'tool_call',
            targetId: null,
            summary: 'Send the weekly report',
            payload: array_merge(['tool' => 'noop'], $payload),
            userId: $actorUserId,
            riskLevel: $riskLevel,
        );
    }

    public function test_experiment_approval_request_notifies_team_approvers(): void
    {
        $approval = app(CreateApprovalRequestAction::class)->execute($this->experiment());

        foreach ([$this->owner, $this->admin, $this->member] as $user) {
            $notification = UserNotification::withoutGlobalScopes()
                ->where('user_id', $user->id)
                ->where('type', 'approval.requested')
                ->first();

            $this->assertNotNull($notification);
            $this->assertSame('/approvals', $notification->action_url);
            $this->assertSame($approval->id, $this->dataOf($notification, 'approval_id'));
            $this->assertSame($this->team->id, $notification->team_id);
        }

        Queue::assertPushed(SendPushNotificationJob::class, fn (SendPushNotificationJob $job) => $job->userId === $this->owner->id);
    }

    public function test_viewer_role_members_are_not_notified(): void
    {
        app(CreateApprovalRequestAction::class)->execute($this->experiment());

        $this->assertSame(1, $this->requestedFor($this->owner));
        $this->assertSame(0, $this->requestedFor($this->viewer));
        Queue::assertNotPushed(SendPushNotificationJob::class, fn (SendPushNotificationJob $job) => $job->userId === $this->viewer->id);
    }

    public function test_user_who_turned_off_approval_requested_gets_nothing(): void
    {
        $this->member->update(['notification_preferences' => ['approval.requested' => []]]);

        app(CreateApprovalRequestAction::class)->execute($this->experiment());

        $this->assertSame(0, $this->requestedFor($this->member));
        Queue::assertNotPushed(SendPushNotificationJob::class, fn (SendPushNotificationJob $job) => $job->userId === $this->member->id);

        $this->assertSame(1, $this->requestedFor($this->admin));
        Queue::assertPushed(SendPushNotificationJob::class, fn (SendPushNotificationJob $job) => $job->userId === $this->admin->id);
    }

    public function test_approval_request_queues_email_for_approvers_only(): void
    {
        $this->member->update(['notification_preferences' => ['approval.requested' => ['in_app']]]);

        app(CreateApprovalRequestAction::class)->execute($this->experiment());

        $recipients = [];
        Queue::assertPushed(SendQueuedNotifications::class, function (SendQueuedNotifications $job) use (&$recipients) {
            if ($job->notification instanceof AlertEmailNotification) {
                foreach ($job->notifiables as $notifiable) {
                    $recipients[] = $notifiable->getKey();
                }
            }

            return true;
        });

        $this->assertEqualsCanonicalizing([$this->owner->id, $this->admin->id], $recipients);
    }

    public function test_pending_human_task_notifies_and_auto_approved_human_task_does_not(): void
    {
        $this->mock(WorkflowGraphExecutor::class, function (MockInterface $mock) {
            $mock->shouldReceive('execute')->once();
        });

        $experiment = $this->experiment();
        $workflow = Workflow::create([
            'team_id' => $this->team->id,
            'user_id' => $this->owner->id,
            'name' => 'notify-test',
            'slug' => 'notify-test-'.uniqid(),
            'status' => WorkflowStatus::Draft,
        ]);

        $makeNode = fn (array $config, WorkflowNodeType $type = WorkflowNodeType::HumanTask) => WorkflowNode::create([
            'workflow_id' => $workflow->id,
            'type' => $type,
            'label' => 'Review the draft',
            'position_x' => 0,
            'position_y' => 0,
            'config' => $config,
            'order' => 2,
        ]);
        $makeStep = fn (WorkflowNode $node) => PlaybookStep::create([
            'experiment_id' => $experiment->id,
            'workflow_node_id' => $node->id,
            'order' => 3,
            'status' => 'pending',
        ]);

        $plain = $makeNode([]);
        $pending = app(CreateHumanTaskAction::class)->execute($experiment, $makeStep($plain), $plain);

        $this->assertSame(ApprovalStatus::Pending, $pending->status);
        $this->assertSame(3, $this->totalRequested());
        $this->assertSame(1, $this->requestedFor($this->owner));

        $upstream = $makeNode([], WorkflowNodeType::Agent);
        PlaybookStep::create([
            'experiment_id' => $experiment->id,
            'workflow_node_id' => $upstream->id,
            'order' => 1,
            'status' => 'completed',
            'output' => ['confidence' => 0.95],
            'completed_at' => now(),
        ]);
        $trusted = $makeNode([
            'skip_if_trusted' => true,
            'confidence_threshold' => 0.85,
            'confidence_source_node_id' => $upstream->id,
        ]);

        $approved = app(CreateHumanTaskAction::class)->execute($experiment, $makeStep($trusted), $trusted);

        $this->assertSame(ApprovalStatus::Approved, $approved->status);
        $this->assertSame(3, $this->totalRequested());
    }

    public function test_credential_review_request_notifies_team(): void
    {
        $credential = Credential::factory()->create([
            'team_id' => $this->team->id,
            'creator_source' => CredentialSource::Agent,
        ]);

        $approval = app(CreateCredentialApprovalRequestAction::class)->execute($credential);

        $notification = UserNotification::withoutGlobalScopes()
            ->where('user_id', $this->admin->id)
            ->where('type', 'approval.requested')
            ->first();

        $this->assertNotNull($notification);
        $this->assertSame($approval->id, $this->dataOf($notification, 'approval_id'));
        $this->assertSame(3, $this->totalRequested());
    }

    public function test_pending_action_proposal_notifies_team(): void
    {
        config([
            'decision_rubric.enabled' => true,
            'decision_rubric.auto_execute.enabled' => false,
            'decision_rubric.auto_reject.enabled' => false,
        ]);

        $proposal = $this->proposal('low', ['estimated_credits' => 1, 'impact' => 5, 'urgency' => 5], $this->admin->id);

        $this->assertSame(ActionProposalStatus::Pending, $proposal->status);

        $notification = UserNotification::withoutGlobalScopes()
            ->where('user_id', $this->owner->id)
            ->where('type', 'approval.requested')
            ->first();

        $this->assertNotNull($notification);
        $this->assertSame($proposal->id, $this->dataOf($notification, 'action_proposal_id'));
        $this->assertSame('/approvals', $notification->action_url);
        // The person who raised the request is not alerted about it.
        $this->assertSame(0, $this->requestedFor($this->admin));
        $this->assertSame(0, $this->requestedFor($this->viewer));
        $this->assertSame(1, $this->requestedFor($this->member));
    }

    public function test_auto_approved_or_auto_rejected_action_proposal_does_not_notify(): void
    {
        config([
            'decision_rubric.enabled' => true,
            'decision_rubric.auto_execute.enabled' => true,
            'decision_rubric.auto_reject.enabled' => true,
        ]);

        $approved = $this->proposal('low', ['estimated_credits' => 1, 'impact' => 5, 'urgency' => 5]);
        $rejected = $this->proposal('high', ['estimated_credits' => 5000, 'impact' => 1, 'urgency' => 1]);

        $this->assertSame(ActionProposalStatus::Approved, $approved->status);
        $this->assertSame(ActionProposalStatus::Rejected, $rejected->status);
        $this->assertSame(0, $this->totalRequested());
    }

    public function test_model_reviewed_proposal_notifies_only_when_escalated_to_human(): void
    {
        config([
            'decision_rubric.enabled' => true,
            'decision_rubric.auto_execute.enabled' => false,
            'decision_rubric.auto_reject.enabled' => false,
        ]);
        $this->team->update(['settings' => ['approval_model_review' => true]]);

        $proposal = $this->proposal('medium', []);

        $this->assertSame(ActionProposalStatus::Pending, $proposal->status);
        Queue::assertPushed(ReviewActionProposalJob::class);
        $this->assertSame(0, $this->totalRequested());

        (new ReviewActionProposalJob($proposal->id))->handle(new ActionProposalModelReviewer($this->gatewayReplying([
            'decision' => 'reject',
            'reason' => 'Touches an external party.',
        ])));

        $this->assertSame(3, $this->totalRequested());
        $notification = UserNotification::withoutGlobalScopes()
            ->where('user_id', $this->owner->id)
            ->where('type', 'approval.requested')
            ->first();
        $this->assertSame($proposal->id, $this->dataOf($notification, 'action_proposal_id'));

        // A model approval hands nothing to a human, so nobody is notified.
        $other = $this->proposal('low', []);
        (new ReviewActionProposalJob($other->id))->handle(new ActionProposalModelReviewer($this->gatewayReplying([
            'decision' => 'approve',
            'reason' => 'Harmless.',
        ])));

        $this->assertSame(ActionProposalStatus::Approved, $other->refresh()->status);
        $this->assertSame(3, $this->totalRequested());
    }

    public function test_auto_approved_experiment_approval_does_not_notify(): void
    {
        $experiment = $this->experiment();
        $experiment->update(['constraints' => array_merge((array) $experiment->constraints, ['auto_approve' => true])]);

        // Web-build path: no auto_approved flag in context, decided by the constraint.
        app(CreateApprovalRequestAction::class)->execute($experiment->refresh(), context: ['type' => 'website_review']);

        // Outbound batch path: flag passed in context.
        app(CreateApprovalRequestAction::class)->execute($this->experiment(), context: ['auto_approved' => true]);

        $this->assertSame(0, $this->totalRequested());
        Queue::assertNotPushed(SendPushNotificationJob::class);
    }

    public function test_model_review_that_never_runs_still_notifies_humans(): void
    {
        config([
            'decision_rubric.enabled' => true,
            'decision_rubric.auto_execute.enabled' => false,
            'decision_rubric.auto_reject.enabled' => false,
        ]);
        $this->team->update(['settings' => ['approval_model_review' => true]]);

        $skipped = $this->proposal('medium', []);
        $crashed = $this->proposal('medium', []);
        $this->assertSame(0, $this->totalRequested());

        // Setting turned off after dispatch: the job bails out early.
        $this->team->update(['settings' => ['approval_model_review' => false]]);
        /** @var AiGatewayInterface&MockInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');
        (new ReviewActionProposalJob($skipped->id))->handle(new ActionProposalModelReviewer($gateway));

        $this->assertSame(3, $this->totalRequested());

        // Job timed out / worker crashed: the failed() hook notifies.
        (new ReviewActionProposalJob($crashed->id))->failed(new \RuntimeException('timeout'));

        $this->assertSame(6, $this->totalRequested());
    }

    public function test_notification_failure_never_blocks_approval_creation(): void
    {
        $this->mock(NotificationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('notifyTeam')->andThrow(new \RuntimeException('notifications down'));
        });

        $approval = app(CreateApprovalRequestAction::class)->execute($this->experiment());

        $this->assertTrue($approval->exists);
        $this->assertSame(ApprovalStatus::Pending, $approval->status);
        $this->assertTrue(ApprovalRequest::withoutGlobalScopes()->whereKey($approval->id)->exists());
    }

    /**
     * @param  array<string, string>  $reply
     */
    private function gatewayReplying(array $reply): AiGatewayInterface
    {
        /** @var AiGatewayInterface&MockInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->expects('complete')->once()->andReturn(new AiResponseDTO(
            content: (string) json_encode($reply),
            parsedOutput: null,
            usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
            provider: 'anthropic',
            model: 'test-model',
            latencyMs: 0,
        ));

        return $gateway;
    }
}
