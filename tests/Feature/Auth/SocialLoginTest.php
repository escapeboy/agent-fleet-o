<?php

namespace Tests\Feature\Auth;

use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserSocialAccount;
use App\Models\User;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\Provider as SocialiteProvider;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SocialLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Disable rate limiting and CSRF — both interfere with in-process test requests
        $this->withoutMiddleware([ThrottleRequests::class, ThrottleRequestsWithRedis::class, VerifyCsrfToken::class, ValidateCsrfToken::class]);

        // Both are env-driven (TERMS_CURRENT_VERSION, SOCIAL_VERIFIED_EMAIL_PROVIDERS). A dev
        // container exports .env as process env, which beats phpunit.xml, so pin them here:
        // a terms version > 0 redirects the unlink requests to the terms page, and a custom
        // verified-provider list stops google/github/x from auto-verifying and auto-linking.
        config([
            'terms.current_version' => 0,
            'social.verified_email_providers' => ['google', 'github', 'linkedin-openid', 'x', 'apple'],
        ]);
    }

    /** Create a user with a team (required because cloud EnsureTeamExists middleware redirects teamless users to /onboarding) */
    protected function userWithTeam(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $team = Team::create([
            'name' => 'Test Team',
            'slug' => 'test-team-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $team->id]);
        $team->users()->attach($user, ['role' => 'owner']);

        return $user;
    }

    protected function mockSocialiteUser(
        string $id = '12345',
        string $email = 'social@example.com',
        string $name = 'Social User',
        ?string $token = 'access-token',
        ?string $refreshToken = null,
        ?int $expiresIn = 3600,
    ): SocialiteUser {
        $mock = Mockery::mock(SocialiteUser::class);
        $mock->shouldReceive('getId')->andReturn($id);
        $mock->shouldReceive('getEmail')->andReturn($email);
        $mock->shouldReceive('getName')->andReturn($name);
        $mock->shouldReceive('getAvatar')->andReturn(null);
        $mock->token = $token;
        $mock->refreshToken = $refreshToken;
        $mock->expiresIn = $expiresIn;
        $mock->user = [];

        return $mock;
    }

    /** Create a Socialite driver mock that accepts enablePKCE() then returns the $socialUser on ->user() */
    protected function mockDriver(SocialiteUser $socialUser): SocialiteProvider
    {
        $driver = Mockery::mock(SocialiteProvider::class);
        $driver->shouldReceive('enablePKCE')->andReturnSelf()->byDefault();
        // Apple runs stateless with a cookie-carried nonce (see SocialAuthController::appleDriver()).
        $driver->shouldReceive('stateless')->andReturnSelf()->byDefault();
        $driver->shouldReceive('cookieNonce')->andReturnSelf()->byDefault();
        $driver->shouldReceive('user')->andReturn($socialUser)->byDefault();
        $driver->shouldReceive('redirect')->andReturn(redirect('https://provider.example.com/oauth'));

        return $driver;
    }

    // ── redirect ─────────────────────────────────────────────────────────────

    public function test_redirect_returns_redirect_for_supported_provider(): void
    {
        $driver = $this->mockDriver($this->mockSocialiteUser());
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

        $response = $this->get(route('auth.social.redirect', 'google'));

        $response->assertRedirect();
    }

    public function test_redirect_returns_404_for_unsupported_provider(): void
    {
        $response = $this->get(route('auth.social.redirect', 'unsupported'));

        $response->assertNotFound();
    }

    // ── callback: new user ────────────────────────────────────────────────────

    public function test_callback_creates_new_user_for_google(): void
    {
        $socialUser = $this->mockSocialiteUser(email: 'new@example.com');
        $driver = $this->mockDriver($socialUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

        $response = $this->get(route('auth.social.callback', 'google'));

        $response->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('users', ['email' => 'new@example.com', 'password' => null]);
        $this->assertDatabaseHas('user_social_accounts', ['provider' => 'google', 'provider_user_id' => '12345']);

        // Google is a verified provider — email_verified_at should be set
        $user = User::where('email', 'new@example.com')->first();
        $this->assertNotNull($user->email_verified_at);
    }

    // ── callback: plugin-registered verified provider ────────────────────────

    public function test_callback_marks_email_verified_for_plugin_registered_verified_provider(): void
    {
        // Simulate a plugin extending both the allowed-provider list and the
        // trusted-email-provider list (e.g. a corporate OIDC IdP like Lukanet).
        config([
            'social.providers' => array_merge(config('social.providers', []), ['lukanet']),
            'social.verified_email_providers' => array_merge(config('social.verified_email_providers', []), ['lukanet']),
        ]);

        $socialUser = $this->mockSocialiteUser(id: 'lukanet-1', email: 'employee@lukanet.example');
        $driver = $this->mockDriver($socialUser);
        Socialite::shouldReceive('driver')->with('lukanet')->andReturn($driver);

        $response = $this->get(route('auth.social.callback', 'lukanet'));

        $response->assertRedirect(route('dashboard'));

        $user = User::where('email', 'employee@lukanet.example')->first();
        $this->assertNotNull($user);
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_callback_leaves_email_unverified_for_provider_absent_from_verified_list(): void
    {
        // Custom provider is allowed, but NOT on the trusted-email list.
        config([
            'social.providers' => array_merge(config('social.providers', []), ['unknown-idp']),
            'social.verified_email_providers' => ['google', 'github', 'linkedin-openid', 'x', 'apple'],
        ]);

        $socialUser = $this->mockSocialiteUser(id: 'unk-1', email: 'someone@unknown.example');
        $driver = $this->mockDriver($socialUser);
        Socialite::shouldReceive('driver')->with('unknown-idp')->andReturn($driver);

        $this->get(route('auth.social.callback', 'unknown-idp'));

        $user = User::where('email', 'someone@unknown.example')->first();
        $this->assertNotNull($user);
        $this->assertNull($user->email_verified_at);
    }

    public function test_callback_refuses_to_link_unverified_provider_to_existing_email(): void
    {
        // An operator/plugin adds a driver to social.providers but NOT to
        // social.verified_email_providers. Such a provider does not guarantee
        // the email claim — allowing auto-link on email match would let an
        // attacker take over an existing account by claiming the victim's email.
        config([
            'social.providers' => array_merge(config('social.providers', []), ['unknown-idp']),
            'social.verified_email_providers' => ['google', 'github', 'linkedin-openid', 'x', 'apple'],
        ]);

        $victim = User::factory()->create(['email' => 'victim@example.com', 'password' => bcrypt('secret')]);

        $socialUser = $this->mockSocialiteUser(id: 'attacker-1', email: 'victim@example.com');
        $driver = $this->mockDriver($socialUser);
        Socialite::shouldReceive('driver')->with('unknown-idp')->andReturn($driver);

        $response = $this->get(route('auth.social.callback', 'unknown-idp'));

        // Must NOT log in as the victim, must NOT attach the attacker's social account.
        $this->assertGuest();
        $this->assertDatabaseMissing('user_social_accounts', [
            'user_id' => $victim->id,
            'provider' => 'unknown-idp',
        ]);
        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors(['social']);
    }

    // ── callback: existing social account (returning user) ───────────────────

    public function test_callback_logs_in_existing_social_account_user(): void
    {
        $user = User::factory()->create(['email' => 'returning@example.com']);
        UserSocialAccount::create([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_user_id' => '99999',
            'email' => 'returning@example.com',
        ]);

        $socialUser = $this->mockSocialiteUser(id: '99999', email: 'returning@example.com');
        $driver = $this->mockDriver($socialUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

        $response = $this->get(route('auth.social.callback', 'google'));

        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    // ── callback: email match auto-link for trusted providers ────────────────

    public function test_callback_auto_links_verified_provider_to_existing_email(): void
    {
        $user = User::factory()->create(['email' => 'existing@example.com', 'password' => bcrypt('secret')]);

        $socialUser = $this->mockSocialiteUser(email: 'existing@example.com');
        $driver = $this->mockDriver($socialUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

        $response = $this->get(route('auth.social.callback', 'google'));

        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('user_social_accounts', ['user_id' => $user->id, 'provider' => 'google']);
    }

    // ── callback: email collect for providers that may omit it ───────────────

    public function test_callback_redirects_to_collect_email_when_email_missing(): void
    {
        $socialUser = Mockery::mock(SocialiteUser::class);
        $socialUser->shouldReceive('getId')->andReturn('77777');
        $socialUser->shouldReceive('getEmail')->andReturn(null);
        $socialUser->shouldReceive('getName')->andReturn('No Email User');
        $socialUser->shouldReceive('getAvatar')->andReturn(null);
        $socialUser->token = 'tok';
        $socialUser->refreshToken = null;
        $socialUser->expiresIn = null;
        $socialUser->user = [];

        $driver = $this->mockDriver($socialUser);
        Socialite::shouldReceive('driver')->with('x')->andReturn($driver);

        $response = $this->get(route('auth.social.callback', 'x'));

        $response->assertRedirect(route('auth.social.collect-email'));
        $this->assertNotNull(session('pending_social_auth'));
    }

    public function test_store_email_rejects_existing_email_to_prevent_account_takeover(): void
    {
        // Simulate a pending social auth session (provider gave no email)
        session(['pending_social_auth' => [
            'provider' => 'x',
            'provider_id' => '77777',
            'name' => 'Attacker',
            'avatar' => null,
        ]]);

        $victim = User::factory()->create(['email' => 'victim@example.com']);

        $response = $this->post(route('auth.social.store-email'), ['email' => 'victim@example.com']);

        // Must NOT log in as the victim
        $response->assertSessionHasErrors(['email']);
        $this->assertGuest();

        // Victim's account must remain untouched (no social account added)
        $this->assertDatabaseMissing('user_social_accounts', ['user_id' => $victim->id]);
    }

    public function test_store_email_creates_new_account_for_fresh_email(): void
    {
        session(['pending_social_auth' => [
            'provider' => 'x',
            'provider_id' => '88888',
            'name' => 'New User',
            'avatar' => null,
        ]]);

        $response = $this->post(route('auth.social.store-email'), ['email' => 'newuser@example.com']);

        $response->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('users', ['email' => 'newuser@example.com']);
        $this->assertDatabaseHas('user_social_accounts', ['provider' => 'x', 'provider_user_id' => '88888']);
    }

    // ── callback: X/Apple auto-link (all providers are verified) ────────────

    public function test_callback_x_auto_links_to_existing_account_with_matching_email(): void
    {
        $user = User::factory()->create(['email' => 'x-user@example.com']);

        $socialUser = $this->mockSocialiteUser(id: '55555', email: 'x-user@example.com');
        $driver = $this->mockDriver($socialUser);
        Socialite::shouldReceive('driver')->with('x')->andReturn($driver);

        $response = $this->get(route('auth.social.callback', 'x'));

        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('user_social_accounts', ['user_id' => $user->id, 'provider' => 'x']);
    }

    // ── unlink: safety guard ─────────────────────────────────────────────────

    public function test_unlink_prevents_removing_last_auth_method(): void
    {
        $user = $this->userWithTeam(['password' => null]);
        UserSocialAccount::create([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_user_id' => '111',
            'email' => $user->email,
        ]);

        $response = $this->actingAs($user)->delete(route('auth.social.unlink', 'google'));

        $response->assertSessionHasErrors(['social']);
        $this->assertDatabaseHas('user_social_accounts', ['user_id' => $user->id, 'provider' => 'google']);
    }

    public function test_unlink_succeeds_when_user_has_password(): void
    {
        $user = $this->userWithTeam(['password' => bcrypt('secret')]);
        UserSocialAccount::create([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_user_id' => '222',
            'email' => $user->email,
        ]);

        $response = $this->actingAs($user)->delete(route('auth.social.unlink', 'google'));

        $response->assertRedirect();
        $this->assertDatabaseMissing('user_social_accounts', ['user_id' => $user->id, 'provider' => 'google']);
    }

    public function test_unlink_succeeds_when_multiple_social_accounts_exist(): void
    {
        $user = $this->userWithTeam(['password' => null]);
        UserSocialAccount::create(['user_id' => $user->id, 'provider' => 'google', 'provider_user_id' => '333', 'email' => $user->email]);
        UserSocialAccount::create(['user_id' => $user->id, 'provider' => 'github', 'provider_user_id' => '444', 'email' => $user->email]);

        $response = $this->actingAs($user)->delete(route('auth.social.unlink', 'github'));

        $response->assertRedirect();
        $this->assertDatabaseMissing('user_social_accounts', ['user_id' => $user->id, 'provider' => 'github']);
        $this->assertDatabaseHas('user_social_accounts', ['user_id' => $user->id, 'provider' => 'google']);
    }

    // ── Apple: cross-site form_post must not depend on the Lax session cookie ──

    protected function useAppleConfig(): void
    {
        config(['services.apple' => [
            'client_id' => 'net.example.signin',
            'client_secret' => 'secret',
            'redirect' => 'https://fleetq.test/auth/apple/callback',
        ]]);
    }

    public function test_apple_redirect_is_stateless_and_sets_samesite_none_nonce_cookie(): void
    {
        $this->useAppleConfig();

        $response = $this->get(route('auth.social.redirect', 'apple'));

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertStringStartsWith('https://appleid.apple.com/auth/authorize', $location);
        $this->assertStringContainsString('response_mode=form_post', $location);
        $this->assertStringContainsString('nonce=', $location);
        // No session-bound state: it could not survive Apple's cross-site POST.
        $this->assertStringNotContainsString('state=', $location);

        $cookie = collect($response->headers->getCookies())
            ->first(fn ($c) => $c->getName() === 'socialite_apple_nonce');
        $this->assertNotNull($cookie, 'nonce cookie missing');
        $this->assertSame('none', $cookie->getSameSite());
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
    }

    public function test_apple_callback_without_nonce_cookie_redirects_to_login_without_error_report(): void
    {
        $this->useAppleConfig();
        Log::spy();

        $response = $this->post(route('auth.apple.callback'), ['code' => 'replayed-code']);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors(['social']);
        $this->assertGuest();
        $this->assertDatabaseCount('user_social_accounts', 0);
        Log::shouldNotHaveReceived('error');
    }

    public function test_apple_callback_with_tampered_nonce_cookie_is_rejected_without_error_report(): void
    {
        $this->useAppleConfig();
        Log::spy();

        $response = $this->withUnencryptedCookie('socialite_apple_nonce', 'forged-value')
            ->post(route('auth.apple.callback'), ['code' => 'attacker-code']);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors(['social']);
        $this->assertGuest();
        $this->assertDatabaseCount('user_social_accounts', 0);
        Log::shouldNotHaveReceived('error');
    }

    public function test_apple_callback_invalid_state_exception_redirects_to_login_without_error_report(): void
    {
        $driver = $this->mockDriver($this->mockSocialiteUser());
        $driver->shouldReceive('user')->andThrow(new InvalidStateException);
        Socialite::shouldReceive('driver')->with('apple')->andReturn($driver);
        Log::spy();

        $response = $this->post(route('auth.apple.callback'));

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors(['social']);
        $this->assertGuest();
        Log::shouldNotHaveReceived('error');
    }

    public function test_apple_callback_other_failures_are_still_reported_as_errors(): void
    {
        $driver = $this->mockDriver($this->mockSocialiteUser());
        $driver->shouldReceive('user')->andThrow(new \RuntimeException('apple token endpoint down'));
        Socialite::shouldReceive('driver')->with('apple')->andReturn($driver);
        Log::spy();

        $response = $this->post(route('auth.apple.callback'));

        $response->assertRedirect(route('login'));
        $this->assertGuest();
        Log::shouldHaveReceived('error')->once();
    }

    public function test_generic_callback_invalid_state_redirects_to_login_without_error_report(): void
    {
        $driver = $this->mockDriver($this->mockSocialiteUser());
        $driver->shouldReceive('user')->andThrow(new InvalidStateException);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);
        Log::spy();

        $response = $this->get(route('auth.social.callback', 'google'));

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors(['social']);
        $this->assertGuest();
        Log::shouldNotHaveReceived('error');
    }

    // ── Apple: Connect flow, error classification, single-use cookies ────────

    /** Strip the EncryptCookies layer (and its value prefix) the way the middleware does on the next request. */
    private function browserCookieValue(string $value): string
    {
        return CookieValuePrefix::remove(Crypt::decryptString($value));
    }

    private function appleLinkCookie(string $userId, string $nonce, ?int $exp = null): string
    {
        return Crypt::encryptString(json_encode([
            'uid' => $userId,
            'nonce' => $nonce,
            'exp' => $exp ?? time() + 600,
        ]));
    }

    private function mockAppleDriverFor(SocialiteUser $socialUser): void
    {
        $driver = $this->mockDriver($socialUser);
        Socialite::shouldReceive('driver')->with('apple')->andReturn($driver);
    }

    public function test_apple_connect_from_settings_attaches_to_linking_user_and_creates_no_user(): void
    {
        $owner = $this->userWithTeam(['email' => 'owner@example.com']);
        // Hide My Email: a different address than the owner's.
        $this->mockAppleDriverFor($this->mockSocialiteUser(id: 'apple.link.1', email: 'relay@privaterelay.appleid.com'));
        $usersBefore = User::count();

        // Cross-site POST: no session cookie, only the two Apple cookies.
        $response = $this
            ->withCookie('socialite_apple_nonce', Crypt::encryptString('n-1'))
            ->withCookie('socialite_apple_link', $this->appleLinkCookie((string) $owner->id, 'n-1'))
            ->post(route('auth.apple.callback'), ['code' => 'c']);

        $response->assertRedirect(route('team.settings'));
        $this->assertSame($usersBefore, User::count(), 'link flow must never create a user');
        $this->assertGuest();
        $this->assertDatabaseHas('user_social_accounts', [
            'provider' => 'apple',
            'provider_user_id' => 'apple.link.1',
            'user_id' => $owner->id,
        ]);
    }

    public function test_apple_connect_refuses_apple_account_owned_by_another_user(): void
    {
        $owner = $this->userWithTeam(['email' => 'owner@example.com']);
        $other = $this->userWithTeam(['email' => 'other@example.com']);
        UserSocialAccount::create([
            'user_id' => $other->id,
            'provider' => 'apple',
            'provider_user_id' => 'apple.taken',
        ]);
        $this->mockAppleDriverFor($this->mockSocialiteUser(id: 'apple.taken', email: 'x@example.com'));

        $response = $this
            ->withCookie('socialite_apple_nonce', Crypt::encryptString('n-1'))
            ->withCookie('socialite_apple_link', $this->appleLinkCookie((string) $owner->id, 'n-1'))
            ->post(route('auth.apple.callback'), ['code' => 'c']);

        $response->assertRedirect(route('team.settings'));
        $response->assertSessionHasErrors(['social']);
        $this->assertDatabaseHas('user_social_accounts', ['provider_user_id' => 'apple.taken', 'user_id' => $other->id]);
        $this->assertDatabaseMissing('user_social_accounts', ['provider_user_id' => 'apple.taken', 'user_id' => $owner->id]);
    }

    public function test_apple_connect_with_link_cookie_not_bound_to_nonce_is_rejected(): void
    {
        $owner = $this->userWithTeam(['email' => 'owner@example.com']);
        $this->mockAppleDriverFor($this->mockSocialiteUser(id: 'apple.evil', email: 'evil@example.com'));
        $usersBefore = User::count();

        $response = $this
            ->withCookie('socialite_apple_nonce', Crypt::encryptString('attacker-nonce'))
            ->withCookie('socialite_apple_link', $this->appleLinkCookie((string) $owner->id, 'victim-nonce'))
            ->post(route('auth.apple.callback'), ['code' => 'c']);

        $response->assertRedirect(route('login'));
        $this->assertSame($usersBefore, User::count());
        $this->assertDatabaseCount('user_social_accounts', 0);
    }

    public function test_apple_connect_with_forged_or_expired_link_cookie_is_rejected(): void
    {
        $owner = $this->userWithTeam(['email' => 'owner@example.com']);
        $this->mockAppleDriverFor($this->mockSocialiteUser(id: 'apple.evil', email: 'evil@example.com'));
        $usersBefore = User::count();

        $this->withCookie('socialite_apple_nonce', Crypt::encryptString('n'))
            ->withCookie('socialite_apple_link', Crypt::encryptString('not-json'))
            ->post(route('auth.apple.callback'), ['code' => 'c'])
            ->assertRedirect(route('login'));

        $this->withCookie('socialite_apple_nonce', Crypt::encryptString('n'))
            ->withCookie('socialite_apple_link', $this->appleLinkCookie((string) $owner->id, 'n', time() - 5))
            ->post(route('auth.apple.callback'), ['code' => 'c'])
            ->assertRedirect(route('login'));

        $this->assertSame($usersBefore, User::count());
        $this->assertDatabaseCount('user_social_accounts', 0);
    }

    public function test_apple_link_redirect_sets_link_cookie_bound_to_user_and_nonce(): void
    {
        $this->useAppleConfig();
        $owner = $this->userWithTeam(['email' => 'owner@example.com', 'email_verified_at' => now()]);

        $response = $this->actingAs($owner)->get(route('auth.social.link', 'apple'));

        $response->assertRedirect();
        $cookies = collect($response->headers->getCookies())->keyBy(fn ($c) => $c->getName());
        $this->assertTrue($cookies->has('socialite_apple_nonce'));
        $this->assertTrue($cookies->has('socialite_apple_link'));

        $link = $cookies['socialite_apple_link'];
        $this->assertSame('none', $link->getSameSite());
        $this->assertTrue($link->isSecure());
        $this->assertTrue($link->isHttpOnly());

        // The browser holds the cookie encrypted twice (provider/controller layer + EncryptCookies).
        $payload = json_decode(Crypt::decryptString($this->browserCookieValue($link->getValue())), true);
        $this->assertSame((string) $owner->id, $payload['uid']);
        $this->assertSame(Crypt::decryptString($this->browserCookieValue($cookies['socialite_apple_nonce']->getValue())), $payload['nonce']);
        $this->assertGreaterThan(time(), $payload['exp']);
    }

    private function assertAppleCookiesCleared($response): void
    {
        $names = collect($response->headers->getCookies())
            ->filter(fn ($c) => $c->getExpiresTime() < time())
            ->map(fn ($c) => $c->getName())->all();
        $this->assertContains('socialite_apple_nonce', $names);
        $this->assertContains('socialite_apple_link', $names);
    }

    public function test_apple_callback_clears_nonce_and_link_cookies_on_success(): void
    {
        $this->mockAppleDriverFor($this->mockSocialiteUser(id: 'apple.ok', email: 'ok@example.com'));

        $this->assertAppleCookiesCleared($this->post(route('auth.apple.callback'), ['code' => 'c']));
    }

    public function test_apple_callback_clears_nonce_and_link_cookies_on_failure(): void
    {
        $driver = $this->mockDriver($this->mockSocialiteUser());
        $driver->shouldReceive('user')->andThrow(new \RuntimeException('boom'));
        Socialite::shouldReceive('driver')->with('apple')->andReturn($driver);

        $this->assertAppleCookiesCleared($this->post(route('auth.apple.callback'), ['code' => 'c']));
    }

    public static function appleTokenFailureMessages(): array
    {
        return [
            'signature' => ['Invalid JWT Signature'],
            'expired' => ["The token violates some mandatory constraints, details:\n- The token is expired"],
            'audience and nonce' => ["The token violates some mandatory constraints, details:\n- The token is not allowed to be used by this audience\n- The claim \"nonce\" does not have the expected value"],
        ];
    }

    #[DataProvider('appleTokenFailureMessages')]
    public function test_apple_token_validation_failures_are_logged_as_errors_with_message(string $message): void
    {
        $driver = $this->mockDriver($this->mockSocialiteUser());
        $driver->shouldReceive('user')->andThrow(new InvalidStateException($message));
        Socialite::shouldReceive('driver')->with('apple')->andReturn($driver);
        Log::spy();

        $this->post(route('auth.apple.callback'), ['code' => 'c'])->assertRedirect(route('login'));

        Log::shouldHaveReceived('error')->withArgs(
            fn ($msg, $ctx) => ($ctx['message'] ?? null) === $message,
        )->once();
    }

    public function test_apple_nonce_mismatch_is_logged_at_info_not_error(): void
    {
        $driver = $this->mockDriver($this->mockSocialiteUser());
        $driver->shouldReceive('user')->andThrow(new InvalidStateException(
            "The token violates some mandatory constraints, details:\n- The claim \"nonce\" does not have the expected value",
        ));
        Socialite::shouldReceive('driver')->with('apple')->andReturn($driver);
        Log::spy();

        $this->post(route('auth.apple.callback'), ['code' => 'c'])->assertRedirect(route('login'));

        Log::shouldNotHaveReceived('error');
        Log::shouldHaveReceived('info')->once();
    }

    public function test_apple_get_callback_is_not_served(): void
    {
        $this->get(route('auth.social.callback', 'apple'))->assertNotFound();
    }

    // ── Apple POST callback ───────────────────────────────────────────────────

    public function test_apple_callback_accepts_post_without_csrf(): void
    {
        $socialUser = $this->mockSocialiteUser(id: 'apple.uid.abc', email: 'apple@example.com');
        $driver = $this->mockDriver($socialUser);
        Socialite::shouldReceive('driver')->with('apple')->andReturn($driver);

        $response = $this->post(route('auth.apple.callback'));

        $response->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('user_social_accounts', ['provider' => 'apple', 'provider_user_id' => 'apple.uid.abc']);
    }
}
