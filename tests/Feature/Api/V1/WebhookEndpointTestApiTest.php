<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Shared\Models\Team;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

class WebhookEndpointTestApiTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ssrf.validate_host' => false]);
        RateLimiter::clear('webhook-test:'.$this->team->id);
    }

    private function endpoint(?string $teamId = null, string $url = 'https://partner.test/webhook'): WebhookEndpoint
    {
        return WebhookEndpoint::create([
            'team_id' => $teamId ?? $this->team->id,
            'name' => 'Partner',
            'url' => $url,
            'secret' => 'shhh',
            'events' => ['*'],
            'is_active' => true,
            'retry_config' => ['max_retries' => 3],
        ]);
    }

    public function test_returns_200_for_a_2xx_receiver(): void
    {
        Http::fake(['*' => Http::response()]);
        $endpoint = $this->endpoint();
        $this->actingAsApiUser();

        $this->postJson("/api/v1/webhooks/{$endpoint->id}/test")
            ->assertOk()
            ->assertJson(['ok' => true, 'http_status' => 200]);
    }

    public function test_returns_422_for_a_failing_receiver(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        $endpoint = $this->endpoint();
        $this->actingAsApiUser();

        $this->postJson("/api/v1/webhooks/{$endpoint->id}/test")
            ->assertStatus(422)
            ->assertJson(['ok' => false, 'http_status' => 500]);
    }

    public function test_returns_422_for_a_blocked_address(): void
    {
        config(['services.ssrf.validate_host' => true]);
        Http::fake();
        $endpoint = $this->endpoint(url: 'https://10.0.0.5/hook');
        $this->actingAsApiUser();

        $this->postJson("/api/v1/webhooks/{$endpoint->id}/test")
            ->assertStatus(422)
            ->assertJson(['ok' => false, 'http_status' => null]);
        Http::assertNothingSent();
    }

    public function test_returns_429_with_retry_after_when_limited(): void
    {
        Http::fake(['*' => Http::response()]);
        $endpoint = $this->endpoint();
        $this->actingAsApiUser();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson("/api/v1/webhooks/{$endpoint->id}/test")->assertOk();
        }

        $this->postJson("/api/v1/webhooks/{$endpoint->id}/test")
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_returns_404_for_another_teams_endpoint(): void
    {
        Http::fake();
        $other = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        $endpoint = $this->endpoint($other->id);
        $this->actingAsApiUser();

        $this->postJson("/api/v1/webhooks/{$endpoint->id}/test")->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_returns_403_for_a_viewer(): void
    {
        Http::fake();
        $endpoint = $this->endpoint();
        $this->user = $this->createTeamMember('viewer');
        $this->actingAsApiUser();

        $this->postJson("/api/v1/webhooks/{$endpoint->id}/test")->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_returns_401_without_authentication(): void
    {
        $endpoint = $this->endpoint();

        $this->postJson("/api/v1/webhooks/{$endpoint->id}/test")->assertUnauthorized();
    }
}
