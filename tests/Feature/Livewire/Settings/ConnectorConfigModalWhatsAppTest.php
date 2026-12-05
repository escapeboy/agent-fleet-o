<?php

namespace Tests\Feature\Livewire\Settings;

use App\Domain\Outbound\Models\OutboundConnectorConfig;
use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Livewire\Settings\ConnectorConfigModal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ConnectorConfigModalWhatsAppTest extends TestCase
{
    use RefreshDatabase;

    public function test_saving_whatsapp_keeps_approval_settings(): void
    {
        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'WaModalTeam',
            'slug' => 'wa-modal-team',
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $team->users()->attach($user, ['role' => TeamRole::Owner->value]);
        $user->update(['current_team_id' => $team->id]);
        $this->actingAs($user);

        OutboundConnectorConfig::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'channel' => 'whatsapp',
            'credentials' => [
                'phone_number_id' => '111',
                'access_token' => 'old-token',
                'business_account_id' => '987654321',
                'verify_token' => 'my-verify-token',
                'approvals_to' => '15551234567',
                'approvals_template' => 'approval_request',
                'approvals_template_language' => 'bg',
            ],
            'is_active' => true,
        ]);

        Livewire::test(ConnectorConfigModal::class)
            ->set('channel', 'whatsapp')
            ->set('phoneNumberId', '222')
            ->set('accessToken', 'new-token')
            ->call('save')
            ->assertHasNoErrors();

        $credentials = (array) OutboundConnectorConfig::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('channel', 'whatsapp')
            ->firstOrFail()
            ->credentials;

        $this->assertSame('222', $credentials['phone_number_id']);
        $this->assertSame('new-token', $credentials['access_token']);
        $this->assertSame('987654321', $credentials['business_account_id']);
        $this->assertSame('my-verify-token', $credentials['verify_token']);
        $this->assertSame('15551234567', $credentials['approvals_to']);
        $this->assertSame('approval_request', $credentials['approvals_template']);
        $this->assertSame('bg', $credentials['approvals_template_language']);
    }
}
