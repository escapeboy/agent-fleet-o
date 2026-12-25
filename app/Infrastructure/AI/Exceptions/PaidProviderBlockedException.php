<?php

namespace App\Infrastructure\AI\Exceptions;

use RuntimeException;

/**
 * The team allows only subscription and local models, and the request had no
 * allowed provider left to try. A team setting, not a defect; Sentry drops it.
 */
class PaidProviderBlockedException extends RuntimeException
{
    /**
     * @param  list<string>  $providers
     */
    public function __construct(
        public readonly array $providers,
    ) {
        parent::__construct(sprintf(
            'Your team allows only subscription and local models, so these providers billed by API key were blocked: %s. Pick a local or Bridge model, or turn the setting off in Team Settings.',
            implode(', ', $providers),
        ));
    }
}
