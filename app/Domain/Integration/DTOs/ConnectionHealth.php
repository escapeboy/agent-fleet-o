<?php

namespace App\Domain\Integration\DTOs;

use App\Domain\Integration\Enums\ConnectionHealthState;
use Carbon\CarbonInterface;

/**
 * Health of a connected account. Must never carry token values.
 */
final readonly class ConnectionHealth
{
    /**
     * @param  list<string>  $missingScopes
     */
    public function __construct(
        public ConnectionHealthState $state,
        public ?CarbonInterface $expiresAt = null,
        public array $missingScopes = [],
    ) {}

    /**
     * @return array{state: string, expires_at: string|null, missing_scopes: list<string>}
     */
    public function toArray(): array
    {
        return [
            'state' => $this->state->value,
            'expires_at' => $this->expiresAt?->toIso8601String(),
            'missing_scopes' => $this->missingScopes,
        ];
    }
}
