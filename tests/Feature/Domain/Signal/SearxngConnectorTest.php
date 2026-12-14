<?php

namespace Tests\Feature\Domain\Signal;

use App\Domain\Shared\Models\Team;
use App\Domain\Signal\Connectors\SearxngConnector;
use App\Models\GlobalSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SearxngConnectorTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->team = Team::factory()->create();

        config(['services.ssrf.validate_host' => true]);

        Http::fake([
            '*/search*' => Http::response([
                'results' => [
                    ['title' => 'First', 'url' => 'https://example.org/one', 'content' => 'one', 'engine' => 'test', 'score' => 1.0],
                    ['title' => 'Second', 'url' => 'https://example.org/two', 'content' => 'two', 'engine' => 'test', 'score' => 0.5],
                ],
            ]),
        ]);
    }

    /**
     * @return array<int, mixed>
     */
    private function pollUrl(string $url): array
    {
        return app(SearxngConnector::class)->poll([
            '_team_id' => $this->team->id,
            'url' => $url,
            'query' => 'fleet agents',
        ]);
    }

    public function test_poll_allows_operator_configured_internal_instance(): void
    {
        config(['services.searxng.url' => 'http://10.0.0.5:8080']);

        $signals = $this->pollUrl('http://10.0.0.5:8080/');

        $this->assertCount(2, $signals);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && str_starts_with($request->url(), 'http://10.0.0.5:8080/search'));
    }

    public function test_poll_allows_configured_docker_hostname_without_dns(): void
    {
        config(['services.searxng.url' => 'http://searxng:8080']);

        $signals = $this->pollUrl('http://searxng:8080');

        $this->assertCount(2, $signals);
    }

    public function test_poll_prefers_global_setting_url(): void
    {
        config(['services.searxng.url' => 'http://10.0.0.9:8080']);
        GlobalSetting::set('searxng_url', 'http://10.0.0.7:8080');

        $signals = $this->pollUrl('http://10.0.0.7:8080');

        $this->assertCount(2, $signals);
    }

    public function test_poll_uses_operator_url_instead_of_tenant_path_on_internal_instance(): void
    {
        config(['services.searxng.url' => 'http://10.0.0.5:8080']);

        $signals = $this->pollUrl('http://10.0.0.5:8080/admin/delete?x=1#');

        $this->assertCount(2, $signals);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'http://10.0.0.5:8080/search?'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/admin'));
    }

    public function test_poll_rejects_other_private_host(): void
    {
        config(['services.searxng.url' => 'http://10.0.0.5:8080']);

        $this->assertSame([], $this->pollUrl('http://10.0.0.6:8080'));
        Http::assertNothingSent();
    }

    public function test_poll_rejects_configured_host_on_different_port_or_scheme(): void
    {
        config(['services.searxng.url' => 'http://10.0.0.5:8080']);

        $this->assertSame([], $this->pollUrl('http://10.0.0.5:6379'));
        $this->assertSame([], $this->pollUrl('https://10.0.0.5:8080'));
        Http::assertNothingSent();
    }

    public function test_poll_rejects_private_host_when_nothing_configured(): void
    {
        config(['services.searxng.url' => null]);

        $this->assertSame([], $this->pollUrl('http://10.0.0.5:8080'));
        Http::assertNothingSent();
    }

    public function test_poll_rejection_logs_actionable_hint_when_nothing_configured(): void
    {
        config(['services.searxng.url' => null]);
        $log = Log::spy();

        $this->assertSame([], $this->pollUrl('http://10.0.0.5:8080'));
        Http::assertNothingSent();
        $log->shouldHaveReceived('warning')->withArgs(
            fn ($message, $context = []) => str_contains((string) $message, 'SEARXNG_URL')
                && ($context['configured'] ?? null) === false
                && ($context['host'] ?? null) === '10.0.0.5',
        )->once();
    }

    public function test_poll_rejection_on_port_mismatch_logs_exact_origin_hint(): void
    {
        config(['services.searxng.url' => 'http://10.0.0.5:8080']);
        $log = Log::spy();

        $this->assertSame([], $this->pollUrl('http://10.0.0.5:6379'));
        Http::assertNothingSent();
        $log->shouldHaveReceived('warning')->withArgs(
            fn ($message, $context = []) => str_contains((string) $message, 'match its scheme, host and port exactly')
                && ($context['configured'] ?? null) === true
                && ($context['url'] ?? null) === 'http://10.0.0.5:6379',
        )->once();
    }

    public function test_blank_global_setting_falls_back_to_env_url(): void
    {
        config(['services.searxng.url' => 'http://10.0.0.5:8080']);
        GlobalSetting::set('searxng_url', '  ');

        $signals = $this->pollUrl('http://10.0.0.5:8080');

        $this->assertCount(2, $signals);
    }

    public function test_poll_http_failure_still_logs_generic_poll_failed(): void
    {
        config(['services.searxng.url' => 'http://10.0.0.5:8080']);
        Http::fake(fn () => throw new ConnectionException('boom'));
        $log = Log::spy();

        $this->assertSame([], $this->pollUrl('http://10.0.0.5:8080'));
        $log->shouldHaveReceived('warning')->withArgs(
            fn ($message, $context = []) => $message === 'SearxngConnector: poll failed',
        )->once();
    }

    public function test_poll_allows_public_host(): void
    {
        config(['services.searxng.url' => null]);

        $signals = $this->pollUrl('http://8.8.8.8');

        $this->assertCount(2, $signals);
    }
}
