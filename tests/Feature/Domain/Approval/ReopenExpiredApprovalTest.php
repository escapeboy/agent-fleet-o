<?php

namespace Tests\Feature\Domain\Approval;

use App\Domain\Agent\Models\Agent;
use App\Domain\AgentSession\Enums\AgentSessionStatus;
use App\Domain\AgentSession\Models\AgentSession;
use App\Domain\Approval\Actions\ApproveAction;
use App\Domain\Approval\Actions\CreateApprovalRequestAction;
use App\Domain\Approval\Actions\ExpireStaleApprovalsAction;
use App\Domain\Approval\Actions\ReopenExpiredApprovalAction;
use App\Domain\Approval\Enums\ApprovalMode;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Chatbot\Enums\ChatbotType;
use App\Domain\Chatbot\Models\Chatbot;
use App\Domain\Chatbot\Models\ChatbotMessage;
use App\Domain\Chatbot\Models\ChatbotSession;
use App\Domain\Credential\Models\Credential;
use App\Domain\Experiment\Actions\TransitionExperimentAction;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Enums\ExperimentTrack;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Pipeline\CreateOutboundProposals;
use App\Domain\Experiment\Pipeline\ExecuteOutbound;
use App\Domain\Outbound\Enums\OutboundProposalStatus;
use App\Domain\Outbound\Models\OutboundProposal;
use App\Domain\Project\Actions\RestartProjectAction;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

class ReopenExpiredApprovalTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->freezeSecond();

        $this->owner = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->owner->id, 'settings' => []]);
        $this->team->users()->attach($this->owner, ['role' => 'owner']);
        $this->owner->update(['current_team_id' => $this->team->id]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function experiment(array $attributes = []): Experiment
    {
        return Experiment::factory()->create(array_merge([
            'team_id' => $this->team->id,
            'user_id' => $this->owner->id,
            'track' => ExperimentTrack::Growth,
            'status' => ExperimentStatus::AwaitingApproval,
        ], $attributes));
    }

    private function proposal(Experiment $experiment, string $batchId): OutboundProposal
    {
        return OutboundProposal::factory()->create([
            'team_id' => $this->team->id,
            'experiment_id' => $experiment->id,
            'batch_id' => $batchId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function request(Experiment $experiment, ?OutboundProposal $proposal = null, array $context = []): ApprovalRequest
    {
        return app(CreateApprovalRequestAction::class)->execute(
            experiment: $experiment,
            outboundProposal: $proposal,
            context: $context,
        );
    }

    private function expire(): void
    {
        $this->travel(49)->hours();
        app(ExpireStaleApprovalsAction::class)->execute();
    }

    private function reopen(ApprovalRequest $request): ApprovalRequest
    {
        return app(ReopenExpiredApprovalAction::class)->execute($request, $this->owner->id);
    }

    private function assertRefused(ApprovalRequest $request): void
    {
        $count = ApprovalRequest::withoutGlobalScopes()->count();
        $status = $request->experiment_id ? Experiment::withoutGlobalScopes()->findOrFail($request->experiment_id)->status : null;

        try {
            $this->reopen($request);
            $this->fail('Reopening should have been refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        $this->assertSame($count, ApprovalRequest::withoutGlobalScopes()->count());
        if ($request->experiment_id) {
            $this->assertSame($status, Experiment::withoutGlobalScopes()->findOrFail($request->experiment_id)->status);
        }
    }

    private function approvalNotifications(): int
    {
        return UserNotification::withoutGlobalScopes()->where('type', 'approval.requested')->count();
    }

    public function test_reopening_creates_a_new_pending_request_and_keeps_the_old_one(): void
    {
        $experiment = $this->experiment();
        $proposal = $this->proposal($experiment, $batch = fake()->uuid());
        $other = $this->proposal($experiment, fake()->uuid());
        $old = $this->request($experiment, $proposal, ['batch_id' => $batch]);
        $this->expire();
        $this->assertSame(OutboundProposalStatus::Expired, $proposal->refresh()->status);
        $before = $old->refresh()->getAttributes();
        $sent = $this->approvalNotifications();

        $new = $this->reopen($old);

        $this->assertSame($before, $old->refresh()->getAttributes());
        $this->assertSame(ApprovalStatus::Expired, $old->status);
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame(ApprovalStatus::Pending, $new->status);
        $this->assertTrue($new->effectiveDeadline()?->isFuture());
        $this->assertSame($old->id, ((array) $new->getAttribute('context'))['reopened_from_approval_id']);
        $this->assertSame(1, ApprovalRequest::withoutGlobalScopes()->where('status', ApprovalStatus::Pending)->count());
        $this->assertSame(ExperimentStatus::AwaitingApproval, $experiment->refresh()->status);
        $this->assertSame(OutboundProposalStatus::PendingApproval, $proposal->refresh()->status);
        $this->assertSame(OutboundProposalStatus::Expired, $other->refresh()->status);
        $this->assertGreaterThan($sent, $this->approvalNotifications());

        $audit = AuditEntry::withoutGlobalScopes()->where('event', 'approval.reopened')->sole();
        $this->assertSame($new->id, $audit->subject_id);
        $this->assertSame($old->id, ((array) $audit->getAttribute('properties'))['previous_approval_id']);
    }

    public function test_without_a_batch_only_the_linked_proposal_is_reopened(): void
    {
        $experiment = $this->experiment();
        $proposal = $this->proposal($experiment, fake()->uuid());
        $other = $this->proposal($experiment, fake()->uuid());
        $old = $this->request($experiment, $proposal);
        $this->expire();

        $this->reopen($old);

        $this->assertSame(OutboundProposalStatus::PendingApproval, $proposal->refresh()->status);
        $this->assertSame(OutboundProposalStatus::Expired, $other->refresh()->status);
    }

    public function test_reopening_does_not_queue_proposal_creation(): void
    {
        $experiment = $this->experiment();
        $proposal = $this->proposal($experiment, $batch = fake()->uuid());
        $old = $this->request($experiment, $proposal, ['batch_id' => $batch]);
        $this->expire();

        $this->reopen($old);

        Queue::assertNotPushed(CreateOutboundProposals::class);
        $this->assertSame(1, OutboundProposal::withoutGlobalScopes()->count());
    }

    public function test_building_to_awaiting_approval_still_queues_proposal_creation(): void
    {
        $experiment = $this->experiment(['status' => ExperimentStatus::Building]);

        app(TransitionExperimentAction::class)->execute($experiment, ExperimentStatus::AwaitingApproval);

        Queue::assertPushed(CreateOutboundProposals::class);
    }

    public function test_approving_the_new_request_executes_the_run(): void
    {
        $experiment = $this->experiment();
        $proposal = $this->proposal($experiment, $batch = fake()->uuid());
        $old = $this->request($experiment, $proposal, ['batch_id' => $batch]);
        $this->expire();

        app(ApproveAction::class)->execute($this->reopen($old), $this->owner->id);

        $this->assertSame(ExperimentStatus::Executing, $experiment->refresh()->status);
        $this->assertSame(OutboundProposalStatus::Approved, $proposal->refresh()->status);
        Queue::assertPushed(ExecuteOutbound::class);
    }

    public function test_only_the_newest_expired_request_can_be_reopened_once(): void
    {
        $experiment = $this->experiment();
        $first = $this->request($experiment);
        $this->expire();

        $second = $this->reopen($first);
        $this->assertRefused($first);
        $this->assertSame(1, ApprovalRequest::withoutGlobalScopes()->where('status', ApprovalStatus::Pending)->count());

        $this->expire();
        $this->assertRefused($first);
        $this->assertSame(ApprovalStatus::Pending, $this->reopen($second)->status);
    }

    public function test_runs_that_are_not_expired_and_child_runs_are_refused(): void
    {
        foreach ([ExperimentStatus::Killed, ExperimentStatus::Rejected, ExperimentStatus::Completed] as $status) {
            $experiment = $this->experiment();
            $old = $this->request($experiment);
            $this->expire();
            $experiment->update(['status' => $status]);
            $this->assertRefused($old->refresh());
        }

        $child = $this->experiment(['parent_experiment_id' => $this->experiment()->id]);
        $old = $this->request($child);
        $this->expire();
        $this->assertRefused($old->refresh());
    }

    public function test_non_standard_requests_are_refused(): void
    {
        $clarification = $this->request($this->experiment(), context: ['type' => 'clarification']);
        $securityReview = $this->request($this->experiment(), context: ['type' => 'security_review']);
        $credential = $this->request($this->experiment());
        $credential->update(['credential_id' => Credential::factory()->create(['team_id' => $this->team->id])->id]);
        $chatbot = $this->request($this->experiment());
        $code = $this->request($this->experiment(), context: ['type' => 'code_execution']);
        $this->expire();

        // A chatbot response is marked by its message id alone.
        $chatbot->forceFill(['chatbot_message_id' => $this->chatbotMessageId()])->save();

        foreach ([$clarification, $securityReview, $credential, $chatbot, $code] as $request) {
            $this->assertRefused($request->refresh());
        }
    }

    public function test_website_review_requests_can_be_reopened(): void
    {
        $old = $this->request($this->experiment(), context: ['type' => 'website_review']);
        $this->expire();

        $this->assertSame('website_review', ((array) $this->reopen($old)->getAttribute('context'))['type']);
    }

    public function test_emergency_stop_blocks_reopening_until_lifted(): void
    {
        $experiment = $this->experiment();
        $old = $this->request($experiment);
        $this->expire();
        $this->team->update(['agents_halted_at' => now()]);
        $sent = $this->approvalNotifications();

        $this->assertRefused($old->refresh());
        $this->assertSame($sent, $this->approvalNotifications());

        $this->team->update(['agents_halted_at' => null]);
        $this->assertSame(ApprovalStatus::Pending, $this->reopen($old)->status);
    }

    public function test_direct_transition_from_expired_is_refused(): void
    {
        $experiment = $this->experiment();
        $this->request($experiment);
        $this->expire();

        try {
            app(TransitionExperimentAction::class)->execute($experiment->refresh(), ExperimentStatus::AwaitingApproval);
            $this->fail('The transition should be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Ask again', $e->getMessage());
        }

        $this->assertSame(ExperimentStatus::Expired, $experiment->refresh()->status);
    }

    public function test_project_run_resumes_and_its_spend_is_counted_once(): void
    {
        $experiment = $this->experiment(['budget_spent_credits' => 120]);
        $project = Project::factory()->create(['team_id' => $this->team->id, 'user_id' => $this->owner->id, 'total_spend_credits' => 30]);
        $run = ProjectRun::factory()->create([
            'project_id' => $project->id,
            'experiment_id' => $experiment->id,
            'status' => ProjectRunStatus::Running,
        ]);
        $old = $this->request($experiment);
        $this->expire();
        $this->assertSame(ProjectRunStatus::Cancelled, $run->refresh()->status);
        $this->assertSame(150, (int) $project->refresh()->total_spend_credits);

        $new = $this->reopen($old);

        $run->refresh();
        $this->assertSame(ProjectRunStatus::Running, $run->status);
        $this->assertNull($run->completed_at);
        $this->assertNull($run->error_message);
        $this->assertSame(30, (int) $project->refresh()->total_spend_credits);

        app(ApproveAction::class)->execute($new, $this->owner->id);
        app(TransitionExperimentAction::class)->execute($experiment->refresh(), ExperimentStatus::Completed);

        $this->assertSame(ProjectRunStatus::Completed, $run->refresh()->status);
        $this->assertSame(150, (int) $project->refresh()->total_spend_credits);
    }

    public function test_reopening_keeps_the_spend_of_a_project_restarted_after_the_expiry(): void
    {
        $experiment = $this->experiment(['budget_spent_credits' => 120]);
        $project = Project::factory()->active()->create(['team_id' => $this->team->id, 'user_id' => $this->owner->id]);
        $run = ProjectRun::factory()->create([
            'project_id' => $project->id,
            'experiment_id' => $experiment->id,
            'status' => ProjectRunStatus::Running,
        ]);
        $old = $this->request($experiment);
        $this->expire();
        $this->assertSame(120, (int) $project->refresh()->total_spend_credits);

        // A restart resets the total; a newer run has spent 100 since then.
        $this->travel(1)->hours();
        app(RestartProjectAction::class)->execute($project);
        $project->refresh()->update(['total_spend_credits' => 100]);

        $this->reopen($old);

        $this->assertSame(ProjectRunStatus::Running, $run->refresh()->status);
        $this->assertSame(100, (int) $project->refresh()->total_spend_credits);
    }

    public function test_expired_agent_session_stays_cancelled_and_approval_opens_a_new_one(): void
    {
        $experiment = $this->experiment(['track' => ExperimentTrack::Workflow]);
        $session = AgentSession::create([
            'team_id' => $this->team->id,
            'experiment_id' => $experiment->id,
            'status' => AgentSessionStatus::Active,
        ]);
        $old = $this->request($experiment);
        $this->expire();

        $new = $this->reopen($old);
        $this->assertSame(AgentSessionStatus::Cancelled, $session->refresh()->getAttribute('status'));

        app(ApproveAction::class)->execute($new, $this->owner->id);

        $this->assertSame(
            AgentSessionStatus::Cancelled,
            AgentSession::withoutGlobalScopes()->findOrFail($session->id)->getAttribute('status'),
        );
        $this->assertSame(1, AgentSession::withoutGlobalScopes()
            ->where('experiment_id', $experiment->id)
            ->where('status', AgentSessionStatus::Active)
            ->count());
    }

    public function test_settings_are_carried_over_without_votes(): void
    {
        $experiment = $this->experiment();
        $old = app(CreateApprovalRequestAction::class)->execute(
            experiment: $experiment,
            context: ['ai_summary' => ['risk' => 'low'], 'ai_summary_error' => 'x', 'auto_approved' => false],
            mode: ApprovalMode::OnLoop,
            interventionWindowSeconds: 900,
            requiredApprovals: 2,
        );
        $old->update(['callback_url' => 'https://example.com/callback', 'callback_secret' => 'shared-value']);
        $old->votes()->create(['user_id' => $this->owner->id, 'decision' => 'approve']);
        $this->expire();

        $new = $this->reopen($old->refresh())->refresh();

        $this->assertSame(2, $new->required_approvals);
        $this->assertSame(ApprovalMode::OnLoop, $new->mode);
        $this->assertSame(900, $new->intervention_window_seconds);
        $this->assertSame('https://example.com/callback', $new->callback_url);
        $this->assertSame('shared-value', $new->callback_secret);
        $this->assertSame(0, $new->votes()->count());
        foreach (['ai_summary', 'ai_summary_error', 'auto_approved'] as $key) {
            $this->assertArrayNotHasKey($key, (array) $new->getAttribute('context'));
        }
    }

    public function test_a_failing_transition_rolls_everything_back_and_sends_nothing(): void
    {
        $experiment = $this->experiment();
        $proposal = $this->proposal($experiment, $batch = fake()->uuid());
        $old = $this->request($experiment, $proposal, ['batch_id' => $batch]);
        $this->expire();
        $sent = $this->approvalNotifications();
        $this->mock(TransitionExperimentAction::class)
            ->shouldReceive('execute')
            ->andThrow(new InvalidArgumentException('boom'));

        $this->assertRefused($old->refresh());

        $this->assertSame($sent, $this->approvalNotifications());
        $this->assertSame(OutboundProposalStatus::Expired, $proposal->refresh()->status);
    }

    private function chatbotMessageId(): string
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
        ])->id;
    }
}
