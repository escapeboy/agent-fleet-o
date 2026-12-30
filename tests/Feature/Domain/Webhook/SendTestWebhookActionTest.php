<?php

namespace Tests\Feature\Domain\Webhook;

use App\Domain\Shared\Models\Team;
use App\Domain\Webhook\Actions\SendTestWebhookAction;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class SendTestWebhookActionTest extends TestCase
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
        $this->actingAs($user);
        RateLimiter::clear('webhook-test:'.$this->team->id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeEndpoint(array $overrides = []): WebhookEndpoint
    {
        /** @var array<model-property<WebhookEndpoint>, mixed> $attributes */
        $attributes = array_merge([
            'team_id' => $this->team->id,
            'name' => 'Partner',
            'url' => 'https://partner.test/webhook',
            'secret' => 'shhh',
            'events' => ['experiment.completed'],
            'is_active' => true,
            'retry_config' => ['max_retries' => 3],
        ], $overrides);

        return WebhookEndpoint::create($attributes);
    }

    private function sentRequest(): Request
    {
        Http::assertSentCount(1);

        return Http::recorded()[0][0];
    }

    public function test_sends_one_signed_test_event(): void
    {
        Http::fake(['*' => Http::response('ok', 204)]);

        $endpoint = $this->makeEndpoint();
        $result = app(SendTestWebhookAction::class)->execute($endpoint);

        $this->assertTrue($result->ok);
        $this->assertSame(204, $result->httpStatus);
        $this->assertNotNull($result->durationMs);
        $this->assertNull($result->retryAfterSeconds);

        $request = $this->sentRequest();
        $body = $request->body();
        $payload = json_decode($body, true);

        $this->assertSame('POST', $request->method());
        $this->assertSame('webhook.test', $payload['event']);
        $this->assertArrayHasKey('timestamp', $payload);
        $this->assertTrue($payload['data']['test']);
        $this->assertSame($endpoint->id, $payload['data']['endpoint_id']);
        $this->assertSame(['application/json'], $request->header('Content-Type'));
        $this->assertSame(['sha256='.hash_hmac('sha256', $body, 'shhh')], $request->header('X-Fleetq-Signature'));
        $this->assertSame([hash_hmac('sha256', $body, 'shhh')], $request->header('Signature'));
    }

    public function test_applies_signature_overrides_and_custom_headers(): void
    {
        Http::fake(['*' => Http::response()]);

        app(SendTestWebhookAction::class)->execute($this->makeEndpoint([
            'signature_header' => 'X-Custom-Sig',
            'signature_format' => '{hex}',
            'signature_algo' => 'sha512',
            'headers' => ['X-Partner' => 'abc', 'content-type' => 'application/vnd.partner+json'],
        ]));

        $request = $this->sentRequest();

        $this->assertSame([hash_hmac('sha512', $request->body(), 'shhh')], $request->header('X-Custom-Sig'));
        $this->assertSame(['abc'], $request->header('X-Partner'));
        $this->assertSame(['application/vnd.partner+json'], $request->header('Content-Type'));
        $this->assertFalse($request->hasHeader('X-Fleetq-Signature'));
    }

    public function test_sends_no_signature_without_a_secret(): void
    {
        Http::fake(['*' => Http::response()]);

        app(SendTestWebhookAction::class)->execute($this->makeEndpoint(['secret' => null]));

        $request = $this->sentRequest();
        $this->assertFalse($request->hasHeader('X-Fleetq-Signature'));
        $this->assertFalse($request->hasHeader('Signature'));
    }

    public function test_failing_receiver_leaves_the_endpoint_untouched_and_hides_the_body(): void
    {
        Http::fake(['*' => Http::response('private-response-body', 500)]);
        $endpoint = $this->makeEndpoint(['is_active' => false]);

        $result = app(SendTestWebhookAction::class)->execute($endpoint);

        $this->assertFalse($result->ok);
        $this->assertSame(500, $result->httpStatus);
        $this->assertStringNotContainsString('private-response-body', json_encode($result->toArray()));
        $this->assertSame(['ok', 'http_status', 'duration_ms', 'message'], array_keys($result->toArray()));
        $endpoint->refresh();
        $this->assertSame(0, (int) $endpoint->failure_count);
        $this->assertNull($endpoint->last_triggered_at);
    }

    public function test_redirect_is_reported_and_not_followed(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://elsewhere.test/'])]);

        $result = app(SendTestWebhookAction::class)->execute($this->makeEndpoint());

        $this->assertFalse($result->ok);
        $this->assertSame(302, $result->httpStatus);
        $this->assertStringContainsString('redirect', $result->message);
        Http::assertSentCount(1);
    }

    public function test_connection_error_returns_a_fixed_message(): void
    {
        Http::fake(fn () => throw new ConnectionException('failed for https://partner.test/webhook?token=abc'));

        $result = app(SendTestWebhookAction::class)->execute($this->makeEndpoint());

        $this->assertFalse($result->ok);
        $this->assertNull($result->httpStatus);
        $this->assertStringContainsString('Could not connect', $result->message);
        $this->assertStringNotContainsString('token=abc', $result->message);
    }

    public function test_internal_address_is_refused_when_the_guard_is_on(): void
    {
        config(['services.ssrf.validate_host' => true]);
        Http::fake();

        $result = app(SendTestWebhookAction::class)->execute($this->makeEndpoint(['url' => 'https://127.0.0.1/hook']));

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('not allowed', $result->message);
        Http::assertNothingSent();
    }

    public function test_limit_is_shared_by_all_endpoints_of_the_team(): void
    {
        Http::fake(['*' => Http::response()]);
        $first = $this->makeEndpoint();
        $second = $this->makeEndpoint();

        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue(app(SendTestWebhookAction::class)->execute($first)->ok);
        }

        $result = app(SendTestWebhookAction::class)->execute($second);

        $this->assertFalse($result->ok);
        $this->assertGreaterThan(0, $result->retryAfterSeconds);
        Http::assertSentCount(10);
    }
}
