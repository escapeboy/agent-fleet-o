<?php

namespace App\Domain\Webhook\Actions;

use App\Domain\Shared\Services\SsrfGuard;
use App\Domain\Webhook\DTOs\WebhookTestResult;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Domain\Webhook\Services\WebhookSignatureBuilder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Sends one `webhook.test` event to an endpoint and reports the HTTP status.
 *
 * A test never touches the endpoint's delivery counters, and it also works for
 * an inactive endpoint.
 */
class SendTestWebhookAction
{
    private const MAX_ATTEMPTS = 10;

    private const DECAY_SECONDS = 60;

    public function __construct(
        private readonly SsrfGuard $ssrfGuard,
        private readonly WebhookSignatureBuilder $signatureBuilder,
    ) {}

    public function execute(WebhookEndpoint $endpoint): WebhookTestResult
    {
        // Per team, so more endpoints do not raise the limit.
        $key = 'webhook-test:'.$endpoint->team_id;

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $retryAfter = max(1, RateLimiter::availableIn($key));

            return new WebhookTestResult(false, null, null, "Too many test events. Try again in {$retryAfter} seconds.", $retryAfter);
        }

        RateLimiter::hit($key, self::DECAY_SECONDS);

        try {
            $this->ssrfGuard->assertPublicUrl($endpoint->url);
        } catch (\Throwable $e) {
            return $this->failure($endpoint, $e, 'The webhook URL address is not allowed or could not be resolved.');
        }

        try {
            return $this->send($endpoint);
        } catch (ConnectionException $e) {
            return $this->failure($endpoint, $e, 'Could not connect to the webhook URL, or the request timed out.');
        } catch (\Throwable $e) {
            return $this->failure($endpoint, $e, 'The test event could not be sent.');
        }
    }

    private function send(WebhookEndpoint $endpoint): WebhookTestResult
    {
        $body = json_encode([
            'event' => 'webhook.test',
            'timestamp' => now()->toIso8601String(),
            'data' => [
                'test' => true,
                'endpoint_id' => $endpoint->id,
                'message' => 'This is a test event.',
            ],
        ], JSON_THROW_ON_ERROR);

        $secret = $endpoint->secret ?? '';

        /** @var array<string, string> $headers */
        $headers = $endpoint->headers ?? [];

        $signatureHeader = $this->signatureBuilder->build($endpoint, $body, $secret);
        if ($signatureHeader !== null) {
            [$name, $value] = $signatureHeader;
            $headers[$name] = $value;
        }

        // Real deliveries also carry the legacy signature header.
        if ($secret !== '') {
            $headers[(string) config('webhook-server.signature_header_name', 'Signature')] = hash_hmac('sha256', $body, $secret);
        }

        // withBody() sets Content-Type itself, so a custom one goes in as the body type.
        $contentType = 'application/json';
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, 'Content-Type') === 0) {
                $contentType = $value;
                unset($headers[$name]);
            }
        }

        $startedAt = hrtime(true);

        $response = Http::connectTimeout(5)
            ->timeout(10)
            ->withoutRedirecting()
            ->withHeaders($headers)
            ->withBody($body, $contentType)
            ->post($endpoint->url);

        $durationMs = (int) ((hrtime(true) - $startedAt) / 1_000_000);
        $status = $response->status();

        $message = match (true) {
            $response->successful() => 'The endpoint accepted the test event.',
            $response->redirect() => 'The endpoint redirects. Configure the final URL instead.',
            default => 'The endpoint did not accept the test event.',
        };

        return new WebhookTestResult($response->successful(), $status, $durationMs, $message);
    }

    private function failure(WebhookEndpoint $endpoint, \Throwable $e, string $message): WebhookTestResult
    {
        // Class only: exception text can contain a URL with a token.
        Log::warning('Webhook test failed', [
            'endpoint_id' => $endpoint->id,
            'exception' => $e::class,
        ]);

        return new WebhookTestResult(false, null, null, $message);
    }
}
