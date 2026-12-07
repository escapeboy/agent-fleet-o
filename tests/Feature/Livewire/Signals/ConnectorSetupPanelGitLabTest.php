<?php

namespace Tests\Feature\Livewire\Signals;

use App\Domain\Shared\Models\Team;
use App\Domain\Signal\Models\SignalConnectorSetting;
use App\Livewire\Signals\ConnectorSetupPanel;
use App\Livewire\Triggers\CreateTriggerRuleForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ConnectorSetupPanelGitLabTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Test '.bin2hex(random_bytes(3)),
            'slug' => 'test-'.bin2hex(random_bytes(3)),
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);

        $this->actingAs($this->user);
    }

    public function test_opening_gitlab_panel_creates_setting_and_shows_url(): void
    {
        $component = Livewire::test(ConnectorSetupPanel::class)
            ->call('open', 'gitlab')
            ->assertSet('open', true)
            ->assertSet('connectorLabel', 'GitLab');

        $this->assertStringEndsWith(
            "/api/signals/gitlab/{$this->team->id}",
            (string) $component->get('webhookUrl'),
        );

        $setting = SignalConnectorSetting::withoutGlobalScopes()
            ->where('team_id', $this->team->id)
            ->where('driver', 'gitlab')
            ->first();

        $this->assertNotNull($setting);
        $this->assertNotEmpty($setting->webhook_secret);
    }

    public function test_gitlab_is_a_trigger_source_type(): void
    {
        $component = Livewire::test(CreateTriggerRuleForm::class);

        $this->assertContains('gitlab', (array) $component->get('availableSourceTypes'));
    }
}
