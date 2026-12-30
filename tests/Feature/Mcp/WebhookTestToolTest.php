<?php

namespace Tests\Feature\Mcp;

use App\Domain\Shared\Models\Team;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Mcp\Tools\Compact\WebhookManageTool;
use App\Mcp\Tools\Webhook\WebhookTestTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Tests\TestCase;

class WebhookTestToolTest extends TestCase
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
        app()->instance('mcp.team_id', $this->team->id);
        RateLimiter::clear('webhook-test:'.$this->team->id);
    }

    private function endpoint(?string $teamId = null): WebhookEndpoint
    {
        return WebhookEndpoint::create([
            'team_id' => $teamId ?? $this->team->id,
            'name' => 'Partner',
            'url' => 'https://partner.test/webhook',
            'secret' => 'very-secret-value',
            'events' => ['*'],
            'is_active' => true,
            'retry_config' => ['max_retries' => 3],
        ]);
    }

    private function callTool(string $id): Response
    {
        return app()->call([app(WebhookTestTool::class), 'handle'], [
            'request' => new Request(['webhook_id' => $id]),
        ]);
    }

    public function test_returns_the_status_without_secret_or_response_body(): void
    {
        Http::fake(['*' => Http::response('private-response-body', 200)]);

        $response = $this->callTool($this->endpoint()->id);
        $text = (string) $response->content();

        $this->assertFalse($response->isError());
        $this->assertTrue(json_decode($text, true)['ok']);
        $this->assertSame(200, json_decode($text, true)['http_status']);
        $this->assertStringNotContainsString('very-secret-value', $text);
        $this->assertStringNotContainsString('private-response-body', $text);
    }

    public function test_another_teams_endpoint_is_not_found(): void
    {
        Http::fake();
        $other = Team::factory()->create(['owner_id' => User::factory()->create()->id]);

        $response = $this->callTool($this->endpoint($other->id)->id);

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('NOT_FOUND', (string) $response->content());
        Http::assertNothingSent();
    }

    public function test_reports_resource_exhausted_when_limited(): void
    {
        Http::fake(['*' => Http::response()]);
        $endpoint = $this->endpoint();

        for ($i = 0; $i < 10; $i++) {
            $this->callTool($endpoint->id);
        }

        $response = $this->callTool($endpoint->id);

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('RESOURCE_EXHAUSTED', (string) $response->content());
        $this->assertStringContainsString('retry_after_ms', (string) $response->content());
    }

    public function test_compact_tool_test_action_reaches_the_same_tool(): void
    {
        Http::fake(['*' => Http::response()]);
        $compact = app(WebhookManageTool::class);

        $this->assertSame(WebhookTestTool::class, $compact->actionToolClass('test'));

        $response = $compact->handle(new Request(['action' => 'test', 'webhook_id' => $this->endpoint()->id]));

        $this->assertFalse($response->isError());
        $this->assertSame(200, json_decode((string) $response->content(), true)['http_status']);
    }
}
