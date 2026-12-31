<?php

namespace Tests\Feature\Mcp;

use App\Domain\Shared\Models\Team;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Mcp\Tools\Webhook\WebhookGetTool;
use App\Mcp\Tools\Webhook\WebhookListTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Request;
use Tests\TestCase;

class WebhookDeliveryStatusToolTest extends TestCase
{
    use RefreshDatabase;

    private WebhookEndpoint $endpoint;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $team->id]);
        $this->actingAs($user);
        app()->instance('mcp.team_id', $team->id);

        $this->endpoint = WebhookEndpoint::create([
            'team_id' => $team->id,
            'name' => 'Partner',
            'url' => 'https://partner.test/webhook',
            'secret' => 'very-secret-value',
            'events' => ['*'],
            'is_active' => true,
        ]);
        $this->endpoint->forceFill([
            'last_delivery_status' => 'failed',
            'last_delivery_error' => 'HTTP 502 Bad Gateway',
            'last_delivery_at' => '2026-01-02 03:04:05',
        ])->save();
    }

    public function test_get_returns_the_delivery_result_without_the_secret(): void
    {
        $text = (string) (new WebhookGetTool)->handle(new Request(['webhook_id' => $this->endpoint->id]))->content();
        $payload = json_decode($text, true);

        $this->assertSame('failed', $payload['last_delivery_status']);
        $this->assertSame('HTTP 502 Bad Gateway', $payload['last_delivery_error']);
        $this->assertSame('2026-01-02T03:04:05+00:00', $payload['last_delivery_at']);
        $this->assertStringNotContainsString('very-secret-value', $text);
    }

    public function test_list_returns_the_delivery_result_without_the_secret(): void
    {
        $text = (string) (new WebhookListTool)->handle(new Request([]))->content();
        $row = json_decode($text, true)['endpoints'][0];

        $this->assertSame('failed', $row['last_delivery_status']);
        $this->assertSame('HTTP 502 Bad Gateway', $row['last_delivery_error']);
        $this->assertSame('2026-01-02T03:04:05+00:00', $row['last_delivery_at']);
        $this->assertStringNotContainsString('very-secret-value', $text);
    }
}
