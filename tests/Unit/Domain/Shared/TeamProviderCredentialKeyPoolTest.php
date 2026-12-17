<?php

namespace Tests\Unit\Domain\Shared;

use App\Domain\Shared\Models\TeamProviderCredential;
use PHPUnit\Framework\TestCase;

class TeamProviderCredentialKeyPoolTest extends TestCase
{
    private function credential(array $credentials): TeamProviderCredential
    {
        $credential = new TeamProviderCredential;
        $credential->setRawAttributes(['credentials' => json_encode($credentials)]);
        $credential->mergeCasts(['credentials' => 'array']);

        return $credential;
    }

    public function test_pool_lists_main_key_then_backups_without_duplicates_or_empties(): void
    {
        $credential = $this->credential([
            'api_key' => 'k-main',
            'backup_api_keys' => ['k-one', '', 'k-main', 'k-two', 'k-one', 5],
        ]);

        $this->assertSame(['k-main', 'k-one', 'k-two'], $credential->apiKeyPool());
        $this->assertSame(2, $credential->backupKeyCount());
    }

    public function test_pool_is_empty_without_main_key(): void
    {
        $credential = $this->credential(['backup_api_keys' => ['k-one']]);

        $this->assertSame([], $credential->apiKeyPool());
        $this->assertSame(0, $credential->backupKeyCount());
    }
}
