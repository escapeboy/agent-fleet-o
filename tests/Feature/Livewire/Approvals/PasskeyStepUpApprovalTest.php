<?php

namespace Tests\Feature\Livewire\Approvals;

use App\Domain\Approval\Actions\CreateActionProposalAction;
use App\Domain\Approval\Enums\ActionProposalStatus;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Services\PasskeyStepUp;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Services\ToolApprovalGate;
use App\Livewire\Approvals\ApprovalInboxPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class PasskeyStepUpApprovalTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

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

    private function proposal(string $risk): ActionProposal
    {
        return app(CreateActionProposalAction::class)->execute(
            teamId: $this->team->id,
            targetType: 'tool_call',
            targetId: null,
            summary: 'Risky thing',
            payload: ['tool' => 'noop'],
            userId: $this->user->id,
            riskLevel: $risk,
        );
    }

    private function passkeyUser(bool $has): void
    {
        $mock = Mockery::mock(PasskeyStepUp::class)->makePartial();
        $mock->shouldReceive('userHasPasskey')->andReturn($has);
        $this->app->instance(PasskeyStepUp::class, $mock);
    }

    public function test_high_risk_approval_without_confirmation_is_held_and_asks_for_passkey(): void
    {
        $this->passkeyUser(true);
        $proposal = $this->proposal('high');

        Livewire::test(ApprovalInboxPage::class)
            ->call('approveProposal', $proposal->id)
            ->assertDispatched('passkey-step-up-required', proposalId: $proposal->id, withEdits: false);

        $this->assertSame(ActionProposalStatus::Pending, $proposal->fresh()->status);
    }

    public function test_high_risk_approval_with_fresh_confirmation_goes_through_once(): void
    {
        $this->passkeyUser(true);
        $proposal = $this->proposal('high');
        app(PasskeyStepUp::class)->markConfirmed($this->user, $proposal);

        Livewire::test(ApprovalInboxPage::class)
            ->call('approveProposal', $proposal->id)
            ->assertNotDispatched('passkey-step-up-required');

        $this->assertSame(ActionProposalStatus::Approved, $proposal->fresh()->status);
        $this->assertFalse(app(PasskeyStepUp::class)->isConfirmed($this->user, $proposal));
    }

    public function test_confirmation_for_another_proposal_does_not_count(): void
    {
        $this->passkeyUser(true);
        $first = $this->proposal('high');
        $second = $this->proposal('critical');
        app(PasskeyStepUp::class)->markConfirmed($this->user, $first);

        Livewire::test(ApprovalInboxPage::class)
            ->call('approveProposal', $second->id)
            ->assertDispatched('passkey-step-up-required');

        $this->assertSame(ActionProposalStatus::Pending, $second->fresh()->status);
    }

    public function test_user_without_passkey_approves_high_risk_directly(): void
    {
        $this->passkeyUser(false);
        $proposal = $this->proposal('high');

        Livewire::test(ApprovalInboxPage::class)
            ->call('approveProposal', $proposal->id)
            ->assertNotDispatched('passkey-step-up-required');

        $this->assertSame(ActionProposalStatus::Approved, $proposal->fresh()->status);
    }

    public function test_low_risk_proposal_does_not_need_passkey(): void
    {
        $this->passkeyUser(true);
        $proposal = $this->proposal('low');

        Livewire::test(ApprovalInboxPage::class)
            ->call('approveProposal', $proposal->id)
            ->assertNotDispatched('passkey-step-up-required');

        $this->assertSame(ActionProposalStatus::Approved, $proposal->fresh()->status);
    }

    public function test_approve_with_edits_is_held_until_passkey_confirmed(): void
    {
        $this->passkeyUser(true);
        $proposal = app(CreateActionProposalAction::class)->execute(
            teamId: $this->team->id,
            targetType: ToolApprovalGate::TARGET_TYPE,
            targetId: null,
            summary: 'Risky tool call',
            payload: ['tool' => 'noop', 'arguments' => ['x' => 1]],
            userId: $this->user->id,
            riskLevel: 'high',
        );

        $component = Livewire::test(ApprovalInboxPage::class)
            ->call('openArgumentEdit', $proposal->id)
            ->set('editedArgumentsJson', '{"x": 2}')
            ->call('approveProposalWithEdits')
            ->assertDispatched('passkey-step-up-required', proposalId: $proposal->id, withEdits: true)
            ->assertSet('editingArgumentsProposalId', $proposal->id)
            ->assertSet('editedArgumentsJson', '{"x": 2}');

        $this->assertSame(ActionProposalStatus::Pending, $proposal->fresh()->status);

        app(PasskeyStepUp::class)->markConfirmed($this->user, $proposal);
        $component->call('approveProposalWithEdits');

        $fresh = $proposal->fresh();
        $this->assertSame(ActionProposalStatus::Approved, $fresh->status);
        $this->assertSame(['x' => 2], (array) $fresh->payload['edited_arguments']);
    }

    public function test_expired_confirmation_is_rejected(): void
    {
        $this->passkeyUser(true);
        $proposal = $this->proposal('high');
        app(PasskeyStepUp::class)->markConfirmed($this->user, $proposal);

        $this->travel(PasskeyStepUp::TTL_SECONDS + 10)->seconds();

        $this->assertFalse(app(PasskeyStepUp::class)->isConfirmed($this->user, $proposal));
    }
}
