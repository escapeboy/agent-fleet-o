<?php

namespace App\Infrastructure\AI\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Checks a BYOK API key with one authenticated GET to the provider before it is saved.
 *
 * The key is only ever sent in a header (never in the URL) and is never logged or returned.
 */
class ProviderKeyVerifier
{
    public const STATUS_VALID = 'valid';

    public const STATUS_INVALID = 'invalid';

    public const STATUS_UNREACHABLE = 'unreachable';

    private const TIMEOUT_SECONDS = 5;

    private const ENDPOINTS = [
        'openai' => 'https://api.openai.com/v1/models',
        'groq' => 'https://api.groq.com/openai/v1/models',
        'anthropic' => 'https://api.anthropic.com/v1/models',
        'google' => 'https://generativelanguage.googleapis.com/v1beta/models',
        // OpenRouter's /models list is public and accepts any key; /key needs a valid one.
        'openrouter' => 'https://openrouter.ai/api/v1/key',
    ];

    private const LABELS = [
        'openai' => 'OpenAI',
        'groq' => 'Groq',
        'anthropic' => 'Anthropic',
        'google' => 'Google',
        'openrouter' => 'OpenRouter',
    ];

    /**
     * @return array{status: 'valid'|'invalid'|'unreachable', message: string}
     */
    public function verify(string $provider, string $apiKey): array
    {
        $label = self::LABELS[$provider] ?? ucfirst($provider);
        $url = self::ENDPOINTS[$provider] ?? null;

        if ($url === null) {
            return $this->unreachable($label);
        }

        try {
            $response = $this->request($provider, $apiKey)->get($url);
        } catch (Throwable) {
            // ConnectionException (timeout, DNS, refused) and anything else: we could not check.
            return $this->unreachable($label);
        }

        $status = $response->status();

        if ($response->successful()) {
            return [
                'status' => self::STATUS_VALID,
                'message' => "{$label} accepted this key.",
            ];
        }

        $googleInvalid = $provider === 'google'
            && $status === 400
            && str_contains($response->body(), 'API_KEY_INVALID');

        if ($status === 401 || $status === 403 || $googleInvalid) {
            return [
                'status' => self::STATUS_INVALID,
                'message' => "{$label} rejected this key ({$status}). Check that it was copied in full and has not been revoked.",
            ];
        }

        return $this->unreachable($label);
    }

    private function request(string $provider, string $apiKey): PendingRequest
    {
        $request = Http::timeout(self::TIMEOUT_SECONDS)->acceptJson();

        return match ($provider) {
            'anthropic' => $request->withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
            ]),
            'google' => $request->withHeaders(['x-goog-api-key' => $apiKey]),
            default => $request->withToken($apiKey),
        };
    }

    /**
     * @return array{status: 'unreachable', message: string}
     */
    private function unreachable(string $label): array
    {
        return [
            'status' => self::STATUS_UNREACHABLE,
            'message' => "We could not reach {$label} to check this key.",
        ];
    }
}
