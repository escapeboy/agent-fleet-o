<?php

namespace Tests\Feature\Livewire\Settings;

use App\Domain\Shared\Models\Team;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Livewire\Settings\WebhookSettingsPanel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WebhookSettingsPanelDeliveryStatusTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function endpoint(array $result = []): void
    {
        $endpoint = WebhookEndpoint::create([
            'team_id' => $this->team->id,
            'name' => 'Partner',
            'url' => 'https://partner.test/webhook',
            'events' => ['*'],
            'is_active' => true,
        ]);
        $endpoint->forceFill($result)->save();
    }

    public function test_shows_a_failing_endpoint_with_its_count_and_escaped_error(): void
    {
        $this->endpoint([
            'failure_count' => 3,
            'last_delivery_status' => 'failed',
            'last_delivery_error' => '<b>boom</b>',
            'last_delivery_at' => now()->subHour(),
        ]);

        Livewire::test(WebhookSettingsPanel::class)
            ->assertSee('Failing')
            ->assertSee('Last delivery failed 1 hour ago')
            ->assertSee('3 consecutive failures')
            ->assertSee('<b>boom</b>')
            ->assertDontSeeHtml('<b>boom</b>');
    }

    public function test_uses_the_singular_for_one_failure(): void
    {
        $this->endpoint([
            'failure_count' => 1,
            'last_delivery_status' => 'failed',
            'last_delivery_at' => now(),
        ]);

        Livewire::test(WebhookSettingsPanel::class)
            ->assertSee('1 consecutive failure')
            ->assertDontSee('1 consecutive failures');
    }

    public function test_shows_a_healthy_endpoint(): void
    {
        $this->endpoint(['last_delivery_status' => 'succeeded', 'last_delivery_at' => now()->subHour()]);

        Livewire::test(WebhookSettingsPanel::class)
            ->assertSee('Last delivery succeeded 1 hour ago')
            ->assertDontSee('Failing');
    }

    public function test_shows_an_endpoint_without_deliveries(): void
    {
        $this->endpoint();

        Livewire::test(WebhookSettingsPanel::class)
            ->assertSee('No deliveries yet')
            ->assertDontSee('Failing');
    }
}
