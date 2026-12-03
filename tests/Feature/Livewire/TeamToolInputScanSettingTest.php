<?php

namespace Tests\Feature\Livewire;

use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Livewire\Teams\TeamSettingsPage;
use App\Models\User;
use Cloud\Livewire\Teams\CloudTeamSettingsPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TeamToolInputScanSettingTest extends TestCase
{
    use RefreshDatabase;

    private function loggedInOwner(): User
    {
        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'ScanTeam',
            'slug' => 'scan-team',
            'owner_id' => $user->id,
            'settings' => ['chatbot_enabled' => true],
        ]);
        $team->users()->attach($user, ['role' => TeamRole::Owner->value]);
        $user->update(['current_team_id' => $team->id]);
        $this->actingAs($user);

        return $user;
    }

    private function pageClass(): string
    {
        return class_exists(CloudTeamSettingsPage::class) ? CloudTeamSettingsPage::class : TeamSettingsPage::class;
    }

    public function test_mode_defaults_to_annotate_and_owner_can_save_block(): void
    {
        $user = $this->loggedInOwner();

        Livewire::test($this->pageClass())
            ->assertSet('toolInputScanMode', 'annotate')
            ->set('toolInputScanMode', 'block')
            ->call('savePrivacySettings')
            ->assertHasNoErrors();

        $settings = $user->currentTeam->fresh()->settings;
        $this->assertSame('block', $settings['tool_input_scan_mode']);
        $this->assertTrue($settings['chatbot_enabled']);

        Livewire::test($this->pageClass())->assertSet('toolInputScanMode', 'block');
    }

    public function test_invalid_mode_is_rejected(): void
    {
        $user = $this->loggedInOwner();

        Livewire::test($this->pageClass())
            ->set('toolInputScanMode', 'bogus')
            ->call('savePrivacySettings')
            ->assertHasErrors('toolInputScanMode');

        $this->assertArrayNotHasKey('tool_input_scan_mode', $user->currentTeam->fresh()->settings);
    }
}
