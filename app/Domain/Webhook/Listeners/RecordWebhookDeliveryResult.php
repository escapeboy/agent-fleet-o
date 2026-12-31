<?php

namespace App\Domain\Webhook\Listeners;

use App\Domain\Shared\Scopes\TeamScope;
use App\Domain\Webhook\Models\WebhookEndpoint;
use Spatie\WebhookServer\Events\FinalWebhookCallFailedEvent;
use Spatie\WebhookServer\Events\WebhookCallSucceededEvent;

/**
 * Records the result of a delivery on its endpoint once the queued job is done.
 * Errors are reported and swallowed: bookkeeping must not fail or retry a
 * delivery that already happened.
 */
class RecordWebhookDeliveryResult
{
    public function handleSucceeded(WebhookCallSucceededEvent $event): void
    {
        try {
            $this->endpoint($event->meta)?->recordSuccess();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function handleFailed(FinalWebhookCallFailedEvent $event): void
    {
        try {
            $this->endpoint($event->meta)?->recordFailure($this->errorText($event));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * The queue worker has no user, so TeamScope is left out. Soft-deleted
     * endpoints stay excluded.
     *
     * @param  array<array-key, mixed>  $meta
     */
    private function endpoint(array $meta): ?WebhookEndpoint
    {
        $id = $meta['webhook_endpoint_id'] ?? null;

        if (! is_string($id)) {
            return null;
        }

        return WebhookEndpoint::withoutGlobalScope(TeamScope::class)->find($id);
    }

    /**
     * Never includes the response body, which can hold private data, or a URL,
     * which can hold a token.
     */
    private function errorText(FinalWebhookCallFailedEvent $event): string
    {
        if ($event->response !== null) {
            return trim('HTTP '.$event->response->getStatusCode().' '.$event->response->getReasonPhrase());
        }

        $message = str_replace($event->webhookUrl, '', (string) $event->errorMessage);
        $message = trim((string) preg_replace('~[a-z][a-z0-9+.\-]*://\S+~i', '', $message));

        return $message === '' ? 'Delivery failed' : mb_substr($message, 0, 500);
    }
}
