<?php

namespace Tests\Feature\Domain\Shared;

use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\TeamProviderCredential;
use App\Livewire\Teams\TeamSettingsPage;
use App\Models\User;
use Cloud\Livewire\Teams\CloudTeamSettingsPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class TeamProviderCredentialRejectedTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = 'The provider rejected this key (HTTP 401) on 2026-12-08.';

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Rejected Cred Team',
            'slug' => 'rejected-cred-team',
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($user, ['role' => TeamRole::Owner->value]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    private function rejectedCredential(): TeamProviderCredential
    {
        $credential = TeamProviderCredential::create([
            'team_id' => $this->team->id,
            'provider' => 'openai',
            'name' => 'OpenAI',
            'credentials' => ['api_key' => 'sk-old-test-key-0000'],
            'is_active' => true,
        ]);

        TeamProviderCredential::whereKey($credential->id)->update([
            'rejected_at' => now(),
            'rejected_reason' => self::REASON,
        ]);

        return $credential->refresh();
    }

    private function pageClass(): string
    {
        return class_exists(CloudTeamSettingsPage::class) ? CloudTeamSettingsPage::class : TeamSettingsPage::class;
    }

    public function test_saving_new_credentials_clears_rejected_mark(): void
    {
        $credential = $this->rejectedCredential();
        $this->assertTrue($credential->isRejected());

        TeamProviderCredential::updateOrCreate(
            ['team_id' => $this->team->id, 'provider' => 'openai'],
            ['credentials' => ['api_key' => 'sk-new-test-key-1111'], 'is_active' => true],
        );

        $credential->refresh();
        $this->assertNull($credential->rejected_at);
        $this->assertNull($credential->rejected_reason);
        $this->assertFalse($credential->isRejected());
    }

    public function test_saving_without_new_credentials_keeps_rejected_mark(): void
    {
        $credential = $this->rejectedCredential();

        $credential->update(['is_active' => false]);

        $credential->refresh();
        $this->assertNotNull($credential->rejected_at);
        $this->assertSame(self::REASON, $credential->rejected_reason);
    }

    public function test_settings_page_shows_rejected_badge_and_clears_it_on_replace(): void
    {
        $credential = $this->rejectedCredential();

        // The settings page checks a key with the provider before saving it;
        // the replacement key is accepted here.
        Http::fake(['api.openai.com/*' => Http::response(['data' => []], 200)]);

        $page = Livewire::test($this->pageClass());

        // The cloud settings page lists provider keys on its own tab; the base page lists them inline.
        if (property_exists($this->pageClass(), 'activeTab')) {
            $page->set('activeTab', 'ai-keys');
        }

        $page
            ->assertSee('Rejected')
            ->assertSee(self::REASON)
            ->set('credProvider', 'openai')
            ->set('credApiKey', 'sk-new-test-key-2222')
            ->call('addProviderCredential')
            ->assertHasNoErrors()
            ->assertDontSee(self::REASON);

        $this->assertNull($credential->refresh()->rejected_at);
    }
}
