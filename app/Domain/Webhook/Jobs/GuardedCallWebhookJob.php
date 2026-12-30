<?php

namespace App\Domain\Webhook\Jobs;

use App\Domain\Shared\Services\SsrfGuard;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Illuminate\Support\Facades\Log;
use Spatie\WebhookServer\CallWebhookJob;

/**
 * Re-checks the URL before every delivery attempt and does not follow redirects.
 */
class GuardedCallWebhookJob extends CallWebhookJob
{
    protected function getClient(): ClientInterface
    {
        try {
            app(SsrfGuard::class)->assertPublicUrl((string) $this->webhookUrl);
        } catch (\Throwable $e) {
            Log::warning('Webhook delivery refused by SSRF guard', [
                'host' => parse_url((string) $this->webhookUrl, PHP_URL_HOST),
                'uuid' => $this->uuid,
            ]);

            throw $e;
        }

        return app(Client::class, ['config' => ['allow_redirects' => false]]);
    }
}
