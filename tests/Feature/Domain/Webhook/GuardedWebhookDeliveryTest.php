<?php

namespace Tests\Feature\Domain\Webhook;

use App\Domain\Shared\Models\Team;
use App\Domain\Webhook\Actions\SendWebhookAction;
use App\Domain\Webhook\Jobs\GuardedCallWebhookJob;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Spatie\WebhookServer\CallWebhookJob;
use Spatie\WebhookServer\Events\WebhookCallFailedEvent;
use Spatie\WebhookServer\Events\WebhookCallSucceededEvent;
use Tests\TestCase;

/**
 * With the SSRF guard on, every delivery attempt re-checks the URL and does not
 * follow redirects. Only IP literals are used, because hostnames need DNS.
 */
class GuardedWebhookDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLIC_URL = 'https://203.0.113.10/hook';

    private Team $team;

    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ssrf.validate_host' => true]);

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    /**
     * Queue one delivery and return the job of the expected class.
     *
     * @param  class-string<CallWebhookJob>  $jobClass
     */
    private function send(string $url, string $jobClass = GuardedCallWebhookJob::class): CallWebhookJob
    {
        $endpoint = WebhookEndpoint::create([
            'team_id' => $this->team->id,
            'name' => 'Partner',
            'url' => $url,
            'secret' => 'shhh',
            'events' => ['*'],
            'is_active' => true,
            'retry_config' => ['max_retries' => 3],
        ]);

        /** @var QueueFake $queue */
        $queue = Queue::fake();
        app(SendWebhookAction::class)->execute('experiment.completed', ['id' => 'abc'], $endpoint->team_id);
        // So that a later send in the same test reaches only its own endpoint.
        $endpoint->forceDelete();

        $jobs = $queue->pushed($jobClass)->values();
        $this->assertCount(1, $jobs);

        return $jobs->first();
    }

    private function mockHttp(Response ...$responses): void
    {
        $stack = HandlerStack::create(new MockHandler(array_values($responses)));
        $stack->push(Middleware::history($this->history));

        app()->bind(Client::class, fn ($app, array $params) => new Client(
            ($params['config'] ?? []) + ['handler' => $stack],
        ));
    }

    public function test_queued_job_matches_the_stock_job(): void
    {
        $this->freezeTime();

        $guarded = $this->send(self::PUBLIC_URL);
        config(['services.ssrf.validate_host' => false]);
        $stock = $this->send(self::PUBLIC_URL, CallWebhookJob::class);

        $this->assertSame(CallWebhookJob::class, config('webhook-server.webhook_job'));

        foreach (['webhookUrl', 'payload', 'headers', 'tries', 'queue', 'requestTimeout', 'httpVerb'] as $property) {
            $this->assertSame($stock->{$property}, $guarded->{$property}, $property);
        }
        $this->assertArrayHasKey('Signature', $guarded->headers);
        $this->assertArrayHasKey('X-Fleetq-Signature', $guarded->headers);
    }

    public function test_internal_url_is_not_requested(): void
    {
        $job = $this->send('https://127.0.0.1/hook');
        $this->mockHttp(new Response(200));
        Event::fake([WebhookCallSucceededEvent::class, WebhookCallFailedEvent::class]);

        $job->handle();

        $this->assertCount(0, $this->history);
        Event::assertDispatched(WebhookCallFailedEvent::class);
        Event::assertNotDispatched(WebhookCallSucceededEvent::class);
    }

    public function test_public_url_is_delivered(): void
    {
        $job = $this->send(self::PUBLIC_URL);
        $this->mockHttp(new Response(200));
        Event::fake([WebhookCallSucceededEvent::class, WebhookCallFailedEvent::class]);

        $job->handle();

        $this->assertCount(1, $this->history);
        Event::assertDispatched(WebhookCallSucceededEvent::class);
    }

    public function test_redirect_is_not_followed(): void
    {
        $job = $this->send(self::PUBLIC_URL);
        $this->mockHttp(new Response(302, ['Location' => 'http://127.0.0.1/']), new Response(200));
        Event::fake([WebhookCallSucceededEvent::class, WebhookCallFailedEvent::class]);

        $job->handle();

        $this->assertCount(1, $this->history);
        Event::assertDispatched(WebhookCallFailedEvent::class);
        Event::assertNotDispatched(WebhookCallSucceededEvent::class);
    }
}
