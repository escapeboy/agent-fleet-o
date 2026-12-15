<?php

namespace Tests\Feature\Livewire;

use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\Auth\SanctumTokenIssuer;
use App\Livewire\Teams\TeamSettingsPage;
use App\Models\User;
use Cloud\Livewire\Teams\CloudTeamSettingsPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Livewire;
use Tests\TestCase;

class TeamApiTokenRotateTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->team = Team::create([
            'name' => 'RotateTeam',
            'slug' => 'rotate-team',
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->owner, ['role' => TeamRole::Owner->value]);
        $this->owner->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->owner);
    }

    private function pageClass(): string
    {
        return class_exists(CloudTeamSettingsPage::class) ? CloudTeamSettingsPage::class : TeamSettingsPage::class;
    }

    public function test_rotate_shows_new_token_and_revokes_old(): void
    {
        $old = SanctumTokenIssuer::create($this->owner, 'ci', ['team:'.$this->team->id], now()->addDays(30))->accessToken;

        $component = Livewire::test($this->pageClass())
            ->call('rotateApiToken', $old->id)
            ->assertHasNoErrors();

        $plain = $component->get('newToken');
        $this->assertNotNull($plain);

        $new = PersonalAccessToken::findToken($plain);
        $this->assertNotNull($new);
        $this->assertSame('ci', $new->name);
        $this->assertSame(['team:'.$this->team->id], $new->abilities);
        $this->assertNull(PersonalAccessToken::find($old->id));
    }

    public function test_rotating_another_users_token_does_nothing(): void
    {
        $other = User::factory()->create();
        $theirs = SanctumTokenIssuer::create($other, 'theirs', ['team:'.$this->team->id])->accessToken;

        Livewire::test($this->pageClass())
            ->call('rotateApiToken', $theirs->id)
            ->assertSet('newToken', null);

        $this->assertNotNull(PersonalAccessToken::find($theirs->id));
        $this->assertSame(1, PersonalAccessToken::where('name', 'theirs')->count());
    }

    public function test_token_list_shows_rotate_button_and_expires_soon_badge(): void
    {
        SanctumTokenIssuer::create($this->owner, 'soon', ['team:'.$this->team->id], now()->addDays(3));

        $component = Livewire::test($this->pageClass());

        if (class_exists(CloudTeamSettingsPage::class)) {
            $component->set('activeTab', 'tokens');
        }

        $component
            ->assertSeeHtml('rotateApiToken(')
            ->assertSee('Expires soon');
    }
}
