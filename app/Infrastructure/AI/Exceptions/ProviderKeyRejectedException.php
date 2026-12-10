<?php

namespace App\Infrastructure\AI\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The provider answered 401 for the team's own (BYOK) API key. The key is
 * marked rejected and the team's owners/admins are alerted; Sentry drops it.
 *
 * Extends RuntimeException so FallbackAiGateway keeps moving to the next
 * provider without counting a provider failure.
 */
class ProviderKeyRejectedException extends RuntimeException
{
    public function __construct(
        public readonly string $provider,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf(
                "Your team's %s API key was rejected by the provider (HTTP 401). Replace it in Team Settings › AI Provider Keys.",
                self::label($provider),
            ),
            0,
            $previous,
        );
    }

    public static function label(string $provider): string
    {
        return match ($provider) {
            'openai' => 'OpenAI',
            'anthropic' => 'Anthropic',
            'google' => 'Google',
            default => ucfirst($provider),
        };
    }
}
