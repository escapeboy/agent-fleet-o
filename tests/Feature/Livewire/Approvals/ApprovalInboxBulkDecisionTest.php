<?php

namespace Tests\Feature\Livewire\Approvals;

use App\Domain\Approval\Actions\CreateActionProposalAction;
use App\Domain\Approval\Enums\ActionProposalStatus;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Events\ActionProposalApproved;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Approval\Services\PasskeyStepUp;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Events\ExperimentTransitioned;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Outbound\Models\OutboundProposal;
use App\Domain\Shared\Models\Team;
use App\Livewire\Approvals\ApprovalInboxPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class ApprovalInboxBulkDecisionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        config(['decision_rubric.enabled' => false]);
        Queue::fake();

        [$this->user, $this->team] = $this->makeMember('owner');
        $this->actingAs($this->user);
    }

    public function test_bulk_approve_decides_proposals_and_outbound_approval_and_clears_selection(): void
    {
        $first = $this->proposal('First proposal');
        $second = $this->proposal('Second proposal');
        $approval = $this->outboundApproval();

        $this->actionsInbox()
            ->set('selectedProposalIds', [$first->id, $second->id])
            ->set('selectedApprovalIds', [$approval->id])
            ->call('openBulkConfirm', 'approve')
            ->call('bulkApprove')
            ->assertSet('selectedProposalIds', [])
            ->assertSet('selectedApprovalIds', [])
            ->assertSet('bulkDecision', null)
            ->assertSet('bulkResults.counts.approved', 3);

        $this->assertSame(ActionProposalStatus::Approved, $first->fresh()->status);
        $this->assertSame(ActionProposalStatus::Approved, $second->fresh()->status);
        $this->assertSame(ApprovalStatus::Approved, $approval->fresh()->status);
    }

    public function test_bulk_reject_stores_the_shared_reason(): void
    {
        $proposal = $this->proposal('Reject me');
        $approval = $this->outboundApproval();

        $this->actionsInbox()
            ->set('selectedProposalIds', [$proposal->id])
            ->set('selectedApprovalIds', [$approval->id])
            ->call('openBulkConfirm', 'reject')
            ->set('bulkRejectionReason', 'Not this week')
            ->call('bulkReject')
            ->assertSet('bulkRejectionReason', '')
            ->assertSet('bulkResults.counts.rejected', 2);

        $this->assertSame(ActionProposalStatus::Rejected, $proposal->fresh()->status);
        $this->assertSame('Not this week', $proposal->fresh()->decision_reason);
        $this->assertSame(ApprovalStatus::Rejected, $approval->fresh()->status);
        $this->assertSame('Not this week', $approval->fresh()->rejection_reason);
    }

    public function test_bulk_reject_with_blank_reason_uses_the_default(): void
    {
        $proposal = $this->proposal('Reject me');
        $approval = $this->outboundApproval();

        $this->actionsInbox()
            ->set('selectedProposalIds', [$proposal->id])
            ->set('selectedApprovalIds', [$approval->id])
            ->call('openBulkConfirm', 'reject')
            ->set('bulkRejectionReason', '   ')
            ->call('bulkReject');

        $this->assertSame('Rejected by operator', $proposal->fresh()->decision_reason);
        $this->assertSame('Rejected by operator', $approval->fresh()->rejection_reason);
    }

    public function test_viewer_is_refused(): void
    {
        [$viewer] = $this->makeMember('viewer', $this->team);
        $proposal = $this->proposal('Keep pending');
        $this->actingAs($viewer);

        foreach ([['openBulkConfirm', 'approve'], ['bulkApprove'], ['bulkReject']] as $call) {
            $this->actionsInbox()
                ->set('selectedProposalIds', [$proposal->id])
                ->call(...$call)
                ->assertForbidden();
        }

        $this->assertSame(ActionProposalStatus::Pending, $proposal->fresh()->status);
    }

    public function test_foreign_and_malformed_ids_change_nothing_and_leak_nothing(): void
    {
        [, $otherTeam] = $this->makeMember('owner');
        $foreignProposal = $this->proposal('FOREIGN-SECRET-SUMMARY');
        $foreignProposal->forceFill(['team_id' => $otherTeam->id])->save();
        $foreignApproval = $this->outboundApproval($otherTeam);
        $own = $this->proposal('Own proposal');

        $component = $this->actionsInbox()
            ->set('selectedProposalIds', [$foreignProposal->id, 'not-a-uuid', ['nested'], $own->id])
            ->set('selectedApprovalIds', [$foreignApproval->id, '1 or 1=1'])
            ->call('openBulkConfirm', 'approve')
            ->call('bulkApprove')
            ->assertSet('bulkResults.counts.approved', 1)
            ->assertSet('bulkResults.counts.failed', 2)
            ->assertSee('no longer available')
            ->assertDontSee('FOREIGN-SECRET-SUMMARY');

        foreach ($component->get('bulkResults')['lines'] as $line) {
            $this->assertStringNotContainsString('FOREIGN', $line['label'].$line['message']);
        }

        $this->assertSame(ActionProposalStatus::Approved, $own->fresh()->status);
        $this->assertSame(ActionProposalStatus::Pending, ActionProposal::withoutGlobalScopes()->findOrFail($foreignProposal->id)->status);
        $this->assertSame(ApprovalStatus::Pending, ApprovalRequest::withoutGlobalScopes()->findOrFail($foreignApproval->id)->status);
    }

    public function test_high_risk_proposals_needing_a_passkey_are_skipped(): void
    {
        $mock = Mockery::mock(PasskeyStepUp::class)->makePartial();
        $mock->shouldReceive('userHasPasskey')->andReturn(true);
        $this->app->instance(PasskeyStepUp::class, $mock);

        $high = $this->proposal('High one', 'high');
        $critical = $this->proposal('Critical one', 'critical');
        $low = $this->proposal('Low one');
        app(PasskeyStepUp::class)->markConfirmed($this->user, $high);

        $this->actionsInbox()
            ->set('selectedProposalIds', [$high->id, $critical->id, $low->id])
            ->call('openBulkConfirm', 'approve')
            ->assertSee('Approve 3 selected')
            ->assertSee('2 need a passkey and will be skipped')
            ->call('bulkApprove')
            ->assertNotDispatched('passkey-step-up-required')
            ->assertSet('bulkResults.counts.approved', 1)
            ->assertSet('bulkResults.counts.skipped', 2)
            ->assertSee('needs a passkey, approve it individually');

        $this->assertSame(ActionProposalStatus::Pending, $high->fresh()->status);
        $this->assertSame(ActionProposalStatus::Pending, $critical->fresh()->status);
        $this->assertSame(ActionProposalStatus::Approved, $low->fresh()->status);
        $this->assertTrue(app(PasskeyStepUp::class)->isConfirmed($this->user, $high));
    }

    public function test_item_decided_after_selection_is_reported_and_the_rest_are_processed(): void
    {
        $stale = $this->proposal('Stale proposal');
        $fresh = $this->proposal('Fresh proposal');

        $component = $this->actionsInbox()
            ->set('selectedProposalIds', [$stale->id, $fresh->id])
            ->call('openBulkConfirm', 'approve');

        $stale->forceFill(['status' => ActionProposalStatus::Rejected])->save();

        $component->call('bulkApprove')
            ->assertSet('bulkResults.counts.approved', 1)
            ->assertSet('bulkResults.counts.failed', 1)
            ->assertSee('is not pending');

        $this->assertSame(ActionProposalStatus::Rejected, $stale->fresh()->status);
        $this->assertSame(ActionProposalStatus::Approved, $fresh->fresh()->status);
    }

    public function test_committed_decision_is_not_reported_as_failed_when_a_follow_up_throws(): void
    {
        $proposal = $this->proposal('Committed proposal');
        $approval = $this->outboundApproval();
        $failure = function (): void {
            throw new RuntimeException('INTERNAL-QUEUE-HOST refused the connection');
        };
        Event::listen(ActionProposalApproved::class, $failure);
        Event::listen(ExperimentTransitioned::class, $failure);

        $this->actionsInbox()
            ->set('selectedProposalIds', [$proposal->id])
            ->set('selectedApprovalIds', [$approval->id])
            ->call('openBulkConfirm', 'approve')
            ->call('bulkApprove')
            ->assertSet('bulkResults.counts.approved', 2)
            ->assertSet('bulkResults.counts.failed', 0)
            ->assertSee('decision saved, but a follow-up step failed')
            ->assertDontSee('INTERNAL-QUEUE-HOST');

        $this->assertSame(ActionProposalStatus::Approved, $proposal->fresh()->status);
        $this->assertSame(ApprovalStatus::Approved, $approval->fresh()->status);
    }

    public function test_quorum_vote_is_not_reported_as_approved(): void
    {
        $approval = $this->outboundApproval();
        $approval->update(['required_approvals' => 2]);

        Livewire::test(ApprovalInboxPage::class)
            ->set('selectedApprovalIds', [$approval->id])
            ->call('openBulkConfirm', 'approve')
            ->call('bulkApprove')
            ->assertSet('bulkResults.counts.approved', 0)
            ->assertSet('bulkResults.counts.voted', 1)
            ->assertSee('vote recorded, waiting for more approvals');

        $this->assertSame(ApprovalStatus::Pending, $approval->fresh()->status);
    }

    public function test_human_tasks_are_skipped_for_both_decisions(): void
    {
        $task = $this->humanTask();

        foreach (['approve' => 'bulkApprove', 'reject' => 'bulkReject'] as $decision => $method) {
            Livewire::test(ApprovalInboxPage::class)
                ->set('selectedApprovalIds', [$task->id])
                ->call('openBulkConfirm', $decision)
                ->call($method)
                ->assertSet('bulkResults.counts.skipped', 1);
        }

        $this->assertSame(ApprovalStatus::Pending, $task->fresh()->status);
    }

    public function test_checkboxes_appear_on_pending_items_only(): void
    {
        $approval = $this->outboundApproval();
        $task = $this->humanTask();
        $proposal = $this->proposal('Selectable');

        Livewire::test(ApprovalInboxPage::class)
            ->assertSeeHtml("wire:key=\"bulk-select-{$approval->id}\"")
            ->assertDontSeeHtml("wire:key=\"bulk-select-{$task->id}\"");

        $this->actionsInbox()
            ->assertSeeHtml("wire:key=\"bulk-select-{$approval->id}\"")
            ->assertSeeHtml("wire:key=\"bulk-select-{$proposal->id}\"");

        $approval->update(['status' => ApprovalStatus::Approved]);
        $proposal->forceFill(['status' => ActionProposalStatus::Approved])->save();

        Livewire::withQueryParams(['activeView' => 'actions', 'statusTab' => 'approved'])
            ->test(ApprovalInboxPage::class)
            ->assertSee('Selectable')
            ->assertDontSeeHtml('wire:key="bulk-select-');
    }

    public function test_confirmation_shows_count_and_is_required(): void
    {
        $proposal = $this->proposal('Needs confirmation');

        $this->actionsInbox()
            ->set('selectedProposalIds', [$proposal->id])
            ->assertSee('1 selected')
            ->call('bulkApprove')
            ->call('bulkReject')
            ->call('openBulkConfirm', 'approve')
            ->assertSee('Approve 1 selected')
            ->call('bulkReject')
            ->call('cancelBulkDecision')
            ->assertSet('bulkDecision', null)
            ->call('bulkApprove')
            ->call('clearSelection')
            ->assertSet('selectedProposalIds', [])
            ->call('openBulkConfirm', 'approve')
            ->assertSet('bulkDecision', null);

        $this->assertSame(ActionProposalStatus::Pending, $proposal->fresh()->status);
    }

    public function test_changing_view_status_tab_or_page_clears_the_selection(): void
    {
        $proposal = $this->proposal('Selected then hidden');
        $changes = [
            fn (Testable $component) => $component->set('activeView', 'approvals'),
            fn (Testable $component) => $component->set('statusTab', 'approved'),
            fn (Testable $component) => $component->call('gotoPage', 2, 'actionsPage'),
            fn (Testable $component) => $component->call('gotoPage', 2),
        ];

        foreach ($changes as $change) {
            $component = $this->actionsInbox()
                ->set('selectedProposalIds', [$proposal->id])
                ->set('selectedApprovalIds', [(string) Str::uuid()])
                ->call('openBulkConfirm', 'approve');

            $change($component)
                ->assertSet('selectedProposalIds', [])
                ->assertSet('selectedApprovalIds', [])
                ->assertSet('bulkDecision', null);
        }
    }

    public function test_deciding_one_item_individually_removes_it_from_the_selection(): void
    {
        $approved = $this->proposal('Approved alone');
        $rejected = $this->proposal('Rejected alone');
        $approval = $this->outboundApproval();
        $rejectedApproval = $this->outboundApproval();

        $this->actionsInbox()
            ->set('selectedProposalIds', [$approved->id, $rejected->id])
            ->set('selectedApprovalIds', [$approval->id, $rejectedApproval->id])
            ->call('openBulkConfirm', 'approve')
            ->call('approveProposal', $approved->id)
            ->assertSet('selectedProposalIds', [$rejected->id])
            ->assertSet('bulkDecision', 'approve')
            ->call('openProposalReject', $rejected->id)
            ->call('confirmProposalReject')
            ->assertSet('selectedProposalIds', [])
            ->call('approve', $approval->id)
            ->assertSet('selectedApprovalIds', [$rejectedApproval->id])
            ->call('openRejectModal', $rejectedApproval->id)
            ->call('confirmReject')
            ->assertSet('selectedApprovalIds', [])
            ->assertSet('bulkDecision', null);
    }

    public function test_bulk_decision_closes_forms_open_for_decided_items_only(): void
    {
        $decided = $this->proposal('Decided in bulk');
        $approval = $this->outboundApproval();
        $other = $this->proposal('Still pending');

        $this->actionsInbox()
            ->call('openProposalReject', $decided->id)
            ->call('openRejectModal', $approval->id)
            ->set('editingArgumentsProposalId', $other->id)
            ->set('editedArgumentsJson', '{"a": 1}')
            ->set('selectedProposalIds', [$decided->id])
            ->set('selectedApprovalIds', [$approval->id])
            ->call('openBulkConfirm', 'approve')
            ->call('bulkApprove')
            ->assertSet('bulkResults.counts.approved', 2)
            ->assertSet('rejectingProposalId', null)
            ->assertSet('rejectingId', null)
            ->assertSet('editingArgumentsProposalId', $other->id)
            ->assertSet('editedArgumentsJson', '{"a": 1}');
    }

    public function test_deciding_a_whole_last_page_of_approvals_returns_to_the_previous_page(): void
    {
        for ($i = 0; $i < 21; $i++) {
            $this->outboundApproval();
        }

        $component = Livewire::test(ApprovalInboxPage::class)->call('gotoPage', 2);
        $lastPageIds = $component->viewData('approvals')->pluck('id')->all();
        $this->assertCount(1, $lastPageIds);

        $component->set('selectedApprovalIds', $lastPageIds)
            ->call('openBulkConfirm', 'approve')
            ->call('bulkApprove')
            ->assertSet('paginators.page', 1)
            ->assertSet('bulkResults.counts.approved', 1)
            ->assertDontSee('No pending approvals.');

        $this->assertCount(20, $component->viewData('approvals'));
    }

    public function test_selection_is_capped_at_fifty(): void
    {
        $ids = array_map(fn () => (string) Str::uuid(), range(1, 51));

        $this->actionsInbox()
            ->set('selectedProposalIds', $ids)
            ->call('openBulkConfirm', 'approve')
            ->call('bulkApprove')
            ->assertSet('bulkResults.counts.failed', 50)
            ->assertSee('Only the first 50 selected items were processed');
    }

    private function actionsInbox(): Testable
    {
        return Livewire::withQueryParams(['activeView' => 'actions'])->test(ApprovalInboxPage::class);
    }

    /**
     * @return array{User, Team}
     */
    private function makeMember(string $role, ?Team $team = null): array
    {
        $user = User::factory()->create();
        $team ??= Team::create([
            'name' => 'T '.bin2hex(random_bytes(3)),
            'slug' => 't-'.bin2hex(random_bytes(3)),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $team->id]);
        $team->users()->attach($user, ['role' => $role]);

        return [$user, $team];
    }

    private function proposal(string $summary, string $risk = 'low'): ActionProposal
    {
        return app(CreateActionProposalAction::class)->execute(
            teamId: $this->team->id,
            targetType: 'tool_call',
            targetId: null,
            summary: $summary,
            payload: ['tool' => 'noop'],
            userId: $this->user->id,
            riskLevel: $risk,
        );
    }

    private function outboundApproval(?Team $team = null): ApprovalRequest
    {
        $team ??= $this->team;
        $experiment = Experiment::factory()->create([
            'team_id' => $team->id,
            'status' => ExperimentStatus::AwaitingApproval,
        ]);
        $outbound = OutboundProposal::factory()->create([
            'team_id' => $team->id,
            'experiment_id' => $experiment->id,
        ]);

        return ApprovalRequest::create([
            'team_id' => $team->id,
            'experiment_id' => $experiment->id,
            'outbound_proposal_id' => $outbound->id,
            'status' => ApprovalStatus::Pending,
        ]);
    }

    private function humanTask(): ApprovalRequest
    {
        $experiment = Experiment::factory()->create([
            'team_id' => $this->team->id,
            'status' => ExperimentStatus::AwaitingApproval,
        ]);

        return ApprovalRequest::create([
            'team_id' => $this->team->id,
            'experiment_id' => $experiment->id,
            'status' => ApprovalStatus::Pending,
            'context' => ['type' => 'clarification'],
            'form_schema' => ['type' => 'object', 'properties' => ['answer' => ['type' => 'string']]],
        ]);
    }
}
