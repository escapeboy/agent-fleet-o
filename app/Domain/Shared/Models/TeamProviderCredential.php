<?php

namespace App\Domain\Shared\Models;

use App\Infrastructure\Encryption\Casts\TeamEncryptedArray;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeamProviderCredential extends Model
{
    use HasUuids;

    protected $fillable = [
        'team_id',
        'provider',
        'name',
        'credentials',
        'is_active',
        'rejected_at',
        'rejected_reason',
    ];

    protected function casts(): array
    {
        return [
            'credentials' => TeamEncryptedArray::class,
            'is_active' => 'boolean',
            'rejected_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // A new key replaces the one the provider rejected: clear the mark on
        // every save path (Team Settings, API, MCP and assistant BYOK tools).
        static::saving(function (self $credential) {
            if ($credential->isDirty('credentials') && ! $credential->isDirty('rejected_at')) {
                $credential->rejected_at = null;
                $credential->rejected_reason = null;
            }
        });
    }

    public function isRejected(): bool
    {
        return $this->rejected_at !== null;
    }

    protected $hidden = [
        'credentials',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Scope to only custom AI endpoints (provider='custom_endpoint').
     */
    public function scopeCustomEndpoints($query)
    {
        return $query->where('provider', 'custom_endpoint');
    }

    /**
     * Get masked API key for display (last 4 characters).
     */
    public function getMaskedApiKeyAttribute(): ?string
    {
        $key = $this->credentials['api_key'] ?? null;

        if (! $key || strlen($key) < 5) {
            return $key ? '****' : null;
        }

        return str_repeat('*', strlen($key) - 4).substr($key, -4);
    }
}
