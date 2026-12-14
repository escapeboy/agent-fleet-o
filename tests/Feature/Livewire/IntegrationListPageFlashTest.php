<?php

namespace Tests\Feature\Livewire;

use App\Domain\Shared\Models\Team;
use App\Livewire\Integrations\IntegrationListPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class IntegrationListPageFlashTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $team->id]);
        $team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);
    }

    public function test_error_flash_is_an_alert_and_not_auto_removed(): void
    {
        session()->flash('error', 'Ping failed: boom');

        Livewire::test(IntegrationListPage::class)
            ->assertSeeHtml('role="alert"')
            ->assertSee('Ping failed: boom')
            ->assertDontSeeHtml('setTimeout(() => $el.remove()');
    }
}
