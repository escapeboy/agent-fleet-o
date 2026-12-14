<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Infrastructure\Observability\Prometheus\PrometheusRegistry;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Prometheus\CollectorRegistry;
use Prometheus\Storage\InMemory;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

class PrometheusMetricsEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['observability.prometheus.enabled' => true]);
    }

    private function bindFailingRegistry(): void
    {
        $store = new class extends InMemory
        {
            public function collect(bool $sortMetrics = true): array
            {
                throw new RuntimeException('store unreachable');
            }
        };

        $registry = new PrometheusRegistry(app('config'));
        $property = new ReflectionProperty(PrometheusRegistry::class, 'registry');
        $property->setValue($registry, new CollectorRegistry($store));

        $this->app->instance(PrometheusRegistry::class, $registry);
    }

    private function internalGet(): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get('/metrics');
    }

    public function test_returns_200_prometheus_text_with_storage_up_1_for_internal_caller(): void
    {
        $response = $this->internalGet();

        $response->assertStatus(200);
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('fleetq_metrics_storage_up 1', $response->getContent());
    }

    public function test_storage_failure_returns_200_with_storage_up_0_instead_of_500(): void
    {
        $this->bindFailingRegistry();
        Log::spy();

        $response = $this->internalGet();

        $response->assertStatus(200);
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('fleetq_metrics_storage_up 0', $response->getContent());
        $this->assertStringNotContainsString('fleetq_metrics_storage_up 1', $response->getContent());
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $message === 'prometheus_metrics_storage_unavailable'
                && $context['exception'] === RuntimeException::class
                && $context['message'] === 'store unreachable');
    }

    public function test_disabled_prometheus_returns_404_and_does_not_touch_registry(): void
    {
        config(['observability.prometheus.enabled' => false]);
        $this->bindFailingRegistry();

        $this->internalGet()->assertStatus(404);
    }

    public function test_non_internal_caller_is_forbidden(): void
    {
        config(['observability.prometheus.metrics_allowed_ips' => '']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->get('/metrics')
            ->assertStatus(403);
    }
}
