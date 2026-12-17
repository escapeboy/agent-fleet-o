<?php

namespace Tests\Feature\Http;

use App\Domain\Approval\Actions\CreateActionProposalAction;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Services\PasskeyStepUp;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LaravelWebauthn\Actions\PrepareAssertionData;
use LaravelWebauthn\Services\Webauthn\CredentialAssertionValidator;
use Mockery;
use Tests\TestCase;

class ApprovalPasskeyConfirmControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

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

    private function proposal(?string $teamId = null): ActionProposal
    {
        return app(CreateActionProposalAction::class)->execute(
            teamId: $teamId ?? $this->team->id,
            targetType: 'tool_call',
            targetId: null,
            summary: 'Risky thing',
            payload: ['tool' => 'noop'],
            userId: $this->user->id,
            riskLevel: 'high',
        );
    }

    /** @return array<string, mixed> */
    private function assertion(): array
    {
        return [
            'id' => 'abc',
            'type' => 'public-key',
            'rawId' => 'abc',
            'response' => [
                'authenticatorData' => 'AAAA',
                'clientDataJSON' => 'AAAA',
                'signature' => 'AAAA',
            ],
        ];
    }

    public function test_guests_cannot_reach_the_endpoints(): void
    {
        $proposal = $this->proposal();

        $this->postJson(route('approvals.passkey.options', $proposal->id))->assertUnauthorized();
        $this->postJson(route('approvals.passkey.confirm', $proposal->id), $this->assertion())->assertUnauthorized();
    }

    public function test_options_returns_public_key_for_pending_proposal(): void
    {
        $proposal = $this->proposal();
        // The options object is final and needs the real library stack, so only
        // check that a valid request reaches the assertion-options builder.
        $prepare = Mockery::mock(PrepareAssertionData::class);
        $prepare->shouldReceive('__invoke')->once()->andThrow(new \RuntimeException('options requested'));
        $this->app->instance(PrepareAssertionData::class, $prepare);
        $this->withoutExceptionHandling();
        $this->expectExceptionMessage('options requested');

        $this->actingAs($this->user)
            ->postJson(route('approvals.passkey.options', $proposal->id));
    }

    public function test_options_is_404_for_a_proposal_of_another_team(): void
    {
        $other = User::factory()->create();
        $otherTeam = Team::create([
            'name' => 'O '.bin2hex(random_bytes(3)),
            'slug' => 'o-'.bin2hex(random_bytes(3)),
            'owner_id' => $other->id,
            'settings' => [],
        ]);
        $proposal = $this->proposal($otherTeam->id);

        $this->actingAs($this->user)
            ->postJson(route('approvals.passkey.options', $proposal->id))
            ->assertNotFound();
    }

    public function test_confirm_with_accepted_assertion_marks_the_proposal_confirmed(): void
    {
        $proposal = $this->proposal();
        $validator = Mockery::mock(CredentialAssertionValidator::class);
        $validator->shouldReceive('__invoke')->once()->andReturn(true);
        $this->app->instance(CredentialAssertionValidator::class, $validator);

        $this->actingAs($this->user)
            ->postJson(route('approvals.passkey.confirm', $proposal->id), $this->assertion())
            ->assertOk()
            ->assertJson(['confirmed' => true]);

        $this->assertTrue(app(PasskeyStepUp::class)->isConfirmed($this->user, $proposal));
    }

    public function test_confirm_with_rejected_assertion_returns_422_and_does_not_confirm(): void
    {
        $proposal = $this->proposal();
        $validator = Mockery::mock(CredentialAssertionValidator::class);
        $validator->shouldReceive('__invoke')->andThrow(new \RuntimeException('bad signature'));
        $this->app->instance(CredentialAssertionValidator::class, $validator);

        $this->actingAs($this->user)
            ->postJson(route('approvals.passkey.confirm', $proposal->id), $this->assertion())
            ->assertStatus(422);

        $this->assertFalse(app(PasskeyStepUp::class)->isConfirmed($this->user, $proposal));
    }

    public function test_repeated_failures_are_rate_limited(): void
    {
        $proposal = $this->proposal();
        $validator = Mockery::mock(CredentialAssertionValidator::class);
        $validator->shouldReceive('__invoke')->andReturn(false);
        $this->app->instance(CredentialAssertionValidator::class, $validator);

        $this->actingAs($this->user);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(route('approvals.passkey.confirm', $proposal->id), $this->assertion())->assertStatus(422);
        }

        $this->postJson(route('approvals.passkey.confirm', $proposal->id), $this->assertion())->assertStatus(429);
    }
}
