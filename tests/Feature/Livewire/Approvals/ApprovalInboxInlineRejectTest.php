<?php

namespace Tests\Feature\Livewire\Approvals;

use App\Domain\Approval\Actions\CreateActionProposalAction;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Outbound\Models\OutboundProposal;
use App\Domain\Shared\Models\Team;
use App\Livewire\Approvals\ApprovalInboxPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The reject confirmation renders inside the card being rejected, decision
 * buttons are disabled while a Livewire request runs, and the status tabs
 * expose tab roles.
 */
class ApprovalInboxInlineRejectTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        config(['decision_rubric.enabled' => false]);

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'T '.bin2hex(random_bytes(3)),
            'slug' => 't-'.bin2hex(random_bytes(3)),
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);

        $this->actingAs($this->user);
    }

    public function test_reject_confirmation_renders_inside_the_rejected_approval_card(): void
    {
        $this->seedApproval('Experiment Alpha Newer', now()->subMinute());
        $older = $this->seedApproval('Experiment Bravo Older', now()->subHour());

        Livewire::test(ApprovalInboxPage::class)
            ->call('openRejectModal', $older->id)
            ->assertSeeInOrder(['Experiment Alpha Newer', 'Experiment Bravo Older', 'Reject this approval?']);
    }

    public function test_proposal_reject_confirmation_renders_inside_the_rejected_proposal_row(): void
    {
        $this->seedProposal('Newer proposal summary', now()->subMinute());
        $older = $this->seedProposal('Older proposal summary', now()->subHour());

        Livewire::withQueryParams(['activeView' => 'actions'])
            ->test(ApprovalInboxPage::class)
            ->call('openProposalReject', $older->id)
            ->assertSeeInOrder(['Newer proposal summary', 'Older proposal summary', 'Reject this action proposal?']);
    }

    public function test_outbound_reject_confirmation_renders_inside_the_outbound_row(): void
    {
        $this->seedOutboundApproval('SUBJECT-ALPHA-NEWER', now()->subMinute());
        $older = $this->seedOutboundApproval('SUBJECT-BRAVO-OLDER', now()->subHour());

        Livewire::withQueryParams(['activeView' => 'actions'])
            ->test(ApprovalInboxPage::class)
            ->call('openRejectModal', $older->id)
            ->assertSeeInOrder(['SUBJECT-ALPHA-NEWER', 'SUBJECT-BRAVO-OLDER', 'Reject this outbound action?']);
    }

    public function test_decision_buttons_are_disabled_while_loading(): void
    {
        $approval = $this->seedApproval('Experiment Loading', now()->subMinute());

        Livewire::test(ApprovalInboxPage::class)
            ->assertSeeHtml("wire:click=\"approve('{$approval->id}')\" wire:loading.attr=\"disabled\"")
            ->assertSeeHtml("wire:click=\"openRejectModal('{$approval->id}')\" wire:loading.attr=\"disabled\"")
            ->call('openRejectModal', $approval->id)
            ->assertSeeHtml('wire:click="confirmReject" wire:loading.attr="disabled"');
    }

    public function test_status_tabs_expose_tab_roles(): void
    {
        Livewire::test(ApprovalInboxPage::class)
            ->assertSeeHtml('role="tablist"')
            ->assertSeeHtml('role="tab" aria-selected="true"')
            ->assertSeeHtml('role="tab" aria-selected="false"');
    }

    private function seedApproval(string $title, \DateTimeInterface $createdAt): ApprovalRequest
    {
        $experiment = Experiment::factory()->create([
            'team_id' => $this->team->id,
            'title' => $title,
            'status' => ExperimentStatus::AwaitingApproval,
        ]);

        $approval = ApprovalRequest::create([
            'team_id' => $this->team->id,
            'experiment_id' => $experiment->id,
            'status' => ApprovalStatus::Pending,
        ]);
        $approval->forceFill(['created_at' => $createdAt])->save();

        return $approval;
    }

    private function seedOutboundApproval(string $subject, \DateTimeInterface $createdAt): ApprovalRequest
    {
        $outbound = OutboundProposal::factory()->create([
            'team_id' => $this->team->id,
            'content' => ['subject' => $subject, 'body' => 'Body'],
            'target' => ['email' => 'lead@example.com'],
        ]);

        $approval = ApprovalRequest::create([
            'team_id' => $this->team->id,
            'outbound_proposal_id' => $outbound->id,
            'status' => ApprovalStatus::Pending,
        ]);
        $approval->forceFill(['created_at' => $createdAt])->save();

        return $approval;
    }

    private function seedProposal(string $summary, \DateTimeInterface $createdAt): ActionProposal
    {
        $proposal = app(CreateActionProposalAction::class)->execute(
            teamId: $this->team->id,
            targetType: 'tool_call',
            targetId: null,
            summary: $summary,
            payload: [],
            userId: $this->user->id,
        );
        $proposal->forceFill(['created_at' => $createdAt])->save();

        return $proposal;
    }
}
