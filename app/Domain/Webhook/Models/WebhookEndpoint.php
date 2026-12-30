<?php

namespace App\Domain\Webhook\Models;

use App\Domain\Shared\Traits\BelongsToTeam;
use App\Domain\Webhook\Enums\WebhookEvent;
use App\Infrastructure\Encryption\Casts\TeamEncryptedString;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class WebhookEndpoint extends Model
{
    use BelongsToTeam, HasUuids, SoftDeletes;

    protected $fillable = [
        'team_id',
        'name',
        'url',
        'secret',
        'events',
        'is_active',
        'headers',
        'retry_config',
        'last_triggered_at',
        'failure_count',
        'signature_header',
        'signature_format',
        'signature_algo',
        'last_delivery_status',
        'last_delivery_error',
        'last_delivery_at',
    ];

    protected function casts(): array
    {
        return [
            'events' => 'array',
            'headers' => 'array',
            'retry_config' => 'array',
            'is_active' => 'boolean',
            'secret' => TeamEncryptedString::class,
            'last_triggered_at' => 'datetime',
            'failure_count' => 'integer',
            'last_delivery_at' => 'datetime',
        ];
    }

    public function subscribesTo(string $event): bool
    {
        $events = $this->events ?? [];

        if (in_array($event, $events)) {
            return true;
        }

        // Opt-in events (the audit stream) are never matched by the wildcard.
        if (WebhookEvent::tryFrom($event)?->requiresExplicitSubscription() === true) {
            return false;
        }

        return in_array('*', $events);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function recordTriggered(): void
    {
        $this->update(['last_triggered_at' => now()]);
    }

    public function recordSuccess(): void
    {
        $this->update([
            'last_delivery_status' => 'succeeded',
            'last_delivery_at' => now(),
            'last_delivery_error' => null,
            'failure_count' => 0,
        ]);
    }

    public function recordFailure(?string $error = null): void
    {
        $this->increment('failure_count', 1, [
            'last_delivery_status' => 'failed',
            'last_delivery_at' => now(),
            'last_delivery_error' => $error,
        ]);
    }

    public function isFailing(): bool
    {
        return $this->getAttribute('last_delivery_status') === 'failed';
    }
}
