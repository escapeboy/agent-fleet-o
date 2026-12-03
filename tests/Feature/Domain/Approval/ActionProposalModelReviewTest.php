<?php

namespace Tests\Feature\Domain\Approval;

use App\Domain\Approval\Actions\CreateActionProposalAction;
use App\Domain\Approval\Actions\CreatePermissionDenialProposalsAction;
use App\Domain\Approval\Enums\ActionProposalStatus;
use App\Domain\Approval\Jobs\ExecuteActionProposalJob;
use App\Domain\Approval\Jobs\ReviewActionProposalJob;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Services\ActionProposalModelReviewer;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Services\ToolDefinitionPinner;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class ActionProposalModelReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'decision_rubric.enabled' => true,
            'decision_rubric.auto_execute.enabled' => false,
            'decision_rubric.auto_reject.enabled' => false,
        ]);

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'T '.bin2hex(random_bytes(3)),
            'slug' => 't-'.bin2hex(random_bytes(3)),
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
    }

    private function enableModelReview(): void
    {
        $this->team->update(['settings' => ['approval_model_review' => true]]);
    }

    private function createProposal(string $riskLevel, string $targetType = 'tool_call'): ActionProposal
    {
        return app(CreateActionProposalAction::class)->execute(
            teamId: $this->team->id,
            targetType: $targetType,
            targetId: null,
            summary: 'Model review test',
            payload: ['tool' => 'noop'],
            userId: $this->user->id,
            riskLevel: $riskLevel,
        );
    }

    private function gatewayReplying(string $content): AiGatewayInterface
    {
        /** @var AiGatewayInterface&MockInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->expects('complete')->once()->andReturn(new AiResponseDTO(
            content: $content,
            parsedOutput: null,
            usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
            provider: 'anthropic',
            model: 'test-model',
            latencyMs: 0,
        ));

        return $gateway;
    }

    private function silentGateway(): AiGatewayInterface
    {
        /** @var AiGatewayInterface&MockInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');

        return $gateway;
    }

    private function runJob(ActionProposal $proposal, AiGatewayInterface $gateway): ActionProposal
    {
        (new ReviewActionProposalJob($proposal->id))->handle(new ActionProposalModelReviewer($gateway));

        return ActionProposal::withoutGlobalScopes()->findOrFail($proposal->id);
    }

    /**
     * @return array<string, mixed>
     */
    private function modelReview(ActionProposal $proposal): array
    {
        $breakdown = (array) $proposal->getAttribute('rubric_breakdown');

        return (array) ($breakdown['model_review'] ?? []);
    }

    public function test_job_is_not_pushed_when_setting_is_off(): void
    {
        Queue::fake();

        $proposal = $this->createProposal('low');

        $this->assertSame(ActionProposalStatus::Pending, $proposal->status);
        Queue::assertNotPushed(ReviewActionProposalJob::class);
    }

    public function test_low_and_medium_risk_proposals_push_the_job_when_enabled(): void
    {
        Queue::fake();
        $this->enableModelReview();

        $low = $this->createProposal('low');
        $medium = $this->createProposal('medium');

        $this->assertSame(ActionProposalStatus::Pending, $low->status);
        Queue::assertPushed(ReviewActionProposalJob::class, fn (ReviewActionProposalJob $job) => $job->actionProposalId === $low->id);
        Queue::assertPushed(ReviewActionProposalJob::class, fn (ReviewActionProposalJob $job) => $job->actionProposalId === $medium->id);
        Queue::assertPushedOn('ai-calls', ReviewActionProposalJob::class);
    }

    public function test_high_and_critical_risk_never_push_the_job(): void
    {
        Queue::fake();
        $this->enableModelReview();

        $this->createProposal('high');
        $this->createProposal('critical');

        Queue::assertNotPushed(ReviewActionProposalJob::class);
    }

    public function test_owner_admin_only_target_types_never_push_the_job(): void
    {
        Queue::fake();
        $this->enableModelReview();

        $this->createProposal('low', ToolDefinitionPinner::TARGET_TYPE);
        $this->createProposal('low', CreatePermissionDenialProposalsAction::TARGET_TYPE);

        Queue::assertNotPushed(ReviewActionProposalJob::class);
    }

    public function test_model_approval_approves_dispatches_execution_and_audits(): void
    {
        Queue::fake();
        $this->enableModelReview();
        $proposal = $this->createProposal('low');

        $reviewed = $this->runJob($proposal, $this->gatewayReplying((string) json_encode([
            'decision' => 'approve',
            'reason' => 'Routine and reversible.',
        ])));

        $this->assertSame(ActionProposalStatus::Approved, $reviewed->status);
        $this->assertNotNull($reviewed->decided_at);
        $this->assertNull($reviewed->decided_by_user_id);
        $this->assertStringContainsString('Approved by model review', (string) $reviewed->decision_reason);
        $this->assertStringContainsString('Routine and reversible.', (string) $reviewed->decision_reason);
        $this->assertSame('approve', $this->modelReview($reviewed)['decision']);
        $this->assertSame('human_review', ((array) $reviewed->getAttribute('rubric_breakdown'))['recommendation'] ?? null);
        Queue::assertPushed(ExecuteActionProposalJob::class);

        $this->assertDatabaseHas('audit_entries', [
            'team_id' => $this->team->id,
            'event' => 'action_proposal.model_approved',
            'subject_type' => ActionProposal::class,
            'subject_id' => $proposal->id,
            'user_id' => null,
        ]);
    }

    public function test_model_escalation_keeps_pending_and_audits(): void
    {
        Queue::fake();
        $this->enableModelReview();
        $proposal = $this->createProposal('medium');

        $reviewed = $this->runJob($proposal, $this->gatewayReplying((string) json_encode([
            'decision' => 'reject',
            'reason' => 'Touches an external party.',
        ])));

        $this->assertSame(ActionProposalStatus::Pending, $reviewed->status);
        $this->assertNull($reviewed->decided_at);
        $this->assertSame('escalate', $this->modelReview($reviewed)['decision']);
        Queue::assertNotPushed(ExecuteActionProposalJob::class);

        $this->assertDatabaseHas('audit_entries', [
            'event' => 'action_proposal.model_escalated',
            'subject_id' => $proposal->id,
        ]);
        $this->assertDatabaseMissing('audit_entries', ['event' => 'action_proposal.model_approved']);
    }

    public function test_gateway_failure_keeps_pending_and_records_error(): void
    {
        Queue::fake();
        $this->enableModelReview();
        $proposal = $this->createProposal('low');

        /** @var AiGatewayInterface&MockInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->expects('complete')->once()->andThrow(new \RuntimeException('gateway down'));

        $reviewed = $this->runJob($proposal, $gateway);

        $this->assertSame(ActionProposalStatus::Pending, $reviewed->status);
        $this->assertSame('gateway down', $this->modelReview($reviewed)['error']);
        Queue::assertNotPushed(ExecuteActionProposalJob::class);
    }

    public function test_job_does_nothing_when_a_human_already_decided(): void
    {
        Queue::fake();
        $this->enableModelReview();
        $proposal = $this->createProposal('low');
        $proposal->update([
            'status' => ActionProposalStatus::Rejected,
            'decided_at' => now(),
            'decision_reason' => 'Rejected by a human.',
        ]);

        $reviewed = $this->runJob($proposal, $this->silentGateway());

        $this->assertSame(ActionProposalStatus::Rejected, $reviewed->status);
        $this->assertSame('Rejected by a human.', $reviewed->decision_reason);
        $this->assertDatabaseMissing('audit_entries', ['subject_id' => $proposal->id]);
    }

    public function test_job_does_not_review_an_expired_proposal(): void
    {
        Queue::fake();
        $this->enableModelReview();
        $proposal = $this->createProposal('low');
        $proposal->update(['expires_at' => now()->subMinute()]);

        $reviewed = $this->runJob($proposal, $this->silentGateway());

        $this->assertSame(ActionProposalStatus::Pending, $reviewed->status);
        Queue::assertNotPushed(ExecuteActionProposalJob::class);
        $this->assertDatabaseMissing('audit_entries', ['subject_id' => $proposal->id]);
    }

    public function test_job_rechecks_setting_and_risk_before_calling_the_model(): void
    {
        Queue::fake();
        $this->enableModelReview();
        $proposal = $this->createProposal('low');

        // Setting turned off after dispatch.
        $this->team->update(['settings' => []]);
        $this->assertSame(ActionProposalStatus::Pending, $this->runJob($proposal, $this->silentGateway())->status);

        // Risk raised after dispatch.
        $this->enableModelReview();
        $proposal->update(['risk_level' => 'high']);
        $this->assertSame(ActionProposalStatus::Pending, $this->runJob($proposal, $this->silentGateway())->status);
    }
}
