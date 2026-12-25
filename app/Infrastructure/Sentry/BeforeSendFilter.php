<?php

namespace App\Infrastructure\Sentry;

use App\Domain\Shared\Actions\MarkEmailUndeliverableAction;
use App\Domain\Shared\Exceptions\AiAccessUnavailableException;
use App\Infrastructure\AI\Exceptions\LocalAgentErrorResultException;
use App\Infrastructure\AI\Exceptions\LocalAgentModelUnavailableException;
use App\Infrastructure\AI\Exceptions\LocalAgentRateLimitException;
use App\Infrastructure\AI\Exceptions\PaidProviderBlockedException;
use App\Infrastructure\AI\Exceptions\ProviderKeyRejectedException;
use App\Mcp\ErrorClassifier;
use ErrorException;
use Illuminate\Database\QueryException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Predis\Connection\ConnectionException as PredisConnectionException;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Response\ServerException;
use Sentry\Event;
use Sentry\EventHint;
use Symfony\Component\Console\Exception\RuntimeException as SymfonyConsoleRuntimeException;

/**
 * Sentry before_send hook. Configured in config/sentry.php as an array
 * callable ([self::class, 'filter']) so the surrounding config can still be
 * cached by `php artisan config:cache` — a closure literal can't be
 * serialized (Closure::__set_state error).
 *
 * Runs at Sentry SDK level AFTER Laravel's reportable() callbacks. Returning
 * null drops the event before transport. This is the only hook where
 * message-pattern filters reliably win against Sentry\Laravel\Integration's
 * auto-capture path.
 *
 * Class-based filters (OAuthServerException, VpsLocalAgentException,
 * CommandNotFoundException) stay in bootstrap/app.php's dontReport() — those
 * are checked by Laravel BEFORE any reportable callback or before_send fires
 * and are slightly cheaper.
 */
final class BeforeSendFilter
{
    public static function filter(Event $event, ?EventHint $hint = null): ?Event
    {
        $kept = self::drop($event, $hint);

        return $kept === null ? null : SentryScrubber::beforeSend($kept, $hint);
    }

