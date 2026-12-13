<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Shared\Models\Team;
use App\Infrastructure\Auth\SanctumTokenIssuer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Wrong bearer tokens are limited per IP: after 20 failed attempts within a
 * minute every further bearer-token request from that IP gets 429.
 */
class FailedTokenThrottleTest extends TestCase
{
    use RefreshDatabase;

    private const LIMIT = 20;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $manager = $this->app->make('cache');
        foreach (array_keys(config('cache.stores')) as $storeName) {
            try {
                $manager->store($storeName)->flush();
            } catch (\Throwable) {
                // Some stores may not be wired up in tests.
            }
        }

        $this->withoutMiddleware([ThrottleRequests::class, ThrottleRequestsWithRedis::class]);

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Failed Token Team',
            'slug' => 'failed-token-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
    }

    private function validToken(): string
    {
        return SanctumTokenIssuer::create($this->user, 'x', ['team:'.$this->team->id])->plainTextToken;
    }

    private function meWithToken(string $token, string $ip = '10.0.0.1'): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withToken($token)
            ->getJson('/api/v1/me');
    }

    private function exhaust(string $ip = '10.0.0.1'): void
    {
        for ($i = 0; $i < self::LIMIT; $i++) {
            $this->meWithToken('wrong-token-'.$i, $ip)->assertStatus(401);
        }
    }

    public function test_wrong_tokens_are_locked_out_after_the_limit(): void
    {
        $this->exhaust();

        $response = $this->meWithToken('wrong-token-final');

        $response->assertStatus(429);
        $response->assertHeader('Retry-After');
        $response->assertJsonStructure(['message']);
    }

    public function test_valid_token_is_also_locked_once_the_ip_is_locked(): void
    {
        $this->exhaust();

        $this->meWithToken($this->validToken())->assertStatus(429);
    }

    public function test_valid_tokens_and_tokenless_requests_are_never_counted(): void
    {
        $token = $this->validToken();

        for ($i = 0; $i < 25; $i++) {
            $this->meWithToken($token)->assertOk();
        }

        for ($i = 0; $i < 25; $i++) {
            $this->app['auth']->forgetGuards();
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
                ->withoutToken()
                ->getJson('/api/v1/me')
                ->assertStatus(401);
        }
    }

    public function test_lockout_expires_after_the_window(): void
    {
        $this->exhaust();
        $this->meWithToken('wrong-token-final')->assertStatus(429);

        $this->travel(61)->seconds();

        $this->meWithToken('wrong-token-later')->assertStatus(401);
        $this->meWithToken($this->validToken())->assertOk();
    }

    public function test_failures_from_one_ip_do_not_lock_another_ip(): void
    {
        $this->exhaust('10.0.0.1');

        $this->meWithToken('wrong-token-a', '10.0.0.1')->assertStatus(429);
        $this->meWithToken('wrong-token-b', '10.0.0.2')->assertStatus(401);
        $this->meWithToken($this->validToken(), '10.0.0.2')->assertOk();
    }

    public function test_reaching_the_limit_logs_one_warning(): void
    {
        $log = Log::spy();

        $this->exhaust();
        $this->meWithToken('wrong-token-final')->assertStatus(429);

        $log->shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => $message === 'api.failed_token_lockout'
                && ($context['ip'] ?? null) === '10.0.0.1'
                && ($context['path'] ?? null) === 'api/v1/me')
            ->once();
    }
}
