<?php

namespace Tests\Feature\Domain\Webhook;

use App\Domain\Shared\Models\Team;
use App\Domain\Webhook\Actions\SendWebhookAction;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\WebhookServer\CallWebhookJob;
use Spatie\WebhookServer\WebhookCall;
use Tests\TestCase;

/**
 * The delivery result is recorded when the queued job finishes, not when it is
 * queued. The real job runs on the sync queue against a mocked HTTP client.
 */
class WebhookDeliveryResultTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://partner.test/webhook?token=private-token';

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ssrf.validate_host' => false]);

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    private function endpoint(int $maxRetries = 1, int $failures = 0, ?string $teamId = null): WebhookEndpoint
    {
        return WebhookEndpoint::create([
            'team_id' => $teamId ?? $this->team->id,
            'name' => 'Partner',
            'url' => self::URL,
            'secret' => 'shhh',
            'events' => ['*'],
            'is_active' => true,
            'retry_config' => ['max_retries' => $maxRetries],
            'failure_count' => $failures,
        ]);
    }

    private function mockHttp(Response|\Throwable ...$results): void
    {
        $stack = HandlerStack::create(new MockHandler(array_values($results)));

        app()->bind(Client::class, fn ($app, array $params) => new Client(
            ($params['config'] ?? []) + ['handler' => $stack],
        ));
    }

    private function send(): void
    {
        app(SendWebhookAction::class)->execute('experiment.completed', ['id' => 'abc'], $this->team->id);
    }

    private function fresh(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        return WebhookEndpoint::withoutGlobalScopes()->findOrFail($endpoint->id);
    }

    public function test_queuing_does_not_record_a_result(): void
    {
        Queue::fake();
        $endpoint = $this->endpoint(failures: 2);

        $this->send();

        $fresh = $this->fresh($endpoint);
        $this->assertSame(2, $fresh->failure_count);
        $this->assertNull($fresh->getAttribute('last_delivery_status'));
        $this->assertNotNull($fresh->last_triggered_at);
        Queue::assertPushed(
            CallWebhookJob::class,
            fn (CallWebhookJob $job) => ($job->meta['webhook_endpoint_id'] ?? null) === $endpoint->id,
        );
    }

    public function test_successful_delivery_clears_earlier_failures(): void
    {
        $endpoint = $this->endpoint(failures: 3);
        $this->mockHttp(new Response(200));

        $this->send();

        $fresh = $this->fresh($endpoint);
        $this->assertSame('succeeded', $fresh->getAttribute('last_delivery_status'));
        $this->assertSame(0, $fresh->failure_count);
        $this->assertNull($fresh->getAttribute('last_delivery_error'));
        $this->assertNotNull($fresh->getAttribute('last_delivery_at'));
    }

    public function test_final_failures_are_counted_without_the_response_body(): void
    {
        $endpoint = $this->endpoint();
        $this->mockHttp(new Response(500, [], 'private-response-body'), new Response(500));

        $this->send();

        $fresh = $this->fresh($endpoint);
        $this->assertSame('failed', $fresh->getAttribute('last_delivery_status'));
        $this->assertSame(1, $fresh->failure_count);
        $this->assertStringContainsString('HTTP 500', (string) $fresh->getAttribute('last_delivery_error'));
        $this->assertStringNotContainsString('private-response-body', (string) $fresh->getAttribute('last_delivery_error'));
        $this->assertNotNull($fresh->getAttribute('last_delivery_at'));

        $this->send();

        $this->assertSame(2, $this->fresh($endpoint)->failure_count);
    }

    public function test_attempt_that_will_be_retried_records_nothing(): void
    {
        $endpoint = $this->endpoint(maxRetries: 3, failures: 1);
        $this->mockHttp(new Response(500));

        $this->send();

        $fresh = $this->fresh($endpoint);
        $this->assertSame(1, $fresh->failure_count);
        $this->assertNull($fresh->getAttribute('last_delivery_status'));
    }

    public function test_connection_error_is_stored_without_the_url(): void
    {
        $endpoint = $this->endpoint();
        $this->mockHttp(new ConnectException(
            'Could not connect for '.self::URL.' '.str_repeat('x', 800),
            new Request('POST', self::URL),
        ));

        $this->send();

        $error = (string) $this->fresh($endpoint)->getAttribute('last_delivery_error');
        $this->assertStringContainsString('Could not connect', $error);
        $this->assertLessThanOrEqual(500, mb_strlen($error));
        $this->assertStringNotContainsString('partner.test/webhook', $error);
        $this->assertStringNotContainsString('private-token', $error);
    }

    public function test_result_without_a_known_endpoint_changes_nothing(): void
    {
        $kept = $this->endpoint(failures: 2);
        $deleted = $this->endpoint(failures: 2);
        $deleted->delete();
        $this->mockHttp(new Response(200), new Response(500), new Response(200), new Response(500));

        foreach ([[], [], ['webhook_endpoint_id' => $deleted->id], ['webhook_endpoint_id' => $deleted->id]] as $meta) {
            WebhookCall::create()->url(self::URL)->payload([])->meta($meta)->doNotSign()->maximumTries(1)->dispatch();
        }

        $this->assertSame(2, $this->fresh($kept)->failure_count);
        $this->assertNull($this->fresh($kept)->getAttribute('last_delivery_status'));
        $this->assertSame(2, $this->fresh($deleted)->failure_count);
        $this->assertNull($this->fresh($deleted)->getAttribute('last_delivery_status'));
    }

    public function test_result_is_recorded_only_on_its_own_endpoint(): void
    {
        $other = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        $foreign = $this->endpoint(teamId: $other->id);
        $own = $this->endpoint(failures: 2);
        $this->mockHttp(new Response(500));

        // The signed-in user is on another team, as TeamScope must not apply here.
        WebhookCall::create()->url(self::URL)->payload([])
            ->meta(['webhook_endpoint_id' => $foreign->id])
            ->doNotSign()->maximumTries(1)->dispatch();

        $this->assertSame(1, $this->fresh($foreign)->failure_count);
        $this->assertSame(2, $this->fresh($own)->failure_count);
        $this->assertNull($this->fresh($own)->getAttribute('last_delivery_status'));
    }
}
