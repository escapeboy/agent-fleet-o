<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BackfillPersonalAccessTokenExpiryMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function insertToken(User $user, string $name, ?Carbon $createdAt, ?Carbon $expiresAt): int
    {
        return (int) DB::table('personal_access_tokens')->insertGetId([
            'tokenable_type' => $user->getMorphClass(),
            'tokenable_id' => $user->getKey(),
            'name' => $name,
            'token' => hash('sha256', $name),
            'abilities' => json_encode(['*']),
            'expires_at' => $expiresAt,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    public function test_backfills_missing_expiry_from_created_at(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00'));
        $user = User::factory()->create();

        $recentCreated = now()->subDays(10);
        $oldCreated = now()->subDays(40);
        $chosenExpiry = now()->addDays(365);

        $recent = $this->insertToken($user, 'recent', $recentCreated, null);
        $old = $this->insertToken($user, 'old', $oldCreated, null);
        $chosen = $this->insertToken($user, 'chosen', now()->subDays(5), $chosenExpiry);

        $migration = require base_path('database/migrations/2026_12_01_100000_backfill_expires_at_on_personal_access_tokens.php');
        $migration->up();

        $expiry = fn (int $id) => Carbon::parse(DB::table('personal_access_tokens')->where('id', $id)->value('expires_at'));

        $this->assertSame($recentCreated->copy()->addDays(30)->getTimestamp(), $expiry($recent)->getTimestamp());
        $this->assertSame($oldCreated->copy()->addDays(30)->getTimestamp(), $expiry($old)->getTimestamp());
        $this->assertTrue($expiry($old)->isPast());
        $this->assertSame($chosenExpiry->getTimestamp(), $expiry($chosen)->getTimestamp());
        $this->assertSame(3, DB::table('personal_access_tokens')->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->whereNull('expires_at')->count());

        Carbon::setTestNow();
    }
}
