<?php

namespace Tests\Feature\Livewire;

use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Livewire\Teams\TeamSettingsPage;
use App\Models\User;
use Cloud\Livewire\Teams\CloudTeamSettingsPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Livewire;
use Tests\TestCase;

class TeamApiTokenLifetimeTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $team = Team::create([
            'name' => 'LifetimeTeam',
            'slug' => 'lifetime-team',
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);
        $team->users()->attach($this->owner, ['role' => TeamRole::Owner->value]);
        $this->owner->update(['current_team_id' => $team->id]);
        $this->actingAs($this->owner);
    }

    private function pageClass(): string
    {
        return class_exists(CloudTeamSettingsPage::class) ? CloudTeamSettingsPage::class : TeamSettingsPage::class;
    }

    private function onlyToken(): PersonalAccessToken
    {
        $tokens = PersonalAccessToken::where('name', 'ci')->get();
        $this->assertCount(1, $tokens);

        return $tokens->first();
    }

    public function test_default_lifetime_is_thirty_days(): void
    {
        Livewire::test($this->pageClass())
            ->assertSet('tokenLifetime', '30')
            ->set('tokenName', 'ci')
            ->call('createApiToken')
            ->assertHasNoErrors();

        $token = $this->onlyToken();
        $this->assertNotNull($token->expires_at);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $token->expires_at->getTimestamp(), 60);
    }

    public function test_ninety_days(): void
    {
        Livewire::test($this->pageClass())
            ->set('tokenName', 'ci')
            ->set('tokenLifetime', '90')
            ->call('createApiToken')
            ->assertHasNoErrors();

        $this->assertEqualsWithDelta(now()->addDays(90)->getTimestamp(), $this->onlyToken()->expires_at->getTimestamp(), 60);
    }

    public function test_never(): void
    {
        $page = Livewire::test($this->pageClass());

        // The cloud page lists tokens only on its 'tokens' tab.
        if (property_exists($this->pageClass(), 'activeTab')) {
            $page->call('switchTab', 'tokens');
        }

        $page
            ->set('tokenName', 'ci')
            ->set('tokenLifetime', 'never')
            ->call('createApiToken')
            ->assertHasNoErrors()
            ->assertSee('Never expires');

        $this->assertNull($this->onlyToken()->expires_at);
    }

    public function test_custom_days(): void
    {
        Livewire::test($this->pageClass())
            ->set('tokenName', 'ci')
            ->set('tokenLifetime', 'custom')
            ->set('tokenCustomDays', 12)
            ->call('createApiToken')
            ->assertHasNoErrors()
            ->assertSet('tokenLifetime', '30')
            ->assertSet('tokenCustomDays', null);

        $this->assertEqualsWithDelta(now()->addDays(12)->getTimestamp(), $this->onlyToken()->expires_at->getTimestamp(), 60);
    }

    public function test_custom_requires_days_and_bad_choice_is_rejected(): void
    {
        Livewire::test($this->pageClass())
            ->set('tokenName', 'ci')
            ->set('tokenLifetime', 'custom')
            ->call('createApiToken')
            ->assertHasErrors(['tokenCustomDays']);

        Livewire::test($this->pageClass())
            ->set('tokenName', 'ci')
            ->set('tokenLifetime', '12345')
            ->call('createApiToken')
            ->assertHasErrors(['tokenLifetime']);

        $this->assertSame(0, PersonalAccessToken::where('name', 'ci')->count());
    }
}
