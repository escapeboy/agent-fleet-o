<?php

namespace Tests\Feature\Domain\Webhook;

use App\Domain\Shared\Models\Team;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Livewire\Settings\WebhookSettingsPanel;
use App\Mcp\Tools\Webhook\WebhookCreateTool;
use App\Mcp\Tools\Webhook\WebhookUpdateTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * With the SSRF guard on, private and internal webhook URLs are refused on save.
 * Only IP literals are used, because hostnames need DNS.
 */
class WebhookUrlGuardTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLIC_URL = 'https://203.0.113.10/hook';

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ssrf.validate_host' => true]);
        $this->withoutMiddleware([ThrottleRequests::class, ThrottleRequestsWithRedis::class]);

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);

        Sanctum::actingAs($user, ['*']);
        $this->actingAs($user);
        app()->instance('mcp.team_id', $this->team->id);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function internalUrls(): array
    {
        return [
            'loopback' => ['https://127.0.0.1/hook'],
            'private network' => ['https://10.0.0.5/hook'],
            'link local' => ['http://169.254.169.254/'],
        ];
    }

    private function endpoint(string $url = self::PUBLIC_URL): WebhookEndpoint
    {
        return WebhookEndpoint::create([
            'team_id' => $this->team->id,
            'name' => 'Partner',
            'url' => $url,
            'secret' => 'shhh',
            'events' => ['*'],
            'is_active' => true,
            'retry_config' => ['max_retries' => 3],
        ]);
    }

    #[DataProvider('internalUrls')]
    public function test_api_refuses_internal_url_on_store_and_update(string $url): void
    {
        $this->postJson('/api/v1/webhooks', ['name' => 'In', 'url' => $url, 'events' => ['*']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('url');
        $this->assertSame(0, WebhookEndpoint::count());

        $endpoint = $this->endpoint();

        $this->putJson("/api/v1/webhooks/{$endpoint->id}", ['url' => $url])
            ->assertStatus(422)
            ->assertJsonValidationErrors('url');
        $this->assertSame(self::PUBLIC_URL, $endpoint->refresh()->url);
    }

    public function test_api_accepts_public_url(): void
    {
        $this->postJson('/api/v1/webhooks', ['name' => 'Out', 'url' => self::PUBLIC_URL, 'events' => ['*']])
            ->assertCreated();
    }

    #[DataProvider('internalUrls')]
    public function test_mcp_refuses_internal_url_on_create_and_update(string $url): void
    {
        try {
            app(WebhookCreateTool::class)->handle(new Request(['name' => 'In', 'url' => $url, 'events' => ['*']]));
            $this->fail('Create accepted an internal URL.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('url', $e->errors());
        }
        $this->assertSame(0, WebhookEndpoint::count());

        $endpoint = $this->endpoint();

        try {
            app(WebhookUpdateTool::class)->handle(new Request(['webhook_id' => $endpoint->id, 'url' => $url]));
            $this->fail('Update accepted an internal URL.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('url', $e->errors());
        }
        $this->assertSame(self::PUBLIC_URL, $endpoint->refresh()->url);
    }

    public function test_mcp_update_without_url_still_works(): void
    {
        $endpoint = $this->endpoint('https://127.0.0.1/hook');

        app(WebhookUpdateTool::class)->handle(new Request(['webhook_id' => $endpoint->id, 'is_active' => false]));

        $this->assertFalse((bool) $endpoint->refresh()->is_active);
    }

    #[DataProvider('internalUrls')]
    public function test_settings_panel_refuses_internal_url(string $url): void
    {
        Livewire::test(WebhookSettingsPanel::class)
            ->set('name', 'Internal')
            ->set('url', $url)
            ->set('selectedEvents', ['experiment.completed'])
            ->call('save')
            ->assertHasErrors('url');

        $this->assertSame(0, WebhookEndpoint::count());
    }

    public function test_settings_panel_can_disable_and_delete_an_old_internal_endpoint(): void
    {
        $endpoint = $this->endpoint('https://127.0.0.1/hook');

        $panel = Livewire::test(WebhookSettingsPanel::class)->call('toggleActive', $endpoint->id);
        $this->assertFalse((bool) $endpoint->refresh()->is_active);

        $panel->call('delete', $endpoint->id);
        $this->assertNull(WebhookEndpoint::find($endpoint->id));
    }

    public function test_internal_url_is_accepted_when_guard_is_off(): void
    {
        config(['services.ssrf.validate_host' => false]);

        $this->postJson('/api/v1/webhooks', ['name' => 'n8n', 'url' => 'http://10.0.0.5/hook', 'events' => ['*']])
            ->assertCreated();
        app(WebhookCreateTool::class)->handle(new Request(['name' => 'n8n', 'url' => 'http://127.0.0.1/hook', 'events' => ['*']]));
        Livewire::test(WebhookSettingsPanel::class)
            ->set('name', 'Local')
            ->set('url', 'http://192.168.0.5/hook')
            ->set('selectedEvents', ['experiment.completed'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(3, WebhookEndpoint::count());
    }
}
