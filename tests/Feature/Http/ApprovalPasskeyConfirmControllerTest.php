<?php

namespace Tests\Feature\Http;

use App\Domain\Approval\Actions\CreateActionProposalAction;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Services\PasskeyStepUp;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LaravelWebauthn\Events\WebauthnAuthenticate;
use LaravelWebauthn\Models\WebauthnKey;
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

    /**
     * A validator that accepts the assertion and, like the library's own
     * validator, dispatches WebauthnAuthenticate with the verified key.
     */
    private function acceptingValidatorFor(string $keyOwnerId): void
    {
        $key = new WebauthnKey;
        $key->forceFill(['user_id' => $keyOwnerId]);

        $validator = Mockery::mock(CredentialAssertionValidator::class);
        $validator->shouldReceive('__invoke')->once()->andReturnUsing(function () use ($key): bool {
            WebauthnAuthenticate::dispatch($key);

            return true;
        });
        $this->app->instance(CredentialAssertionValidator::class, $validator);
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

        // Building the library's algorithm manager raises an E_USER_WARNING about
        // the legacy RS1 algorithm (the library's own /webauthn/auth/options route
        // hits the same warning in tests); keep it from becoming an exception so
        // the real PrepareAssertionData output and its JSON encoding are exercised.
        $previous = error_reporting(E_ALL & ~E_USER_WARNING);
        try {
            $this->actingAs($this->user)
                ->postJson(route('approvals.passkey.options', $proposal->id))
                ->assertOk()
                ->assertJsonStructure(['publicKey' => ['challenge']]);
        } finally {
            error_reporting($previous);
        }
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

    public function test_confirm_with_own_verified_key_marks_the_proposal_confirmed(): void
    {
        $proposal = $this->proposal();
        $this->acceptingValidatorFor((string) $this->user->id);

        $this->actingAs($this->user)
            ->postJson(route('approvals.passkey.confirm', $proposal->id), $this->assertion())
            ->assertOk()
            ->assertJson(['confirmed' => true]);

        $this->assertTrue(app(PasskeyStepUp::class)->isConfirmed($this->user, $proposal));
    }

    public function test_confirm_with_another_users_key_returns_422_and_does_not_confirm(): void
    {
        $proposal = $this->proposal();
        $other = User::factory()->create();
        $this->acceptingValidatorFor((string) $other->id);

        $this->actingAs($this->user)
            ->postJson(route('approvals.passkey.confirm', $proposal->id), $this->assertion())
            ->assertStatus(422);

        $this->assertFalse(app(PasskeyStepUp::class)->isConfirmed($this->user, $proposal));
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
