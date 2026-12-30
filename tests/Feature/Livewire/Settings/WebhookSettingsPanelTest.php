<?php

namespace Tests\Feature\Livewire\Settings;

use App\Domain\Shared\Models\Team;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Livewire\Settings\WebhookSettingsPanel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

class WebhookSettingsPanelTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ssrf.validate_host' => false]);

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);
        RateLimiter::clear('webhook-test:'.$this->team->id);
    }

    private function endpoint(?string $teamId = null): WebhookEndpoint
    {
        return WebhookEndpoint::create([
            'team_id' => $teamId ?? $this->team->id,
            'name' => 'Partner',
            'url' => 'https://partner.test/webhook',
            'secret' => 'shhh',
            'events' => ['*'],
            'is_active' => true,
            'retry_config' => ['max_retries' => 3],
        ]);
    }

    public function test_shows_a_send_test_button_per_endpoint(): void
    {
        $first = $this->endpoint();
        $second = $this->endpoint();

        Livewire::test(WebhookSettingsPanel::class)
            ->assertSee('Send test event')
            ->assertSeeHtml("sendTest('{$first->id}')")
            ->assertSeeHtml("sendTest('{$second->id}')");
    }

    public function test_shows_the_http_status_on_success(): void
    {
        Http::fake(['*' => Http::response('', 202)]);
        $endpoint = $this->endpoint();

        Livewire::test(WebhookSettingsPanel::class)
            ->call('sendTest', $endpoint->id)
            ->assertSet('testResult.endpoint_id', $endpoint->id)
            ->assertSet('testResult.ok', true)
            ->assertSee('HTTP 202')
            ->assertSeeHtml('role="status"');
    }

    public function test_shows_the_http_status_on_failure(): void
    {
        Http::fake(['*' => Http::response('', 503)]);
        $endpoint = $this->endpoint();

        Livewire::test(WebhookSettingsPanel::class)
            ->call('sendTest', $endpoint->id)
            ->assertSet('testResult.ok', false)
            ->assertSee('HTTP 503');
    }

    public function test_viewer_is_forbidden_and_nothing_is_sent(): void
    {
        Http::fake();
        $endpoint = $this->endpoint();
        $viewer = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer);

        Livewire::test(WebhookSettingsPanel::class)
            ->call('sendTest', $endpoint->id)
            ->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_another_teams_endpoint_sends_nothing(): void
    {
        Http::fake();
        $other = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        $endpoint = $this->endpoint($other->id);

        Livewire::test(WebhookSettingsPanel::class)
            ->call('sendTest', $endpoint->id)
            ->assertSet('testResult', []);
        Http::assertNothingSent();
    }

    public function test_shows_the_rate_limit_message(): void
    {
        Http::fake(['*' => Http::response()]);
        $endpoint = $this->endpoint();
        $panel = Livewire::test(WebhookSettingsPanel::class);

        for ($i = 0; $i < 11; $i++) {
            $panel->call('sendTest', $endpoint->id);
        }

        $panel->assertSee('Too many test events');
        Http::assertSentCount(10);
    }
}
