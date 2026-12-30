<?php

namespace Tests\Feature\Domain\Webhook;

use App\Domain\Approval\Actions\CreateActionProposalAction;
use App\Domain\Approval\Actions\CreateApprovalRequestAction;
use App\Domain\Approval\Actions\CreateHumanTaskAction;
use App\Domain\Approval\Enums\ActionProposalStatus;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\PlaybookStep;
use App\Domain\Shared\Models\Team;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Domain\Workflow\Enums\WorkflowNodeType;
use App\Domain\Workflow\Enums\WorkflowStatus;
use App\Domain\Workflow\Models\Workflow;
use App\Domain\Workflow\Models\WorkflowNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Spatie\WebhookServer\CallWebhookJob;
use Tests\TestCase;

/**
 * approval.pending fires when an approval request or action proposal starts
 * waiting for a person, and never for auto-approved requests.
 */
class ApprovalPendingWebhookTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    private QueueFake $queue;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ssrf.validate_host' => false]);
        $this->queue = Queue::fake();

        $this->owner = User::factory()->create();
        $this->team = $this->makeTeam($this->owner);
        $this->team->users()->attach($this->owner, ['role' => 'owner']);
        $this->owner->update(['current_team_id' => $this->team->id]);
    }

    private function makeTeam(User $owner): Team
    {
        return Team::create([
            'name' => 'T',
            'slug' => 't-'.Str::lower(Str::random(8)),
            'owner_id' => $owner->id,
            'settings' => [],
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
     * @return list<array<string, mixed>>
     */
    private function sent(): array
    {
        return $this->queue->pushed(CallWebhookJob::class)
            ->map(fn (CallWebhookJob $job): array => ['url' => $job->webhookUrl, ...$job->payload])
            ->values()
            ->all();
    }

    private function experiment(): Experiment
    {
        return Experiment::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->owner->id,
            'status' => ExperimentStatus::Executing,
        ]);
    }

    public function test_create_approval_request_sends_approval_pending(): void
    {
        $this->endpoint(['approval.pending']);
        $experiment = $this->experiment();

        $approval = app(CreateApprovalRequestAction::class)->execute($experiment);

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('https://partner.test/hook', $sent[0]['url']);
        $this->assertSame('approval.pending', $sent[0]['event']);
        $this->assertSame('approval_request', $sent[0]['data']['kind']);
        $this->assertSame($approval->id, $sent[0]['data']['id']);
        $this->assertSame('pending', $sent[0]['data']['status']);
        $this->assertSame($experiment->id, $sent[0]['data']['experiment_id']);
        $this->assertSame('/approvals', $sent[0]['data']['url']);
        $this->assertArrayNotHasKey('callback_secret', $sent[0]['data']);
        $this->assertArrayNotHasKey('context', $sent[0]['data']);
    }

    public function test_human_task_sends_approval_pending_with_type(): void
    {
        $this->endpoint(['approval.pending']);
        $experiment = $this->experiment();
        $workflow = Workflow::create([
            'team_id' => $this->team->id,
            'user_id' => $this->owner->id,
            'name' => 'hook-test',
            'slug' => 'hook-test-'.uniqid(),
            'status' => WorkflowStatus::Draft,
        ]);
        $node = WorkflowNode::create([
            'workflow_id' => $workflow->id,
            'type' => WorkflowNodeType::HumanTask,
            'label' => 'Review the draft',
            'position_x' => 0,
            'position_y' => 0,
            'config' => [],
            'order' => 2,
        ]);
        $step = PlaybookStep::create([
            'experiment_id' => $experiment->id,
            'workflow_node_id' => $node->id,
            'order' => 3,
            'status' => 'pending',
        ]);

        app(CreateHumanTaskAction::class)->execute($experiment, $step, $node);

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('approval.pending', $sent[0]['event']);
        $this->assertSame('human_task', $sent[0]['data']['approval_type']);
        $this->assertSame('in_loop', $sent[0]['data']['mode']);
        $this->assertSame(1, $sent[0]['data']['required_approvals']);
    }

    public function test_pending_action_proposal_sends_approval_pending(): void
    {
        config([
            'decision_rubric.enabled' => true,
            'decision_rubric.auto_execute.enabled' => false,
            'decision_rubric.auto_reject.enabled' => false,
        ]);
        $this->endpoint(['approval.pending']);

        $proposal = app(CreateActionProposalAction::class)->execute(
            teamId: $this->team->id,
            targetType: 'tool_call',
            targetId: null,
            summary: 'Send the weekly report',
            payload: ['tool' => 'noop', 'estimated_credits' => 1, 'impact' => 5, 'urgency' => 5],
            userId: null,
            riskLevel: 'low',
        );

        $this->assertSame(ActionProposalStatus::Pending, $proposal->status);
        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('approval.pending', $sent[0]['event']);
        $this->assertSame('action_proposal', $sent[0]['data']['kind']);
        $this->assertSame($proposal->id, $sent[0]['data']['id']);
        $this->assertSame('low', $sent[0]['data']['risk_level']);
        $this->assertSame('Send the weekly report', $sent[0]['data']['summary']);
        $this->assertArrayNotHasKey('payload', $sent[0]['data']);
    }

    public function test_auto_approved_request_sends_nothing(): void
    {
        $this->endpoint(['approval.pending']);

        app(CreateApprovalRequestAction::class)->execute($this->experiment(), context: ['auto_approved' => true]);

        $experiment = $this->experiment();
        $experiment->update(['constraints' => array_merge((array) $experiment->constraints, ['auto_approve' => true])]);
        app(CreateApprovalRequestAction::class)->execute($experiment->refresh(), context: ['type' => 'website_review']);

        $this->assertCount(0, $this->sent());
    }

    public function test_expiring_approval_sends_approval_expiring_once(): void
    {
        $this->freezeSecond();
        $this->endpoint(['approval.expiring']);
        $this->endpoint(['approval.pending'], url: 'https://partner.test/pending-only');

        $approval = ApprovalRequest::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'status' => ApprovalStatus::Pending,
            'context' => ['type' => 'website_review'],
            'callback_secret' => 'hidden-secret',
            'expires_at' => now()->addHours(48),
        ]);
        $deadline = now()->addHours(48);

        $this->travel(37)->hours();
        Artisan::call('approvals:remind-expiring');
        Artisan::call('approvals:remind-expiring');

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('https://partner.test/hook', $sent[0]['url']);
        $this->assertSame('approval.expiring', $sent[0]['event']);
        $this->assertSame('approval_request', $sent[0]['data']['kind']);
        $this->assertSame($approval->id, $sent[0]['data']['id']);
        $this->assertSame($deadline->format(DATE_ATOM), $sent[0]['data']['expires_at']);
        $this->assertArrayNotHasKey('callback_secret', $sent[0]['data']);
        $this->assertArrayNotHasKey('context', $sent[0]['data']);
    }

    public function test_unsubscribed_and_other_team_endpoints_get_nothing(): void
    {
        $this->endpoint(['experiment.completed'], url: 'https://partner.test/other-event');
        $this->endpoint(['approval.pending'], $this->makeTeam(User::factory()->create()), 'https://partner.test/other-team');
        $this->endpoint(['*'], url: 'https://partner.test/all');

        app(CreateApprovalRequestAction::class)->execute($this->experiment());

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('https://partner.test/all', $sent[0]['url']);
        $this->assertSame('approval.pending', $sent[0]['event']);
    }
}
