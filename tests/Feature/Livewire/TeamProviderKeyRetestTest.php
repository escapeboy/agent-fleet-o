<?php

namespace Tests\Feature\Livewire;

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

class TeamProviderKeyRetestTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'RetestPageTeam',
            'slug' => 'retest-page-team',
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($user->id, ['role' => TeamRole::Owner->value]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    private function pageClass(): string
    {
        return class_exists(CloudTeamSettingsPage::class) ? CloudTeamSettingsPage::class : TeamSettingsPage::class;
    }

    private function credential(Team $team, bool $rejected): TeamProviderCredential
    {
        $credential = TeamProviderCredential::create([
            'team_id' => $team->id,
            'provider' => 'openai',
            'name' => 'OpenAI',
            'credentials' => ['api_key' => 'sk-test-page-key-1234'],
            'is_active' => true,
        ]);

        if ($rejected) {
            TeamProviderCredential::whereKey($credential->id)->update([
                'rejected_at' => now(),
                'rejected_reason' => 'The provider rejected this key (HTTP 401) on 2026-12-08.',
            ]);
        }

        return $credential->refresh();
    }

    public function test_working_key_flashes_message_and_clears_rejection(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['data' => []], 200)]);
        $credential = $this->credential($this->team, true);

        Livewire::test($this->pageClass())
            ->call('testProviderCredential', $credential->id)
            ->assertSee('accepted this key');

        $this->assertNull($credential->fresh()->rejected_at);
    }

    public function test_rejected_key_flashes_error_and_marks_rejected(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => 'bad'], 401)]);
        $credential = $this->credential($this->team, false);

        Livewire::test($this->pageClass())
            ->call('testProviderCredential', $credential->id)
            ->assertSee('rejected this key');

        $this->assertNotNull($credential->fresh()->rejected_at);
    }

    public function test_other_teams_credential_is_not_found(): void
    {
        Http::fake();
        $owner = User::factory()->create();
        $other = Team::create([
            'name' => 'OtherTeam',
            'slug' => 'other-team',
            'owner_id' => $owner->id,
            'settings' => [],
        ]);
        $credential = $this->credential($other, false);

        try {
            Livewire::test($this->pageClass())->call('testProviderCredential', $credential->id);
        } catch (\Throwable) {
            // not found is expected
        }

        Http::assertNothingSent();
        $this->assertNull(TeamProviderCredential::withoutGlobalScopes()->find($credential->id)->rejected_at);
    }
}
