<?php

namespace App\Domain\Webhook\Services;

use App\Domain\Webhook\Models\WebhookEndpoint;

class WebhookSignatureBuilder
{
    /**
     * Build the FleetQ-format signature header for the outbound webhook.
     *
     * Default: `X-Fleetq-Signature: sha256=<hex>` over the encoded body that is
     * sent on the wire. Configurable per-endpoint via
     * signature_header / signature_format / signature_algo.
     *
     * @return array{0: string, 1: string}|null
     */
    public function build(WebhookEndpoint $endpoint, string $body, string $secret): ?array
    {
        if ($secret === '') {
            return null;
        }

        // Strip CR/LF to defend against tenant-supplied header injection.
        $headerName = str_replace(["\r", "\n"], '', $endpoint->signature_header ?: 'X-Fleetq-Signature');
        $format = str_replace(["\r", "\n"], '', $endpoint->signature_format ?: 'sha256={hex}');
        $algo = $endpoint->signature_algo ?: 'sha256';

        if ($headerName === '' || ! in_array($algo, hash_hmac_algos(), true)) {
            return null;
        }

        $hex = hash_hmac($algo, $body, $secret);
        $value = str_replace('{hex}', $hex, $format);

        return [$headerName, $value];
    }
}
