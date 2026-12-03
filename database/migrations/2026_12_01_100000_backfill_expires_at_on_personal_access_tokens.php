<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Data-only: the global 30-day Sanctum cap (config sanctum.expiration) is gone
 * and each token's expires_at is now the only expiry. Tokens issued without an
 * expires_at get created_at + 30 days so they keep exactly the life they had
 * under the old cap instead of silently becoming permanent. No rows are deleted.
 */
return new class extends Migration
{
    private const LEGACY_TTL_DAYS = 30;

    public function up(): void
    {
        DB::table('personal_access_tokens')
            ->whereNull('expires_at')
            ->select(['id', 'created_at'])
            ->chunkById(500, function ($tokens): void {
                foreach ($tokens as $token) {
                    $base = $token->created_at !== null ? Carbon::parse($token->created_at) : now();

                    DB::table('personal_access_tokens')
                        ->where('id', $token->id)
                        ->whereNull('expires_at')
                        ->update(['expires_at' => $base->addDays(self::LEGACY_TTL_DAYS)]);
                }
            });
    }

    public function down(): void
    {
        // No-op: backfilled rows cannot be told apart from chosen expiries.
    }
};
