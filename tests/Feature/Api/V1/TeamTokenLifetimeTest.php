<?php

namespace Tests\Feature\Api\V1;

use Laravel\Sanctum\PersonalAccessToken;

class TeamTokenLifetimeTest extends ApiTestCase
{
    private function storedToken(string $plainText): PersonalAccessToken
    {
        $token = PersonalAccessToken::findToken($plainText);
        $this->assertNotNull($token);

        return $token;
    }

    private function useBearer(string $plainText): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($plainText);
    }

    public function test_expires_in_days_sets_expiry_and_returns_it(): void
    {
        $this->actingAsApiUser();

        $response = $this->postJson('/api/v1/team/tokens', ['name' => 'week', 'expires_in_days' => 7])
            ->assertStatus(201);

        $token = $this->storedToken($response->json('data.token'));
        $this->assertNotNull($token->expires_at);
        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestamp(), $token->expires_at->getTimestamp(), 60);
        $this->assertNotNull($response->json('data.expires_at'));
        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestamp(), strtotime($response->json('data.expires_at')), 60);
    }

    public function test_default_lifetime_is_thirty_days(): void
    {
        $this->actingAsApiUser();

        $response = $this->postJson('/api/v1/team/tokens', ['name' => 'default'])->assertStatus(201);

        $token = $this->storedToken($response->json('data.token'));
        $this->assertNotNull($token->expires_at);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $token->expires_at->getTimestamp(), 60);
    }

    public function test_null_expires_in_days_creates_never_expiring_token(): void
    {
        $this->actingAsApiUser();

        $response = $this->postJson('/api/v1/team/tokens', ['name' => 'forever', 'expires_in_days' => null])
            ->assertStatus(201)
            ->assertJsonPath('data.expires_at', null);

        $this->assertNull($this->storedToken($response->json('data.token'))->expires_at);
    }

    public function test_never_expires_flag_creates_token_that_works_after_thirty_one_days(): void
    {
        $this->actingAsApiUser();

        $response = $this->postJson('/api/v1/team/tokens', ['name' => 'forever', 'never_expires' => true])
            ->assertStatus(201)
            ->assertJsonPath('data.expires_at', null);

        $plain = $response->json('data.token');
        $this->assertNull($this->storedToken($plain)->expires_at);

        $this->travel(31)->days();
        $this->useBearer($plain);
        $this->getJson('/api/v1/team')->assertOk();
    }

    public function test_sentry_fixes_token_still_works_on_day_31(): void
    {
        config(['sentry_watchdog.fix_token_ttl_days' => 90]);
        $this->actingAsApiUser();

        $response = $this->postJson('/api/v1/team/tokens', [
            'name' => 'fixer',
            'abilities' => ['team:'.$this->team->id, 'sentry-fixes'],
        ])->assertStatus(201);

        $plain = $response->json('data.token');
        $this->assertEqualsWithDelta(now()->addDays(90)->getTimestamp(), $this->storedToken($plain)->expires_at->getTimestamp(), 60);

        $this->travel(31)->days();
        $this->useBearer($plain);
        $this->getJson('/api/v1/sentry-fix-tasks')->assertOk();
    }

    public function test_invalid_expires_in_days_is_rejected(): void
    {
        $this->actingAsApiUser();

        $this->postJson('/api/v1/team/tokens', ['name' => 'bad', 'expires_in_days' => 0])->assertStatus(422);
        $this->postJson('/api/v1/team/tokens', ['name' => 'bad', 'expires_in_days' => 99999])->assertStatus(422);
    }

    public function test_listing_includes_expiry(): void
    {
        $this->actingAsApiUser();

        $this->postJson('/api/v1/team/tokens', ['name' => 'week', 'expires_in_days' => 7])->assertStatus(201);
        $this->postJson('/api/v1/team/tokens', ['name' => 'forever', 'never_expires' => true])->assertStatus(201);

        $data = collect($this->getJson('/api/v1/team/tokens')->assertOk()->json('data'))->keyBy('name');

        $this->assertNotNull($data['week']['expires_at']);
        $this->assertFalse($data['week']['never_expires']);
        $this->assertNull($data['forever']['expires_at']);
        $this->assertTrue($data['forever']['never_expires']);
    }
}
