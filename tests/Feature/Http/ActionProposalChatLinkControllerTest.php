<?php

namespace Tests\Feature\Http;

use App\Domain\Approval\Actions\CreatePermissionDenialProposalsAction;
use App\Domain\Approval\Enums\ActionProposalStatus;
use App\Domain\Approval\Events\ActionProposalApproved;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Services\ApprovalLinkSigner;
use App\Domain\Approval\Services\PasskeyStepUp;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Mockery;
use Tests\TestCase;

class ActionProposalChatLinkControllerTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['terms.current_version' => 0]);
        Event::fake([ActionProposalApproved::class]);

        $this->team = Team::factory()->create(['settings' => []]);
        $this->member = $this->userWithRole($this->team, 'member');
    }

    private function userWithRole(Team $team, string $role): User
    {
        $user = User::factory()->create(['current_team_id' => $team->id]);
        $user->teams()->attach($team->id, ['role' => $role]);

        return $user;
    }

    private function proposal(array $overrides = []): ActionProposal
    {
        $proposal = (new ActionProposal)->forceFill(array_merge([
            'team_id' => $this->team->id,
            'target_type' => 'tool_call',
            'summary' => 'Delete old reports',
            'payload' => ['path' => 'reports/<old>'],
            'risk_level' => 'low',
            'status' => 'pending',
        ], $overrides));
        $proposal->save();

        return $proposal;
    }

    private function link(ActionProposal $proposal, string $decision): string
    {
        return app(ApprovalLinkSigner::class)->proposalUrl($proposal, $decision);
    }

    private function passkeys(): void
    {
        $mock = Mockery::mock(PasskeyStepUp::class)->makePartial();
        $mock->shouldReceive('userHasPasskey')->andReturn(true);
        $this->app->instance(PasskeyStepUp::class, $mock);
    }

    private function statusOf(ActionProposal $proposal): ActionProposalStatus
    {
        return ActionProposalStatus::from((string) DB::table('action_proposals')->where('id', $proposal->id)->value('status'));
    }

    public function test_signed_get_shows_confirmation_with_arguments_and_leaves_pending(): void
    {
        $proposal = $this->proposal();

        $this->actingAs($this->member)
            ->get($this->link($proposal, 'approve'))
            ->assertOk()
            ->assertSee('Delete old reports')
            ->assertSee('tool_call')
            ->assertSee('reports/<old>')
            ->assertSee('<form', false)
            ->assertSee('Open approvals inbox');

        $this->assertSame(ActionProposalStatus::Pending, $this->statusOf($proposal));
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get($this->link($this->proposal(), 'approve'))->assertRedirect(route('login'));
    }

    public function test_tampered_or_expired_signature_is_forbidden(): void
    {
        $proposal = $this->proposal(['expires_at' => now()->addHour()]);
        $url = $this->link($proposal, 'approve');

        $this->actingAs($this->member)
            ->get(str_replace('/chat/approve', '/chat/reject', $url))
            ->assertForbidden();

        $this->travel(2)->hours();

        $this->actingAs($this->member)->get($url)->assertForbidden();
    }

    public function test_outsider_and_viewer_are_forbidden(): void
    {
        $proposal = $this->proposal();
        $url = $this->link($proposal, 'approve');
        $outsider = $this->userWithRole(Team::factory()->create(), 'owner');
        $viewer = $this->userWithRole($this->team, 'viewer');

        foreach ([$outsider, $viewer] as $user) {
            $this->actingAs($user)->get($url)->assertForbidden();
            $this->actingAs($user)->post($url)->assertForbidden();
        }

        $this->assertSame(ActionProposalStatus::Pending, $this->statusOf($proposal));
    }

    public function test_signer_rejects_unknown_decision(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->link($this->proposal(), 'delete');
    }

    public function test_member_post_approve_approves(): void
    {
        $proposal = $this->proposal();

        $this->actingAs($this->member)->post($this->link($proposal, 'approve'))->assertOk()->assertSee('Done');

        $this->assertSame(ActionProposalStatus::Approved, $this->statusOf($proposal));
        $this->assertSame($this->member->id, $proposal->refresh()->decided_by_user_id);
        $this->assertSame('Approved from chat link', $proposal->decision_reason);
        Event::assertDispatched(ActionProposalApproved::class);
    }

    public function test_member_post_reject_rejects_with_reason(): void
    {
        $proposal = $this->proposal();

        $this->actingAs($this->member)->post($this->link($proposal, 'reject'))->assertOk();

        $this->assertSame(ActionProposalStatus::Rejected, $this->statusOf($proposal));
        $this->assertSame('Rejected from chat link', $proposal->refresh()->decision_reason);
        Event::assertNotDispatched(ActionProposalApproved::class);
    }

    public function test_member_with_other_active_team_can_decide_and_keeps_active_team(): void
    {
        $proposal = $this->proposal();
        $otherTeam = Team::factory()->create();
        $this->member->teams()->attach($otherTeam->id, ['role' => 'owner']);
        $this->member->update(['current_team_id' => $otherTeam->id]);

        $this->actingAs($this->member)->post($this->link($proposal, 'approve'))->assertOk();

        $this->assertSame(ActionProposalStatus::Approved, $this->statusOf($proposal));
        $this->assertSame($otherTeam->id, $this->member->fresh()->current_team_id);
    }

    public function test_high_risk_with_passkey_cannot_be_approved_from_link(): void
    {
        $this->passkeys();
        $proposal = $this->proposal(['risk_level' => 'high']);
        $url = $this->link($proposal, 'approve');
        $stepUp = [PasskeyStepUp::SESSION_KEY => [
            'proposal_id' => $proposal->id,
            'user_id' => $this->member->id,
            'at' => now()->timestamp,
        ]];

        $this->actingAs($this->member)->get($url)
            ->assertOk()
            ->assertSee('passkey')
            ->assertSee('Open approvals inbox')
            ->assertDontSee('<form', false);

        $this->actingAs($this->member)->withSession($stepUp)->post($url)
            ->assertOk()
            ->assertSessionHas(PasskeyStepUp::SESSION_KEY);

        $this->assertSame(ActionProposalStatus::Pending, $this->statusOf($proposal));

        $this->actingAs($this->member)->post($this->link($proposal, 'reject'))->assertOk();

        $this->assertSame(ActionProposalStatus::Rejected, $this->statusOf($proposal));
    }

    public function test_member_cannot_grant_claude_code_permission(): void
    {
        $proposal = $this->proposal(['target_type' => CreatePermissionDenialProposalsAction::TARGET_TYPE]);

        $this->actingAs($this->member)->post($this->link($proposal, 'approve'))
            ->assertOk()
            ->assertSee('Only a team owner or admin');

        $this->assertSame(ActionProposalStatus::Pending, $this->statusOf($proposal));

        $owner = $this->userWithRole($this->team, 'owner');
        $this->actingAs($owner)->post($this->link($proposal, 'approve'))->assertOk();

        $this->assertSame(ActionProposalStatus::Approved, $this->statusOf($proposal));
    }

    public function test_already_decided_and_expired_proposals_are_not_changed(): void
    {
        $decided = $this->proposal();
        $url = $this->link($decided, 'reject');
        $decided->update(['status' => ActionProposalStatus::Approved, 'decided_at' => now()]);

        $this->actingAs($this->member)->post($url)->assertOk()->assertSee('already decided');
        $this->assertSame(ActionProposalStatus::Approved, $this->statusOf($decided));

        $expired = $this->proposal();
        $url = $this->link($expired, 'approve');
        $expired->update(['expires_at' => now()->subMinute()]);

        $this->actingAs($this->member)->post($url)->assertOk()->assertSee('expired')->assertDontSee('<form', false);
        $this->assertSame(ActionProposalStatus::Pending, $this->statusOf($expired));
    }
}
