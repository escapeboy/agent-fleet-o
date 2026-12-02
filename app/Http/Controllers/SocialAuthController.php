<?php

namespace App\Http\Controllers;

use App\Domain\Shared\Services\SocialAccountService;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\Provider as SocialiteProvider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use SocialiteProviders\Apple\Provider as AppleProvider;
use Symfony\Component\HttpFoundation\Cookie;

class SocialAuthController extends Controller
{
    /** Set by SocialiteProviders\Apple\Provider::cookieNonce(). */
    private const APPLE_NONCE_COOKIE = 'socialite_apple_nonce';

    /** Carries the linking user's id through Apple's cross-site POST (Connect Apple flow). */
    private const APPLE_LINK_COOKIE = 'socialite_apple_link';

    private const APPLE_LINK_TTL = 600;

    public function __construct(private readonly SocialAccountService $socialAccountService) {}

    public function redirect(string $provider): RedirectResponse
    {
        $this->validateProvider($provider);

        return $this->driverFor($provider)->redirect();
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        $this->validateProvider($provider);

        // Apple only ever calls back with a cross-site POST (appleCallback).
        abort_if($provider === 'apple', 404);

        try {
            $socialUser = $this->driverFor($provider)->user();
        } catch (InvalidStateException $e) {
            return $this->invalidStateRedirect($provider, 'Authentication failed. Please try again.', $e);
        } catch (\Throwable $e) {
            // Pass the Throwable itself (not just the message) so Sentry captures
            // the class + stacktrace for grouping — the message-only form left
            // these undiagnosable (#826).
            Log::error('Social login callback failed', [
                'provider' => $provider,
                'exception' => $e,
            ]);

            return redirect()->route('login')
                ->withErrors(['social' => 'Authentication failed. Please try again.']);
        }

        return $this->processCallback($request, $provider, $socialUser);
    }

    /**
     * Apple uses response_mode=form_post — callback arrives as POST.
     * Route must bypass CSRF verification.
     *
     * The session cookie is Lax and is NOT sent on this cross-site POST, so
     * Auth::check() is always false here. A "Connect Apple" flow is identified
     * by the link cookie set in linkRedirect(); it never creates or logs in a user.
     * Both cookies are single-use: cleared on every outcome.
     */
    public function appleCallback(Request $request): RedirectResponse
    {
        return $this->clearAppleCookies($this->handleAppleCallback($request));
    }

    private function handleAppleCallback(Request $request): RedirectResponse
    {
        try {
            $linkUserId = $this->readAppleLinkUserId($request);
            $socialUser = $this->appleDriver()->user();
        } catch (InvalidStateException $e) {
            return $this->invalidStateRedirect('apple', 'Apple Sign In failed. Please try again.', $e);
        } catch (\Throwable $e) {
            // The Apple form_post POST path previously failed SILENTLY (no log at
            // all), so real Apple Sign In failures were invisible in Sentry and
            // the file log. Capture the exception so the cause is diagnosable.
            Log::error('Apple Sign In callback failed', [
                'exception' => $e,
            ]);

            return redirect()->route('login')
                ->withErrors(['social' => 'Apple Sign In failed. Please try again.']);
        }

        if ($linkUserId !== null) {
            return $this->linkAppleAccount($linkUserId, $socialUser);
        }

        return $this->processCallback($request, 'apple', $socialUser);
    }

    public function linkRedirect(string $provider): RedirectResponse
    {
        $this->validateProvider($provider);

        $response = $this->driverFor($provider)->redirect();

        if ($provider === 'apple') {
            // Bind the linking user to the nonce the provider just put in its cookie.
            $nonceCookie = collect($response->headers->getCookies())
                ->first(fn (Cookie $c) => $c->getName() === self::APPLE_NONCE_COOKIE);

            abort_if($nonceCookie === null, 500, 'Apple nonce cookie was not issued.');

            $response->headers->setCookie(
                Cookie::create(self::APPLE_LINK_COOKIE)
                    ->withValue(Crypt::encryptString((string) json_encode([
                        'uid' => (string) Auth::id(),
                        'nonce' => Crypt::decryptString($nonceCookie->getValue()),
                        'exp' => time() + self::APPLE_LINK_TTL,
                    ])))
                    ->withExpires(time() + self::APPLE_LINK_TTL)
                    ->withSecure(true)
                    ->withHttpOnly(true)
                    ->withSameSite('none'),
            );
        }

        return $response;
    }

    public function unlink(string $provider): RedirectResponse
    {
        $this->validateProvider($provider);

        $success = $this->socialAccountService->unlink(Auth::user(), $provider);

        if (! $success) {
            return redirect()->route('team.settings')
                ->withErrors(['social' => 'Cannot disconnect your only login method. Set a password first.']);
        }

        return redirect()->route('team.settings')
            ->with('status', ucfirst($provider).' account disconnected.');
    }

    public function storeEmail(Request $request): RedirectResponse
    {
        $request->validate(['email' => ['required', 'email', 'max:255']]);

        // Guard: email already registered — do not auto-link without verification.
        // The email here is user-supplied and unverified (the provider returned none).
        // Linking to an existing account without ownership proof would allow account takeover.
        if (User::where('email', $request->input('email'))->exists()) {
            return back()->withErrors(['email' => 'An account with this email already exists. Please log in and connect your social account from Settings.']);
        }

        $user = $this->socialAccountService->completePendingRegistration($request->input('email'));

        if (! $user) {
            return redirect()->route('login')
                ->withErrors(['social' => 'Session expired. Please try again.']);
        }

        // Regenerate session to prevent session fixation after privilege change.
        $request->session()->regenerate();
        Auth::login($user, remember: true);

        return redirect()->intended(route('dashboard'));
    }

