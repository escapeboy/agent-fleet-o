<?php

namespace App\Domain\Webhook\Rules;

use App\Domain\Shared\Services\SsrfGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses private and internal webhook URLs while the SSRF guard is on.
 */
class PublicWebhookUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            app(SsrfGuard::class)->assertPublicUrl((string) $value);
        } catch (\Throwable) {
            // One fixed message: resolved addresses must not reach the caller.
            $fail('The webhook URL must resolve to a public address.');
        }
    }
}
