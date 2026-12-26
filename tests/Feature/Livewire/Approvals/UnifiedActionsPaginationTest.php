<?php

namespace Tests\Feature\Livewire\Approvals;

use App\Domain\Approval\Enums\ActionProposalStatus;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The "Real-World Actions" view pages through the whole union of action
 * proposals and outbound approvals, 20 per page, newest first.
 */
class UnifiedActionsPaginationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Carbon $base;

    protected function setUp(): void
    {
        parent::setUp();

        config(['decision_rubric.enabled' => false]);

        $this->user = User::factory()->create();
        $this->team = $this->makeTeam($this->user);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->base = now()->subDay()->startOfSecond();

        $this->actingAs($this->user);
    }

    public function test_second_page_shows_actions_older_than_the_newest_twenty(): void
    {
        $proposals = $this->seedProposals(25);

        $page = $this->actionsView();

        $this->assertSame(
            array_slice(array_reverse($this->ids($proposals)), 0, 20),
            $this->listedIds($page),
        );
        $page->assertSeeHtml('actionsPage')
            ->assertDontSee('Proposal number 000');

        $page->call('setPage', 2, 'actionsPage')
            ->assertSee('Proposal number 000')
            ->assertDontSee('Proposal number 024');

        $this->assertSame(
            array_slice(array_reverse($this->ids($proposals)), 20),
            $this->listedIds($page),
        );
    }

    public function test_every_action_is_reachable_once_when_a_source_exceeds_fifty(): void
    {
        $expected = [];
        // Pairs of proposals share a created_at, so ties straddle page borders.
        for ($i = 0; $i < 55; $i++) {
            $expected[] = $this->seedProposal("Proposal {$i}", $this->base->copy()->addMinutes(intdiv($i + 1, 2)))->id;
        }
        foreach ([0, 5, 10, 15, 20] as $minute) {
            $expected[] = $this->seedOutboundApproval("Subject {$minute}", $this->base->copy()->addMinutes($minute))->id;
        }

        $page = $this->actionsView();

        $this->assertSame(60, $page->viewData('unifiedActions')->total());
        $this->assertSame(60, $page->viewData('proposalCounts')['pending']);

        $seen = [];
        $timestamps = [];
        foreach ([1, 2, 3] as $number) {
            $page->call('setPage', $number, 'actionsPage');
            foreach ($page->viewData('unifiedActions') as $row) {
                $seen[] = $row->item->id;
                $timestamps[] = $row->_at->getTimestamp();
            }
        }

        $this->assertCount(60, $seen);
        $this->assertEqualsCanonicalizing($expected, $seen);

        $newestFirst = $timestamps;
        rsort($newestFirst);
        $this->assertSame($newestFirst, $timestamps);
    }

    public function test_older_proposal_can_be_decided_from_a_later_page(): void
    {
        Queue::fake();

        $oldest = $this->seedProposals(25)[0];

        $page = $this->actionsView()->call('setPage', 2, 'actionsPage');

        $this->assertContains($oldest->id, $this->listedIds($page));

        $page->call('toggleProposal', $oldest->id)
            ->call('approveProposal', $oldest->id);

        $this->assertSame(ActionProposalStatus::Approved, $oldest->fresh()->status);
    }

    public function test_changing_status_tab_or_view_returns_to_the_first_page(): void
    {
        $this->seedProposals(25);

        $this->actionsView()
            ->call('setPage', 2, 'actionsPage')
            ->call('setPage', 2)
            ->set('statusTab', 'approved')
            ->assertSet('paginators.actionsPage', 1)
            ->assertSet('paginators.page', 1);

        $this->actionsView()
            ->call('setPage', 2, 'actionsPage')
            ->call('setPage', 2)
            ->set('activeView', 'approvals')
            ->assertSet('paginators.actionsPage', 1)
            ->assertSet('paginators.page', 1);
    }

    public function test_deciding_the_last_item_on_the_last_page_falls_back_to_the_previous_page(): void
    {
        Queue::fake();

        $oldest = $this->seedProposals(21)[0];

        $page = $this->actionsView()->call('setPage', 2, 'actionsPage');

        $this->assertSame([$oldest->id], $this->listedIds($page));

        $page->call('approveProposal', $oldest->id)
            ->assertSet('paginators.actionsPage', 1);

        $this->assertCount(20, $this->listedIds($page));
    }

    public function test_pagination_never_includes_another_teams_actions(): void
    {
        $own = $this->ids($this->seedProposals(25));

        $otherTeam = $this->makeTeam(User::factory()->create());
        $foreign = [];
        for ($i = 0; $i < 21; $i++) {
            $at = $this->base->copy()->addMinutes($i);
            $foreign[] = $this->seedProposal("Foreign proposal {$i}", $at, $otherTeam)->id;
            $foreign[] = $this->seedOutboundApproval("FOREIGN-SUBJECT {$i}", $at, $otherTeam)->id;
        }

        $page = $this->actionsView();

        $this->assertSame(25, $page->viewData('unifiedActions')->total());

        $seen = [];
        foreach ([1, 2] as $number) {
            $page->call('setPage', $number, 'actionsPage')
                ->assertDontSee('Foreign proposal')
                ->assertDontSee('FOREIGN-SUBJECT');
            $seen = array_merge($seen, $this->listedIds($page));
        }

        $this->assertSame([], array_values(array_intersect($foreign, $seen)));
        $this->assertEqualsCanonicalizing($own, $seen);
    }

    private function actionsView(): Testable
    {
        return Livewire::withQueryParams(['activeView' => 'actions'])
            ->test(ApprovalInboxPage::class);
    }

    /**
     * @return list<string>
     */
    private function listedIds(Testable $page): array
    {
        return collect($page->viewData('unifiedActions')->all())
            ->map(fn ($row) => $row->item->id)
            ->values()
            ->all();
    }

    /**
     * @param  list<ActionProposal>  $proposals
     * @return list<string>
     */
    private function ids(array $proposals): array
    {
        return array_map(fn (ActionProposal $p) => $p->id, $proposals);
    }

    private function makeTeam(User $owner): Team
    {
        $team = Team::create([
            'name' => 'T '.bin2hex(random_bytes(3)),
            'slug' => 't-'.bin2hex(random_bytes(3)),
            'owner_id' => $owner->id,
            'settings' => [],
        ]);
        $team->users()->attach($owner, ['role' => 'owner']);

        return $team;
    }

    /**
     * @return list<ActionProposal> oldest first
     */
    private function seedProposals(int $count): array
    {
        $proposals = [];
        for ($i = 0; $i < $count; $i++) {
            $proposals[] = $this->seedProposal(sprintf('Proposal number %03d', $i), $this->base->copy()->addMinutes($i));
        }

        return $proposals;
    }

    private function seedProposal(string $summary, Carbon $createdAt, ?Team $team = null): ActionProposal
    {
        $proposal = ActionProposal::create([
            'team_id' => ($team ?? $this->team)->id,
            'actor_user_id' => $this->user->id,
            'target_type' => 'tool_call',
            'summary' => $summary,
            'payload' => [],
            'lineage' => [],
            'risk_level' => 'low',
            'status' => ActionProposalStatus::Pending,
        ]);
        $proposal->forceFill(['created_at' => $createdAt])->save();

        return $proposal;
    }

    private function seedOutboundApproval(string $subject, Carbon $createdAt, ?Team $team = null): ApprovalRequest
    {
        $teamId = ($team ?? $this->team)->id;
        $experiment = Experiment::factory()->create([
            'team_id' => $teamId,
            'status' => ExperimentStatus::AwaitingApproval,
        ]);
        $outbound = OutboundProposal::factory()->create([
            'team_id' => $teamId,
            'experiment_id' => $experiment->id,
            'content' => ['subject' => $subject, 'body' => 'Body'],
            'target' => ['email' => 'lead@example.com'],
        ]);

        $approval = ApprovalRequest::create([
            'team_id' => $teamId,
            'experiment_id' => $experiment->id,
            'outbound_proposal_id' => $outbound->id,
            'status' => ApprovalStatus::Pending,
        ]);
        $approval->forceFill(['created_at' => $createdAt])->save();

        return $approval;
    }
}
