<?php

namespace App\Domain\Shared\Actions;

use App\Domain\Shared\Models\TeamProviderCredential;
use App\Infrastructure\AI\Services\ProviderKeyVerifier;

class TestProviderCredentialAction
{
    public function __construct(
        private readonly ProviderKeyVerifier $verifier,
        private readonly MarkProviderCredentialRejectedAction $markRejected,
    ) {}

    /**
     * Re-check a saved provider key with one call to the provider and keep the
     * rejected mark in sync with the result.
     *
     * @return array{status: 'valid'|'invalid'|'unreachable', message: string}
     */
    public function execute(TeamProviderCredential $credential): array
    {
        // The column is cast to an array at runtime; the schema-derived type says string.
        /** @var array<string, mixed>|null $stored */
        $stored = $credential->getAttribute('credentials');
        $apiKey = $stored['api_key'] ?? null;

        if (! is_string($apiKey) || $apiKey === '') {
            return [
                'status' => ProviderKeyVerifier::STATUS_UNREACHABLE,
                'message' => 'No API key is stored for this provider.',
            ];
        }

        $result = $this->verifier->verify($credential->provider, $apiKey);

        if ($result['status'] === ProviderKeyVerifier::STATUS_VALID && $credential->rejected_at !== null) {
            // Query update so the encrypted credentials column is not rewritten.
            TeamProviderCredential::whereKey($credential->id)
                ->update(['rejected_at' => null, 'rejected_reason' => null]);
        } elseif ($result['status'] === ProviderKeyVerifier::STATUS_INVALID) {
            $this->markRejected->execute((string) $credential->id, $credential->provider);
        }

        return $result;
    }
}
