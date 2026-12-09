<?php

namespace Tests\Feature\Livewire\Tools;

use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use App\Livewire\Tools\ToolDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ToolDetailOAuthStatusTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'T',
            'slug' => 't-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    private function makeTool(array $credentials = [], ToolType $type = ToolType::McpHttp): Tool
    {
        return Tool::factory()->create([
            'team_id' => $this->team->id,
            'type' => $type,
            'transport_config' => $type === ToolType::McpHttp ? ['url' => 'https://mcp.example.com/mcp'] : ['command' => 'echo'],
            'credentials' => $credentials,
        ]);
    }

    public function test_shows_a_connect_link_when_not_connected(): void
    {
        $tool = $this->makeTool();

        Livewire::test(ToolDetailPage::class, ['tool' => $tool])
            ->assertSee('Not connected')
            ->assertSee('Connect with OAuth')
            ->assertSee(route('tools.oauth.connect', $tool), false);
    }

    public function test_shows_connected_and_never_renders_tokens(): void
    {
        $tool = $this->makeTool(['oauth' => [
            'access_token' => 'secret-access-token',
            'refresh_token' => 'secret-refresh-token',
            'client_secret' => 'secret-client-secret',
            'expires_at' => now()->addHour()->format(DATE_ATOM),
            'status' => 'connected',
        ]]);

        $component = Livewire::test(ToolDetailPage::class, ['tool' => $tool])
            ->assertSee('Connected')
            ->assertSee('Re-connect')
            ->assertDontSee('secret-access-token')
            ->assertDontSee('secret-refresh-token')
            ->assertDontSee('secret-client-secret');

        $page = $component->instance();
        $this->assertInstanceOf(ToolDetailPage::class, $page);
        $status = $page->oauthStatus();
        $this->assertSame(['connected', 'status', 'expires_at', 'last_error'], array_keys($status));
        $this->assertTrue($status['connected']);
    }

    public function test_shows_needs_reconnection_with_the_stored_error(): void
    {
        $tool = $this->makeTool(['oauth' => [
            'access_token' => 'secret-access-token',
            'status' => 'needs_reconnect',
            'last_error' => 'Token refresh failed: HTTP 400 (invalid_grant)',
        ]]);

        Livewire::test(ToolDetailPage::class, ['tool' => $tool])
            ->assertSee('Needs re-connection')
            ->assertSee('Token refresh failed: HTTP 400 (invalid_grant)')
            ->assertDontSee('secret-access-token');
    }

    public function test_non_http_tools_have_no_oauth_panel(): void
    {
        $tool = $this->makeTool([], ToolType::McpStdio);

        Livewire::test(ToolDetailPage::class, ['tool' => $tool])
            ->assertDontSee('Connect with OAuth');
    }

    public function test_shows_flashed_errors(): void
    {
        session()->flash('error', 'OAuth connection failed: no metadata');

        Livewire::test(ToolDetailPage::class, ['tool' => $this->makeTool()])
            ->assertSee('OAuth connection failed: no metadata');
    }
}
