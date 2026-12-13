<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks out an IP for the rest of a one-minute window after too many requests
 * that carried a bearer token and were rejected with 401.
 *
 * Must run outside the auth middleware so it sees the rendered 401. Requests
 * without a bearer token are not touched, and valid tokens are never counted.
 * Once locked, every bearer-token request from the IP gets 429 (valid or not),
 * so the response does not reveal which guess was right.
 */
class ThrottleFailedTokenAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        if (empty($request->bearerToken())) {
            return $next($request);
        }

        $key = 'failed-token-auth:'.sha1((string) $request->ip());
        $max = max(1, (int) config('api.failed_token_limit_per_minute', 20));

        if (RateLimiter::tooManyAttempts($key, $max)) {
            return response()->json(
                ['message' => 'Too many failed authentication attempts. Try again later.'],
                429,
                ['Retry-After' => RateLimiter::availableIn($key)],
            );
        }

        $response = $next($request);

        if ($response->getStatusCode() === 401) {
            RateLimiter::hit($key, 60);

            if (RateLimiter::attempts($key) === $max) {
                Log::warning('api.failed_token_lockout', [
                    'ip' => $request->ip(),
                    'path' => $request->path(),
                ]);
            }
        }

        return $response;
    }
}