    private function processCallback(Request $request, string $provider, \Laravel\Socialite\Contracts\User $socialUser): RedirectResponse
    {
        $result = $this->socialAccountService->handleCallback($provider, $socialUser);

        if ($result['redirect']) {
            return redirect($result['redirect']);
        }

        if ($result['user']) {
            // Regenerate session to prevent session fixation after privilege change.
            $request->session()->regenerate();
            Auth::login($result['user'], remember: true);

            return redirect()->intended(route('dashboard'));
        }

        return redirect()->route('login')
            ->withErrors(['social' => 'Something went wrong. Please try again.']);
    }

    /**
     * Apple posts the callback cross-site (response_mode=form_post), and the
     * SameSite=Lax session cookie is not sent on a cross-site POST, so the
     * session-backed state/nonce check rejected every Apple login. The stateless
     * flow keeps CSRF protection without the session: the provider puts a random
     * nonce in an encrypted SameSite=None cookie at redirect time and, on the
     * callback, requires the same nonce inside Apple's signed identity token.
     * A callback from a browser that did not start the login has no cookie and
     * is rejected. Session cookies stay Lax.
     */
    private function appleDriver(): SocialiteProvider
    {
        /** @var AppleProvider $driver */
        $driver = Socialite::driver('apple');

        return $driver->stateless()->cookieNonce();
    }

    private function driverFor(string $provider): SocialiteProvider
    {
        if ($provider === 'apple') {
            return $this->appleDriver();
        }

        $driver = Socialite::driver($provider);

        // Enable PKCE for providers that support it (X has it on by default)
        if (in_array($provider, config('social.pkce_providers', []), true)) {
            $driver->enablePKCE();
        }

        return $driver;
    }

    /**
     * Only a missing or mismatched nonce is an expected, user-caused failure
     * (back button, expired login, replay from another browser): send the user
     * back to the login page and log at info. The Apple provider throws
     * InvalidStateException for EVERY token validation failure (signature, kid,
     * aud, iss, exp), so anything else is a possible misconfiguration or attack
     * and is logged as an error with its message.
     */
    private function invalidStateRedirect(string $provider, string $message, InvalidStateException $e): RedirectResponse
    {
        if ($this->isNonceFailure($e)) {
            Log::info('Social login callback rejected: missing or mismatched nonce/state', [
                'provider' => $provider,
            ]);
        } else {
            Log::error('Social login callback rejected: token validation failed', [
                'provider' => $provider,
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
        }

        return redirect()->route('login')
            ->withErrors(['social' => $message]);
    }

    /**
     * Empty message: no state / no nonce cookie. Otherwise the JWT validator
     * listed violations, and it is a nonce failure only if every one of them is
     * about the nonce claim.
     */
    private function isNonceFailure(InvalidStateException $e): bool
    {
        $message = trim($e->getMessage());

        if ($message === '') {
            return true;
        }

        $violations = array_values(array_filter(
            array_map('trim', explode("\n", $message)),
            fn (string $line) => $line !== '' && ! str_starts_with($line, 'The token violates some mandatory constraints'),
        ));

        if ($violations === []) {
            return false;
        }

        foreach ($violations as $line) {
            if (! str_contains($line, 'claim "nonce"')) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return string|null the user id from a valid link cookie, null when this is a plain login
     *
     * @throws InvalidStateException when a link cookie is present but forged, expired,
     *                               not bound to this browser's nonce, or the user is gone
     */
    private function readAppleLinkUserId(Request $request): ?string
    {
        $raw = $request->cookies->get(self::APPLE_LINK_COOKIE);

        if ($raw === null) {
            return null;
        }

        try {
            $payload = json_decode(Crypt::decryptString((string) $raw), true);
            $nonce = Crypt::decryptString((string) $request->cookies->get(self::APPLE_NONCE_COOKIE));
        } catch (\Throwable) {
            throw new InvalidStateException;
        }

        if (! is_array($payload)
            || ! isset($payload['uid'], $payload['nonce'], $payload['exp'])
            || ! hash_equals((string) $payload['nonce'], $nonce)
            || (int) $payload['exp'] < time()
            || ! User::whereKey($payload['uid'])->exists()) {
            throw new InvalidStateException;
        }

        // A session that IS present must belong to the same user.
        if (Auth::check() && (string) Auth::id() !== (string) $payload['uid']) {
            throw new InvalidStateException;
        }

        return (string) $payload['uid'];
    }

    /** Attach the Apple account to the user who started the flow. Never creates a user or a session. */
    private function linkAppleAccount(string $userId, \Laravel\Socialite\Contracts\User $socialUser): RedirectResponse
    {
        $user = User::findOrFail($userId);

        if (! $this->socialAccountService->linkToUser($user, 'apple', $socialUser)) {
            return redirect()->route('team.settings')
                ->withErrors(['social' => 'This Apple account is already connected to another user.']);
        }

        return redirect()->route('team.settings')->with('status', 'Apple account connected.');
    }

    private function clearAppleCookies(RedirectResponse $response): RedirectResponse
    {
        foreach ([self::APPLE_NONCE_COOKIE, self::APPLE_LINK_COOKIE] as $name) {
            $response->withCookie(
                Cookie::create($name)
                    ->withValue('')
                    ->withExpires(1)
                    ->withSecure(true)
                    ->withHttpOnly(true)
                    ->withSameSite('none'),
            );
        }

        return $response;
    }

    private function validateProvider(string $provider): void
    {
        if (! in_array($provider, config('social.providers', []), true)) {
            abort(404);
        }
    }
}
