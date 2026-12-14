<?php

namespace Tests\Feature\Api\V1;

use App\Infrastructure\Auth\SanctumTokenIssuer;
use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

class TeamTokenRotateTest extends ApiTestCase
{
    private function authAs(User $user): static
    {
        $this->withToken(SanctumTokenIssuer::create($user, 'caller', ['team:'.$this->team->id])->plainTextToken);

        return $this;
    }

    public function test_rotate_issues_same_name_abilities_and_lifetime(): void
    {
        $old = SanctumTokenIssuer::create($this->user, 'ci', ['team:'.$this->team->id], now()->addDays(7))->accessToken;
        $old->forceFill(['created_at' => now()->subDays(3)])->save();
        $old->forceFill(['expires_at' => now()->addDays(4)])->save();

        $response = $this->authAs($this->user)
            ->postJson("/api/v1/team/tokens/{$old->id}/rotate")
            ->assertCreated()
            ->assertJsonPath('data.name', 'ci')
            ->assertJsonPath('data.revoked_token_id', $old->id);

        $plain = $response->json('data.token');
        $this->assertIsString($plain);

        $new = PersonalAccessToken::findToken($plain);
        $this->assertNotNull($new);
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame('ci', $new->name);
        $this->assertSame(['team:'.$this->team->id], $new->abilities);
        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestamp(), $new->expires_at->getTimestamp(), 120);
        $this->assertNull(PersonalAccessToken::find($old->id));
    }

    public function test_never_expiring_token_stays_never_expiring(): void
    {
        $old = SanctumTokenIssuer::create($this->user, 'forever', ['team:'.$this->team->id], null)->accessToken;

        $response = $this->authAs($this->user)
            ->postJson("/api/v1/team/tokens/{$old->id}/rotate")
            ->assertCreated()
            ->assertJsonPath('data.expires_at', null);

        $new = PersonalAccessToken::findToken($response->json('data.token'));
        $this->assertNotNull($new);
        $this->assertNull($new->expires_at);
        $this->assertNull(PersonalAccessToken::find($old->id));
    }

    public function test_old_token_stops_working_after_rotation(): void
    {
        $old = SanctumTokenIssuer::create($this->user, 'self', ['team:'.$this->team->id], now()->addDays(30));

        $response = $this->withToken($old->plainTextToken)
            ->postJson("/api/v1/team/tokens/{$old->accessToken->id}/rotate")
            ->assertCreated();

        $this->app['auth']->forgetGuards();
        $this->withToken($old->plainTextToken)->getJson('/api/v1/team')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withToken($response->json('data.token'))->getJson('/api/v1/team')->assertOk();
    }

    public function test_other_users_token_gives_404(): void
    {
        $other = $this->createTeamMember('member');
        $theirs = SanctumTokenIssuer::create($other, 'theirs', ['team:'.$this->team->id])->accessToken;

        $this->authAs($this->user)
            ->postJson("/api/v1/team/tokens/{$theirs->id}/rotate")
            ->assertNotFound();

        $this->assertNotNull(PersonalAccessToken::find($theirs->id));
        $this->assertSame(1, PersonalAccessToken::where('name', 'theirs')->count());
    }

    public function test_member_cannot_rotate_automation_token(): void
    {
        $member = $this->createTeamMember('member');
        $token = SanctumTokenIssuer::create($member, 'bot', ['team:'.$this->team->id, 'automation'])->accessToken;

        $this->authAs($member)
            ->postJson("/api/v1/team/tokens/{$token->id}/rotate")
            ->assertForbidden();

        $this->assertNotNull(PersonalAccessToken::find($token->id));
    }

    public function test_owner_can_rotate_automation_token(): void
    {
        $token = SanctumTokenIssuer::create($this->user, 'bot', ['team:'.$this->team->id, 'automation'])->accessToken;

        $this->authAs($this->user)
            ->postJson("/api/v1/team/tokens/{$token->id}/rotate")
            ->assertCreated()
            ->assertJsonPath('data.abilities', ['team:'.$this->team->id, 'automation']);
    }
}
