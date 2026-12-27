<?php

namespace Tests\Feature\Livewire\Approvals;

use App\Domain\Approval\Actions\CreateApprovalRequestAction;
use App\Domain\Approval\Actions\ExpireStaleApprovalsAction;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Enums\ExperimentTrack;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Outbound\Models\OutboundProposal;
use App\Domain\Shared\Models\Team;
use App\Livewire\Approvals\ApprovalInboxPage;
use App\Livewire\Experiments\ExperimentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class ReopenExpiredApprovalPageTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->freezeSecond();

        [$this->owner, $this->team] = $this->member('owner');
        $this->actingAs($this->owner);
    }

    /**
     * @return array{User, Team}
     */
    private function member(string $role, ?Team $team = null): array
    {
        $user = User::factory()->create();
        $team ??= Team::factory()->create(['owner_id' => $user->id, 'settings' => []]);
        $team->users()->attach($user, ['role' => $role]);
        $user->update(['current_team_id' => $team->id]);

        return [$user, $team];
    }

    private function expiredRequest(?Team $team = null, bool $outbound = false): ApprovalRequest
    {
        $team ??= $this->team;
        $experiment = Experiment::factory()->create([
            'team_id' => $team->id,
            'user_id' => $team->owner_id,
            'track' => ExperimentTrack::Growth,
            'status' => ExperimentStatus::AwaitingApproval,
        ]);
        $proposal = $outbound
            ? OutboundProposal::factory()->create(['team_id' => $team->id, 'experiment_id' => $experiment->id])
            : null;
        $request = app(CreateApprovalRequestAction::class)->execute($experiment, $proposal);

        $this->travel(49)->hours();
        app(ExpireStaleApprovalsAction::class)->execute();

        return $request->refresh();
    }

    private function expiredTab(string $view = 'approvals'): Testable
    {
        return Livewire::test(ApprovalInboxPage::class)
            ->set('activeView', $view)
            ->set('statusTab', 'expired');
    }

    private function runPage(ApprovalRequest $request): Testable
    {
        return Livewire::test(ExperimentDetailPage::class, [
            'experiment' => Experiment::withoutGlobalScopes()->findOrFail($request->experiment_id),
        ]);
    }

    private function assertReopened(ApprovalRequest $request): void
    {
        $this->assertSame(
            ExperimentStatus::AwaitingApproval,
            Experiment::withoutGlobalScopes()->findOrFail($request->experiment_id)->status,
        );
        $this->assertSame(1, ApprovalRequest::withoutGlobalScopes()
            ->where('experiment_id', $request->experiment_id)
            ->where('status', ApprovalStatus::Pending)
            ->count());
    }

    public function test_expired_tab_offers_ask_again_and_reopens_the_run(): void
    {
        $request = $this->expiredRequest();

        $this->expiredTab()
            ->assertSee('Ask again')
            ->call('askAgain', $request->id)
            ->assertSee('Asked again');

        $this->assertReopened($request);
    }

    public function test_outbound_row_offers_ask_again_and_reopens_the_run(): void
    {
        $request = $this->expiredRequest(outbound: true);

        $this->expiredTab('actions')
            ->assertSee('Ask again')
            ->call('askAgain', $request->id);

        $this->assertReopened($request);
    }

    public function test_run_page_offers_ask_again_and_reopens_the_run(): void
    {
        $request = $this->expiredRequest();

        $this->runPage($request)
            ->assertSee('Ask again')
            ->call('askAgainForApproval')
            ->assertDontSee('Ask again');

        $this->assertReopened($request);
    }

    public function test_button_is_hidden_for_older_expired_rows_and_other_runs(): void
    {
        $request = $this->expiredRequest();
        $newer = $request->replicate();
        $newer->forceFill(['status' => ApprovalStatus::Rejected, 'created_at' => now()->addMinute()])->save();

        $this->expiredTab()->assertDontSee('Ask again');
        $this->runPage($request)->assertDontSee('Ask again');

        $other = $this->expiredRequest();
        Experiment::withoutGlobalScopes()->whereKey($other->experiment_id)->update(['status' => ExperimentStatus::Killed]);

        $this->expiredTab()->assertDontSee('Ask again');
        $this->runPage($other)->assertDontSee('Ask again');
    }

    public function test_viewer_sees_no_button_and_is_forbidden(): void
    {
        $request = $this->expiredRequest();
        [$viewer] = $this->member('viewer', $this->team);
        $this->actingAs($viewer);

        $this->expiredTab()
            ->assertDontSee('Ask again')
            ->call('askAgain', $request->id)
            ->assertForbidden();

        $this->runPage($request)
            ->assertDontSee('Ask again')
            ->call('askAgainForApproval')
            ->assertForbidden();

        $this->assertSame(1, ApprovalRequest::withoutGlobalScopes()->count());
    }

    public function test_another_teams_request_is_not_found(): void
    {
        [$otherOwner, $otherTeam] = $this->member('owner');
        // The expiry only sees the signed-in user's team.
        $this->actingAs($otherOwner);
        $request = $this->expiredRequest($otherTeam);
        $this->actingAs($this->owner);

        $this->expiredTab()
            ->call('askAgain', $request->id)
            ->assertStatus(404);

        $this->assertSame(1, ApprovalRequest::withoutGlobalScopes()->count());
        $this->assertSame(ApprovalStatus::Expired, ApprovalRequest::withoutGlobalScopes()->findOrFail($request->id)->status);
    }

    public function test_repeated_click_shows_an_error(): void
    {
        $request = $this->expiredRequest();
        $page = $this->expiredTab()->call('askAgain', $request->id);

        $page->call('askAgain', $request->id)->assertOk()->assertSee('can be asked again');

        $this->assertReopened($request);

        $second = $this->expiredRequest();
        $runPage = $this->runPage($second)->call('askAgainForApproval');
        $runPage->call('askAgainForApproval')->assertOk();

        $this->assertReopened($second);
    }
}
