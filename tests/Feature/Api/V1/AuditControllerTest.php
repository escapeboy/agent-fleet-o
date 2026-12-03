<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Audit\Models\AuditEntry;
use Illuminate\Support\Facades\DB;

class AuditControllerTest extends ApiTestCase
{
    public function test_can_list_audit_entries(): void
    {
        $this->actingAsApiUser();

        AuditEntry::create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'event' => 'experiment.created',
            'properties' => ['name' => 'Test'],
            'created_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/audit');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.event', 'experiment.created');
    }

    public function test_can_filter_audit_by_event(): void
    {
        $this->actingAsApiUser();

        AuditEntry::create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'event' => 'experiment.created',
            'properties' => [],
            'created_at' => now(),
        ]);

        AuditEntry::create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'event' => 'approval.approved',
            'properties' => [],
            'created_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/audit?filter[event]=experiment.created');

        $response->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_audit_entries_expose_hash_chain_fields(): void
    {
        $this->actingAsApiUser();

        $entry = AuditEntry::create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'event' => 'experiment.created',
            'properties' => [],
            'created_at' => now(),
        ]);

        $entryHash = str_repeat('ab', 32);
        $prevHash = str_repeat('cd', 32);
        DB::table('audit_entries')->where('id', $entry->id)->update([
            'entry_hash' => $entryHash,
            'prev_hash' => $prevHash,
        ]);

        $this->getJson('/api/v1/audit')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.entry_hash', $entryHash)
            ->assertJsonPath('data.0.prev_hash', $prevHash);
    }

    public function test_unchained_audit_entries_expose_null_hashes(): void
    {
        $this->actingAsApiUser();

        AuditEntry::create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'event' => 'experiment.created',
            'properties' => [],
            'created_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/audit')->assertOk();

        $first = $response->json('data.0');
        $this->assertIsArray($first);
        $this->assertArrayHasKey('entry_hash', $first);
        $this->assertNull($first['entry_hash']);
        $this->assertArrayHasKey('prev_hash', $first);
        $this->assertNull($first['prev_hash']);
    }

    public function test_unauthenticated_cannot_list_audit(): void
    {
        $response = $this->getJson('/api/v1/audit');

        $response->assertStatus(401);
    }
}
