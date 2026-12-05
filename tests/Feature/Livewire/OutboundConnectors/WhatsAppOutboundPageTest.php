<?php

namespace Tests\Feature\Livewire\OutboundConnectors;

use App\Domain\Outbound\Models\OutboundConnectorConfig;
use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Livewire\OutboundConnectors\WhatsAppOutboundPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WhatsAppOutboundPageTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'WaTeam',
            'slug' => 'wa-team',
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($user, ['role' => TeamRole::Owner->value]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    /**
     * @return array<string, mixed>
     */
    private function storedCredentials(): array
    {
        $config = OutboundConnectorConfig::withoutGlobalScopes()
            ->where('team_id', $this->team->id)
            ->where('channel', 'whatsapp')
            ->firstOrFail();

        return (array) $config->credentials;
    }

    public function test_save_stores_normalised_approval_settings(): void
    {
        Livewire::test(WhatsAppOutboundPage::class)
            ->set('phoneNumberId', '1234567890')
            ->set('accessToken', 'wa-token')
            ->set('approvalsTo', '+1 555 123 4567')
            ->set('approvalsTemplate', 'approval_request')
            ->set('approvalsTemplateLanguage', 'en_US')
            ->call('save')
            ->assertHasNoErrors();

        $credentials = $this->storedCredentials();
        $this->assertSame('15551234567', $credentials['approvals_to']);
        $this->assertSame('approval_request', $credentials['approvals_template']);
        $this->assertSame('en_US', $credentials['approvals_template_language']);
        $this->assertSame('wa-token', $credentials['access_token']);
    }

    public function test_mount_fills_approval_settings(): void
    {
        OutboundConnectorConfig::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'channel' => 'whatsapp',
            'credentials' => [
                'phone_number_id' => '1234567890',
                'access_token' => 'wa-token',
                'approvals_to' => '15551234567',
                'approvals_template' => 'approval_request',
                'approvals_template_language' => 'bg',
            ],
            'is_active' => true,
        ]);

        Livewire::test(WhatsAppOutboundPage::class)
            ->assertSet('approvalsTo', '15551234567')
            ->assertSet('approvalsTemplate', 'approval_request')
            ->assertSet('approvalsTemplateLanguage', 'bg')
            ->assertSee('Approval links');
    }

    public function test_empty_approval_settings_are_stored_as_null(): void
    {
        Livewire::test(WhatsAppOutboundPage::class)
            ->set('phoneNumberId', '1234567890')
            ->call('save')
            ->assertHasNoErrors();

        $credentials = $this->storedCredentials();
        $this->assertNull($credentials['approvals_to']);
        $this->assertNull($credentials['approvals_template']);
        $this->assertNull($credentials['approvals_template_language']);
    }

    public function test_invalid_approval_settings_are_rejected(): void
    {
        Livewire::test(WhatsAppOutboundPage::class)
            ->set('phoneNumberId', '1234567890')
            ->set('approvalsTo', 'call me')
            ->set('approvalsTemplate', 'Bad Template!')
            ->set('approvalsTemplateLanguage', 'english-us')
            ->call('save')
            ->assertHasErrors(['approvalsTo', 'approvalsTemplate', 'approvalsTemplateLanguage']);

        $this->assertFalse(OutboundConnectorConfig::withoutGlobalScopes()->where('channel', 'whatsapp')->exists());
    }

    public function test_approval_number_without_country_code_is_rejected_and_shown(): void
    {
        $component = Livewire::test(WhatsAppOutboundPage::class)
            ->set('phoneNumberId', '1234567890')
            ->set('approvalsTo', '07700 900123')
            ->call('save')
            ->assertHasErrors(['approvalsTo']);

        $message = $component->errors()->first('approvalsTo');
        $this->assertNotSame('', $message);
        $component->assertSee($message);

        $this->assertFalse(OutboundConnectorConfig::withoutGlobalScopes()->where('channel', 'whatsapp')->exists());
    }
}
