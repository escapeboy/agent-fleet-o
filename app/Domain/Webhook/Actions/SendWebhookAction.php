<?php

namespace App\Domain\Webhook\Actions;

use App\Domain\Webhook\Jobs\GuardedCallWebhookJob;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Domain\Webhook\Services\WebhookSignatureBuilder;
use Illuminate\Support\Facades\Log;
use Spatie\WebhookServer\WebhookCall;

class SendWebhookAction
{
    public function __construct(private readonly WebhookSignatureBuilder $signatureBuilder) {}

    public function execute(string $event, array $data, ?string $teamId = null): int
    {
        $query = WebhookEndpoint::active();

        if ($teamId) {
            $query->withoutGlobalScopes()->where('team_id', $teamId);
        }

        $endpoints = $query->get();
        $dispatched = 0;

        foreach ($endpoints as $endpoint) {
            if (! $endpoint->subscribesTo($event)) {
                continue;
            }

            $this->dispatch($endpoint, $event, $data);
            $dispatched++;
        }

        return $dispatched;
    }

    private function dispatch(WebhookEndpoint $endpoint, string $event, array $data): void
    {
        $payload = [
            'event' => $event,
            'timestamp' => now()->toIso8601String(),
            'data' => $data,
        ];

        try {
            /** @var array $retryConfig */
            $retryConfig = $endpoint->retry_config;
            $secret = $endpoint->secret ?? '';

            $call = $this->newWebhookCall()
                ->url($endpoint->url)
                ->payload($payload)
                ->meta(['webhook_endpoint_id' => $endpoint->id])
                ->maximumTries($retryConfig['max_retries'] ?? 3);

            // Spatie's useSecret() throws if the secret is empty; only attach
            // its built-in `Signature` header when we actually have a secret.
            // Without a secret we must opt out of signing entirely.
            if ($secret !== '') {
                $call->useSecret($secret);
            } else {
                $call->doNotSign();
            }

            // Merge static headers + FleetQ-format signature header.
            // Spatie's default `Signature` header is still added by useSecret()
            // above for backward compat; the FleetQ-format header below is
            // what partner verifiers (e.g. fleetq-finance) expect.
            /** @var array<string, string> $headers */
            $headers = $endpoint->headers ?? [];

            // json_encode($payload) matches the wire body that Spatie sends.
            $body = json_encode($payload);
            $signatureHeader = $body === false ? null : $this->signatureBuilder->build($endpoint, $body, $secret);
            if ($signatureHeader !== null) {
                [$name, $value] = $signatureHeader;
                $headers[$name] = $value;
            }

            if (! empty($headers)) {
                $call->withHeaders($headers);
            }

            // Before dispatch(): the delivery result is recorded by
            // RecordWebhookDeliveryResult, which a sync queue runs inline.
            $endpoint->recordTriggered();

            $call->dispatch();

            Log::info('Webhook dispatched', [
                'endpoint_id' => $endpoint->id,
                'event' => $event,
                'url' => $endpoint->url,
            ]);
        } catch (\Throwable $e) {
            $endpoint->recordTriggered();
            $endpoint->recordFailure('Could not queue the delivery');

            Log::error('Webhook dispatch failed', [
                'endpoint_id' => $endpoint->id,
                'event' => $event,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * With the SSRF guard on, use the job that re-checks the URL on every
     * attempt. The job class is swapped only around create(), because
     * useJob() afterwards would drop the defaults create() has set.
     */
    private function newWebhookCall(): WebhookCall
    {
        if (! config('services.ssrf.validate_host', false)) {
            return WebhookCall::create();
        }

        $original = config('webhook-server.webhook_job');
        config(['webhook-server.webhook_job' => GuardedCallWebhookJob::class]);

        try {
            return WebhookCall::create();
        } finally {
            config(['webhook-server.webhook_job' => $original]);
        }
    }
}