    private static function drop(Event $event, ?EventHint $hint): ?Event
    {
        if ($hint === null || $hint->exception === null) {
            return $event;
        }

        $e = $hint->exception;
        $msg = $e->getMessage();

        // AiAccessUnavailableException: BYOK team with no key / no platform
        // entitlement. It is in bootstrap/app.php's dontReport(), but Sentry's
        // queue integration auto-captures unhandled job exceptions on a path
        // that bypasses dontReport() — so it still floods Sentry from Horizon
        // workers (#938/#880/#881). before_send is the only hook that reliably
        // wins against that path. Expected backpressure, not a defect.
        if ($e instanceof AiAccessUnavailableException) {
            return null;
        }

        // Claude Code local agent reported an unavailable model or a reached
        // usage limit. LocalAgentGateway::assertNoAgentError() throws these; the
        // run already shows the error to the user and the gateway logs a
        // warning, but Sentry's queue integration captures them on a path that
        // skips dontReport(). Agent setup / usage problem, not a FleetQ defect.
        if ($e instanceof LocalAgentModelUnavailableException || $e instanceof LocalAgentRateLimitException) {
            return null;
        }

        // Same two cases recorded as the base class (older classification).
        // Patterns mirror LocalAgentOutputParser::detectError(); every other
        // agent error result (error_max_turns, error_during_execution, ...)
        // still reports. Matched on detail (Claude Code's own result text) only:
        // the message also embeds the user-chosen agent name.
        if ($e instanceof LocalAgentErrorResultException
            && preg_match('/issue with the selected model|usage limit reached|hit your limit/i', $e->detail) === 1) {
            return null;
        }

        // SQLSTATE[08006] — postgres connection_failure on container restart race.
        if ($e instanceof QueryException && str_contains($msg, 'SQLSTATE[08006]')) {
            return null;
        }

        // Malformed or empty IDs in URLs are client input, rendered as 404 by
        // bootstrap/app.php. Queue or console occurrences (no request context)
        // still report because they point at a code defect.
        if ($e instanceof QueryException
            && $event->getRequest() !== []
            && app(ErrorClassifier::class)->isMalformedUuidError($e)) {
            return null;
        }

        // Redis unreachable at CONNECT time — the same container-restart race as
        // 08006 above, for the other datastore (deploy --force-recreate, redis
        // recreate, DNS not yet resolving). Bursty, not chronic: the 100 most
        // recent events of #957 fell into three windows (2026-07-21, -07-22,
        // -08-03) with days of silence between, and 808 events since 2026-07-01
        // buried the rest of the fleetq project.
        //
        // Scoped to StreamInitException on purpose — Predis throws it only from
        // StreamFactory during stream init, so a read/write error on an already
        // established connection (a different defect class) still reports.
        // A SUSTAINED outage stays visible: HealthController pings Redis and
        // flips /api/v1/health to 503 `degraded`.
        if ($e instanceof StreamInitException) {
            return null;
        }

        // Redis restarted UNDER an already-open connection. The long-lived
        // Horizon master supervisor holds a socket across the restart; its next
        // read hits EOF and Predis throws ConnectionException "Stream is already
        // at the end" (#954). MasterSupervisor::loop() catches and reports it,
        // then reconnects on the next tick, so it self-heals.
        // Scoped to this exact message — other ConnectionExceptions (timeouts,
        // "Error while reading line") still report. A SUSTAINED outage stays
        // visible via HealthController's Redis ping.
        if ($e instanceof PredisConnectionException && str_contains($msg, 'Stream is already at the end')) {
            return null;
        }

        // Same restart race reaching the /metrics scrape — the prometheus client
        // wraps the Redis connect failure in its own storage exception, so the
        // class check above can't catch it. (#1082)
        if (str_contains($msg, "Can't connect to Redis server")) {
            return null;
        }

        // -LOADING Redis is loading the dataset in memory — the socket connects
        // fine but Redis rejects the command while it replays its RDB/AOF on
        // startup or after a failover. Same container-restart race as
        // StreamInitException above, just surfacing one step later (after
        // connect, on the first command). Predis wraps every server-side RESP
        // error reply in the same ServerException class, so this is scoped to
        // the LOADING error type specifically. A SUSTAINED outage stays
        // visible: HealthController pings Redis and flips /api/v1/health to
        // 503 `degraded`.
        if ($e instanceof ServerException && $e->getErrorType() === 'LOADING') {
            return null;
        }

        // The provider rejected the team's own (BYOK) key with a 401. A team key
        // setup problem: the key is marked rejected and the team's owners/admins
        // are alerted in-app and by email. Not a FleetQ defect.
        if ($e instanceof ProviderKeyRejectedException) {
            return null;
        }

        // The team allows only subscription and local models and the request had
        // none to use. Expected team configuration result, not a FleetQ defect.
        if ($e instanceof PaidProviderBlockedException) {
            return null;
        }

        // The mail server permanently rejected a recipient address (SMTP
        // 550/551/553, 5.1.x / user unknown). Notifications already flag the
        // user in TeamAwareMailChannel; this is the backstop for mailables sent
        // outside notifications (Mail::to). A bad address, not a FleetQ defect.
        // Temporary 4xx failures still report.
        if (MarkEmailUndeliverableAction::isPermanentRecipientRejection($e)) {
            return null;
        }

        // Anthropic auth_error / Prism 401 — FallbackAiGateway::isAuthError already
        // routes around it without recording a circuit-breaker failure.
        if (str_contains($msg, 'authentication_error') && str_contains($msg, 'x-api-key')) {
            return null;
        }

        // routes-v7.php TOCTOU during `php artisan route:cache` — deploy.sh retries
        // 3x; remaining noise is concurrent HTTP requests hitting the gap.
        if ($e instanceof ErrorException
            && str_contains($msg, 'routes-v7.php')
            && str_contains($msg, 'Failed to open stream')) {
            return null;
        }

        // Deprecated artisan flags from autonomous agents using stale knowledge.
        if ($e instanceof SymfonyConsoleRuntimeException
            && (str_contains($msg, 'option does not exist')
                || str_contains($msg, 'argument does not exist'))) {
            return null;
        }

        // RunSentryWatchdogJob max-attempts — known-slow batch background work.
        // Unstamped signals are re-picked up by the next scheduled tick.
        if ($e instanceof MaxAttemptsExceededException
            && str_contains($msg, 'RunSentryWatchdogJob')) {
            return null;
        }

        // "Cannot modify header information" only on direct-IP probes (host
        // is the raw VPS IP, not a domain) — security scanners.
        if ($e instanceof ErrorException && str_contains($msg, 'Cannot modify header information')) {
            $host = request()?->getHttpHost();
            if ($host === null || filter_var($host, FILTER_VALIDATE_IP) !== false) {
                return null;
            }
        }

        // Partner webhook delivered to a failing remote endpoint (non-2xx) on a
        // non-final attempt. DeliverPartnerWebhookJob rethrows to trigger the
        // queue backoff; the remote is failing, not FleetQ. Permanent failure
        // (attempts exhausted) is recorded via Log::warning, not this path.
        if (str_contains($msg, 'Webhook delivery failed')) {
            return null;
        }

        // No usable provider for a team mid-run (BYOK key removed / bridge
        // disconnected / budget exhausted after the experiment was created).
        // FallbackAiGateway has already exhausted the chain; the experiment is
        // paused/failed cleanly. Expected, not a FleetQ defect. (#840/#830)
        if (str_contains($msg, 'No available providers in fallback chain')) {
            return null;
        }

        // Upstream provider billing failure on a team's BYOK key (e.g.
        // "OpenRouter Insufficient Credits: This account never purchased
        // credits"). The provider rejected the call, not FleetQ — the team must
        // top up its own account. (#867)
        if (str_contains($msg, 'Insufficient Credits')
            || str_contains($msg, 'purchased credits')) {
            return null;
        }

        // Playbook step references an agent with no skills/tools — a team
        // configuration mistake surfaced in the experiment log/UI, not a code
        // defect. (#819/#821/#818/#820)
        if (str_contains($msg, 'Agent has no skills or tools assigned')) {
            return null;
        }

        // Corrupt/non-image upload — spatie medialibrary's queued conversion
        // can't decode it (imagecreatefromstring failed). The original upload
        // is unaffected; only the derived thumbnail is skipped. Bad user input,
        // not a FleetQ defect. (#815)
        if (str_contains($msg, 'Could not load image at path')) {
            return null;
        }

        // disposable-email weekly list refresh: the bundled fetcher uses
        // file_get_contents(https://) but prod sets allow_url_fopen=0 for
        // hardening. The package keeps serving its previously-stored list, so
        // this is a degraded-but-safe weekly warning, not a defect. (#825)
        if (str_contains($msg, 'allow_url_fopen=0')) {
            return null;
        }

        return $event;
    }
}
