<?php

namespace Tests\Feature\Mcp;

use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\TeamProviderCredential;
use App\Mcp\Tools\Shared\TeamByokCredentialManageTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Request;
use Tests\TestCase;

class TeamByokCredentialManageToolKeyPoolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Key Pool Tool Team',
            'slug' => 'key-pool-tool-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
        app()->instance('mcp.team_id', $this->team->id);
    }

    private function runTool(array $args)
    {
        return app(TeamByokCredentialManageTool::class)->handle(new Request($args));
    }

    private function stored(): TeamProviderCredential
    {
        return TeamProviderCredential::where('team_id', $this->team->id)->where('provider', 'openai')->firstOrFail();
    }

    public function test_set_stores_backups_and_keeps_them_when_omitted(): void
    {
        $r = $this->runTool(['action' => 'set', 'provider' => 'openai', 'api_key' => 'sk-main', 'backup_api_keys' => [' sk-b1 ', 'sk-b2']]);
        $this->assertFalse($r->isError(), (string) $r->content());
        $this->assertSame(['sk-main', 'sk-b1', 'sk-b2'], $this->stored()->apiKeyPool());

        $r = $this->runTool(['action' => 'set', 'provider' => 'openai', 'api_key' => 'sk-new']);
        $this->assertFalse($r->isError(), (string) $r->content());
        $this->assertSame(['sk-new', 'sk-b1', 'sk-b2'], $this->stored()->apiKeyPool());
    }

    public function test_empty_array_clears_backups(): void
    {
        $this->runTool(['action' => 'set', 'provider' => 'openai', 'api_key' => 'sk-main', 'backup_api_keys' => ['sk-b1']]);
        $this->runTool(['action' => 'set', 'provider' => 'openai', 'api_key' => 'sk-main', 'backup_api_keys' => []]);

        $this->assertSame(['sk-main'], $this->stored()->apiKeyPool());
    }

    public function test_more_than_five_backups_is_invalid(): void
    {
        $r = $this->runTool(['action' => 'set', 'provider' => 'openai', 'api_key' => 'sk-main', 'backup_api_keys' => ['a', 'b', 'c', 'd', 'e', 'f']]);

        $this->assertTrue($r->isError());
        $this->assertSame(0, TeamProviderCredential::where('team_id', $this->team->id)->count());
    }

    public function test_backup_equal_to_main_or_empty_is_invalid(): void
    {
        $this->assertTrue($this->runTool(['action' => 'set', 'provider' => 'openai', 'api_key' => 'sk-main', 'backup_api_keys' => ['sk-main']])->isError());
        $this->assertTrue($this->runTool(['action' => 'set', 'provider' => 'openai', 'api_key' => 'sk-main', 'backup_api_keys' => ['  ']])->isError());
    }

    public function test_list_returns_backup_key_count_without_keys(): void
    {
        $this->runTool(['action' => 'set', 'provider' => 'openai', 'api_key' => 'sk-main', 'backup_api_keys' => ['sk-b1', 'sk-b2']]);

        $r = $this->runTool(['action' => 'list']);
        $text = (string) $r->content();

        $this->assertStringContainsString('"backup_key_count":2', $text);
        $this->assertStringNotContainsString('sk-b1', $text);
    }
}
