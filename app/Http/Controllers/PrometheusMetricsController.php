<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Infrastructure\Observability\Prometheus\PrometheusRegistry;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Prometheus\RenderTextFormat;

/**
 * Renders the Prometheus text exposition format from the configured collector
 * registry. Mounted at `GET /metrics` behind the InternalNetworkOnly middleware
 * (see routes/web.php). Prometheus scrapes this endpoint every 15s by default.
 *
 * Never answers 5xx: returns 404 when `observability.prometheus.enabled` is
 * false, and when the metrics store cannot be read it logs a warning and
 * returns only `fleetq_metrics_storage_up 0`. A healthy scrape ends with
 * `fleetq_metrics_storage_up 1`.
 *
 * Content-Type: `text/plain; version=0.0.4` per the
 * [Prometheus exposition format](https://prometheus.io/docs/instrumenting/exposition_formats/).
 */
final class PrometheusMetricsController extends Controller
{
    public function __invoke(PrometheusRegistry $registry): Response
    {
        if (! config('observability.prometheus.enabled', true)) {
            abort(404);
        }

        $help = "# HELP fleetq_metrics_storage_up Whether the metrics store was readable for this scrape.\n"
            ."# TYPE fleetq_metrics_storage_up gauge\n";

        try {
            $renderer = new RenderTextFormat;
            $output = $renderer->render($registry->registry()->getMetricFamilySamples())
                .$help."fleetq_metrics_storage_up 1\n";
        } catch (\Throwable $e) {
            Log::warning('prometheus_metrics_storage_unavailable', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
            $output = $help."fleetq_metrics_storage_up 0\n";
        }

        return new Response(
            content: $output,
            status: 200,
            headers: [
                'Content-Type' => RenderTextFormat::MIME_TYPE,
                'Cache-Control' => 'no-cache, no-store',
            ],
        );
    }
}
