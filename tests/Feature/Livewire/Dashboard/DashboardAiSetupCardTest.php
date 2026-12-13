<?php

namespace Tests\Feature\Livewire\Dashboard;

use App\Domain\Bridge\Enums\BridgeConnectionStatus;
use App\Domain\Bridge\Models\BridgeConnection;
use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\TeamProviderCredential;
use App\Infrastructure\AI\Exceptions\BridgeNotConnectedException;
use App\Livewire\Dashboard\DashboardPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardAiSetupCardTest extends TestCase
{
    use RefreshDatabase;

    private const SETUP_HEADING = 'Quick Start — Connect an AI Provider';

    private const REJECTED_HEADING = 'AI provider key rejected';

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Dashboard Setup Team',
            'slug' => 'dashboard-setup-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($user, ['role' => TeamRole::Owner->value]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    private function credential(string $provider, string $name): TeamProviderCredential
    {
        return TeamProviderCredential::create([
            'team_id' => $this->team->id,
            'provider' => $provider,
            'name' => $name,
            'credentials' => ['api_key' => 'sk-test-key-0000'],
            'is_active' => true,
        ]);
    }

    private function bridge(BridgeConnectionStatus $status): BridgeConnection
    {
        return BridgeConnection::create([
            'team_id' => $this->team->id,
            'session_id' => 'relay-dashboard-'.uniqid(),
            'priority' => 1,
            'status' => $status,
            'endpoints' => ['agents' => [], 'llm_endpoints' => [
                ['name' => 'ollama', 'base_url' => 'http://127.0.0.1:11434', 'online' => true, 'models' => ['llama3.2']],
            ]],
            'connected_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    public function test_rejected_key_shows_red_card_with_reason_and_replace_link(): void
    {
        $credential = $this->credential('openai', 'Main OpenAI key');
        TeamProviderCredential::whereKey($credential->id)->update([
            'rejected_at' => now(),
            'rejected_reason' => 'The provider rejected this key (HTTP 401) on 2026-12-08.',
        ]);

        Livewire::test(DashboardPage::class)
            ->assertSee(self::REJECTED_HEADING)
            ->assertSee('Main OpenAI key')
            ->assertSee('The provider rejected this key (HTTP 401) on 2026-12-08.')
            ->assertSee('Replace key')
            ->assertSee(route('team.settings'))
            ->assertDontSee(self::SETUP_HEADING);
    }

    public function test_several_rejected_keys_use_plural_wording(): void
    {
        $first = $this->credential('openai', 'Main OpenAI key');
        $second = $this->credential('anthropic', 'Backup Anthropic key');
        TeamProviderCredential::whereKey([$first->id, $second->id])->update([
            'rejected_at' => now(),
            'rejected_reason' => null,
        ]);

        Livewire::test(DashboardPage::class)
            ->assertSee('AI provider keys rejected')
            ->assertSee('Main OpenAI key')
            ->assertSee('Backup Anthropic key')
            ->assertSee('The provider rejected this key.')
            ->assertSee('these keys will fail until they are replaced')
            ->assertSee('Replace keys');
    }

    public function test_valid_key_hides_setup_and_rejected_cards(): void
    {
        $this->credential('openai', 'Main OpenAI key');

        Livewire::test(DashboardPage::class)
            ->assertDontSee(self::SETUP_HEADING)
            ->assertDontSee(self::REJECTED_HEADING);
    }

    public function test_connected_bridge_without_keys_hides_setup_card(): void
    {
        $this->bridge(BridgeConnectionStatus::Connected);

        Livewire::test(DashboardPage::class)
            ->assertDontSee(self::SETUP_HEADING)
            ->assertDontSee(self::REJECTED_HEADING);
    }

    public function test_no_keys_and_no_bridge_shows_setup_card_with_local_option(): void
    {
        $this->bridge(BridgeConnectionStatus::Disconnected);

        Livewire::test(DashboardPage::class)
            ->assertSee(self::SETUP_HEADING)
            ->assertSee('Run models locally with FleetQ Bridge')
            ->assertSee(BridgeNotConnectedException::DOWNLOAD_URL)
            ->assertDontSee(self::REJECTED_HEADING);
    }
}
