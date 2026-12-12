<?php

use App\Domain\Budget\Exceptions\InsufficientBudgetException;
use App\Http\Middleware\AgentDiscoveryLinks;
use App\Http\Middleware\ApplyTenantTracer;
use App\Http\Middleware\BypassAuth;
use App\Http\Middleware\EnsureTermsAccepted;
use App\Http\Middleware\NegotiateMarkdown;
use App\Http\Middleware\ResolveWebsiteByDomain;
use App\Http\Middleware\RestrictSentryFixTokens;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SentryContextWebMiddleware;
use App\Http\Middleware\SetCurrentTeam;
use App\Http\Middleware\SetPostgresRlsContext;
use App\Http\Middleware\ThrottleFailedTokenAuth;
use App\Infrastructure\AI\Exceptions\BridgeNotConnectedException;
use App\Infrastructure\AI\Exceptions\VpsLocalAgentException;
use App\Mcp\ErrorClassifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Http\Middleware\CheckToken;
use Laravel\Passport\Http\Middleware\CheckTokenForAnyScope;
use League\OAuth2\Server\Exception\OAuthServerException;
use Sentry\Laravel\Integration;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function () {
            Route::prefix('api/v1')
                ->middleware('api')
                ->name('api.v1.')
                ->group(base_path('routes/api_v1.php'));

            Route::prefix('api')
                ->middleware('api')
                ->group(base_path('routes/chatbot.php'));

            Route::prefix('v1')
                ->middleware('api')
                ->name('v1.')
                ->group(base_path('routes/openai.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // NOT '*': Laravel reads that as "trust only the calling IP", so the rightmost
        // proxy in X-Forwarded-For is reported as the client and every visitor collapses
        // onto one address. Trust the private ranges the request actually traverses.
        $middleware->trustProxies(at: [
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
            '127.0.0.1/32',
        ]);
        // Apple Sign In uses response_mode=form_post → a cross-site POST with no
        // CSRF token. Exempt it via the framework's public API (not a route-level
        // withoutMiddleware on a hardcoded CSRF class name, which silently broke
        // when Laravel renamed the middleware to PreventRequestForgery → 419).
        $middleware->validateCsrfTokens(except: ['auth/apple/callback']);
        $middleware->append(SecurityHeaders::class);
        $middleware->prepend(ResolveWebsiteByDomain::class);
        $middleware->prependToGroup('web', NegotiateMarkdown::class);
        $middleware->appendToGroup('web', AgentDiscoveryLinks::class);
        $middleware->appendToGroup('web', BypassAuth::class);
        $middleware->appendToGroup('web', SetCurrentTeam::class);
        $middleware->appendToGroup('web', EnsureTermsAccepted::class);
        $middleware->appendToGroup('web', SetPostgresRlsContext::class);
        $middleware->appendToGroup('web', ApplyTenantTracer::class);
        $middleware->appendToGroup('web', SentryContextWebMiddleware::class);
        $middleware->appendToGroup('api', ApplyTenantTracer::class);
        $middleware->appendToGroup('api', SentryContextWebMiddleware::class);
        $middleware->appendToGroup('api', RestrictSentryFixTokens::class);
        $middleware->statefulApi();
        // Keep the failed-token limiter outside auth: the priority sort would otherwise
        // move Authenticate ahead of it (SubstituteBindings in the api group drags it up),
        // and the limiter would never see the 401.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, ThrottleFailedTokenAuth::class);
        $middleware->alias([
            'scope' => CheckToken::class,
            'scopes' => CheckTokenForAnyScope::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Integration::handles($exceptions);

        // ── Sentry noise filters (mirror parent bootstrap) ─────────────────
        // OAuthServerException: legit 401 to unauthenticated MCP probers.
        // VpsLocalAgentException::concurrencyCapReached: business-as-usual
        // throttling — FallbackAiGateway routes to the next provider.
        // BridgeNotConnectedException: a missing bridge is a user setup state, not a defect.
        $exceptions->dontReport([
            OAuthServerException::class,
            VpsLocalAgentException::class,
            BridgeNotConnectedException::class,
            CommandNotFoundException::class,
        ]);

        // NOTE: message-pattern filters live in config/sentry.php's before_send
        // because reportable() callbacks register AFTER Sentry's
        // Integration::handles() — by the time they return false, Sentry has
        // already captured. before_send is the only hook where pattern
        // filters reliably win.

        // Force JSON responses for all API routes
        $exceptions->shouldRenderJsonWhen(function (Request $request, Throwable $e) {
            return $request->is('api/*') || $request->is('v1/*') || $request->expectsJson();
        });

        // A malformed or empty UUID reaching Postgres (22P02 "type uuid") is client
        // input, not a server fault: answer 404 instead of 500. Registered before
        // the generic envelope so that callback (or the framework's 404 page for
        // web requests) renders the re-thrown NotFoundHttpException.
        $exceptions->render(function (QueryException $e, Request $request) {
            if (! app(ErrorClassifier::class)->isMalformedUuidError($e)) {
                return null;
            }

            return app(ExceptionHandler::class)->render(
                $request,
                new NotFoundHttpException('The requested resource was not found.', $e),
            );
        });

        // Consistent error envelope for API responses
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*') && ! $request->is('v1/*') && ! $request->expectsJson()) {
                return null;
            }

            $status = match (true) {
                $e instanceof ValidationException => 422,
                $e instanceof AuthenticationException => 401,
                $e instanceof OAuthServerException => $e->getHttpStatusCode(),
                $e instanceof AuthorizationException => 403,
                $e instanceof ModelNotFoundException => 404,
                $e instanceof NotFoundHttpException => 404,
                $e instanceof MethodNotAllowedHttpException => 405,
                $e instanceof TooManyRequestsHttpException => 429,
                $e instanceof InsufficientBudgetException => 402,
                $e instanceof HttpExceptionInterface => $e->getStatusCode(),
                default => 500,
            };

            $response = [
                'message' => $status === 500 && ! app()->hasDebugModeEnabled()
                    ? 'An unexpected error occurred.'
                    : $e->getMessage(),
                'error' => match ($status) {
                    401 => 'unauthenticated',
                    402 => 'insufficient_budget',
                    403 => 'forbidden',
                    404 => 'not_found',
                    405 => 'method_not_allowed',
                    422 => 'validation_error',
                    429 => 'too_many_requests',
                    500 => 'server_error',
                    default => 'error',
                },
            ];

            if ($e instanceof ValidationException) {
                $response['errors'] = $e->errors();
            }

            // Keep the exception's own headers (e.g. Retry-After / X-RateLimit-* on 429).
            return response()->json($response, $status, $e instanceof HttpExceptionInterface ? $e->getHeaders() : []);
        });
    })->create();

// Flush Sentry structured logs buffer on request/job termination.
// Gated on enable_logs so it is a no-op until the feature is explicitly enabled.
$app->terminating(function () use ($app): void {
    if ($app->make('config')->get('sentry.enable_logs') && function_exists('\Sentry\logger')) {
        \Sentry\logger()->flush();
    }
});

return $app;
