<?php

namespace Tests\Feature\Livewire;

use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\TeamProviderCredential;
use App\Livewire\Teams\TeamSettingsPage;
use App\Models\User;
use Cloud\Livewire\Teams\CloudTeamSettingsPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class TeamProviderKeyVerificationTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'sk-test-1234567890abcdef';

    private function loggedInOwner(): Team
    {
        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'KeyCheckTeam',
            'slug' => 'key-check-team',
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $team->users()->attach($user, ['role' => TeamRole::Owner->value]);
        $user->update(['current_team_id' => $team->id]);
        $this->actingAs($user);

        return $team;
    }

    private function pageClass(): string
    {
        return class_exists(CloudTeamSettingsPage::class) ? CloudTeamSettingsPage::class : TeamSettingsPage::class;
    }

    public function test_rejected_key_is_not_saved(): void
    {
        $team = $this->loggedInOwner();
        Http::fake(['api.openai.com/*' => Http::response(['error' => 'invalid'], 401)]);

        Livewire::test($this->pageClass())
            ->set('credProvider', 'openai')
            ->set('credApiKey', self::KEY)
            ->call('addProviderCredential')
            ->assertHasErrors('credApiKey')
            ->assertSet('credApiKey', self::KEY);

        $this->assertFalse(TeamProviderCredential::withoutGlobalScopes()
            ->where('team_id', $team->id)->where('provider', 'openai')->exists());
    }

    public function test_accepted_key_is_saved(): void
    {
        $team = $this->loggedInOwner();
        Http::fake(['api.groq.com/*' => Http::response(['data' => []], 200)]);

        Livewire::test($this->pageClass())
            ->set('credProvider', 'groq')
            ->set('credApiKey', self::KEY)
            ->call('addProviderCredential')
            ->assertHasNoErrors()
            ->assertSet('credApiKey', '')
            ->assertSee('Provider credential saved and verified.');

        $cred = TeamProviderCredential::withoutGlobalScopes()
            ->where('team_id', $team->id)->where('provider', 'groq')->first();
        $this->assertNotNull($cred);
        $this->assertStringEndsWith('cdef', (string) $cred->masked_api_key);
    }

    public function test_unreachable_provider_still_saves_key_with_warning(): void
    {
        $team = $this->loggedInOwner();
        Http::fake(['api.anthropic.com/*' => fn () => throw new ConnectionException('timeout')]);

        Livewire::test($this->pageClass())
            ->set('credProvider', 'anthropic')
            ->set('credApiKey', self::KEY)
            ->call('addProviderCredential')
            ->assertHasNoErrors()
            ->assertSet('credApiKey', '')
            ->assertSee('could not reach Anthropic to check it');

        $this->assertTrue(TeamProviderCredential::withoutGlobalScopes()
            ->where('team_id', $team->id)->where('provider', 'anthropic')->exists());
    }
}
