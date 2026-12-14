<?php

namespace App\Domain\Signal\Connectors;

use App\Domain\Shared\Services\SsrfGuard;
use App\Domain\Signal\Actions\IngestSignalAction;
use App\Domain\Signal\Contracts\InputConnectorInterface;
use App\Domain\Signal\Models\Signal;
use App\Models\GlobalSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Searxng self-hosted meta-search connector.
 *
 * Polls a Searxng instance for search results and ingests them as signals.
 * Searxng is a free, privacy-respecting meta-search engine that can be self-hosted
 * via Docker at zero per-query cost.
 *
 * Config keys:
 *   url         — Searxng instance base URL, e.g. http://searxng:8888 (required).
 *                 May point at the operator's own internal instance (GlobalSetting
 *                 'searxng_url' or services.searxng.url, exact scheme/host/port match);
 *                 any other private address is rejected when SSRF validation is on,
 *                 and a warning naming SEARXNG_URL / searxng_url is logged.
 *   query       — search query string (required for poll mode)
 *   categories  — array of Searxng categories (default: ['general'])
 *   engines     — comma-separated engine names to restrict search (default: '' = all active)
 *   language    — language code, e.g. 'en' (default: 'en')
 *   max_results — maximum results to ingest per poll cycle (default: 10)
 *   timeout     — HTTP request timeout in seconds (default: 15)
 *
 * @see https://github.com/searxng/searxng
 */
class SearxngConnector implements InputConnectorInterface
{
    public function __construct(
        private readonly IngestSignalAction $ingestAction,
        private readonly SsrfGuard $ssrfGuard,
    ) {}

    public function getDriverName(): string
    {
        return 'searxng';
    }

    /**
     * @return Signal[]
     */
    public function poll(array $config): array
    {
        $url = rtrim($config['url'] ?? '', '/');
        $query = $config['query'] ?? null;

        if (! $url || ! $query) {
            Log::warning('SearxngConnector: url and query are required', $config);

            return [];
        }

        $categories = implode(',', (array) ($config['categories'] ?? ['general']));
        $engines = $config['engines'] ?? '';
        $language = $config['language'] ?? 'en';
        $maxResults = min((int) ($config['max_results'] ?? 10), 100);
        $timeout = min((int) ($config['timeout'] ?? 15), 30);

        try {
            // poll() URL comes from user-configured connector bindings — must validate.
            // Only the exact operator-configured instance (same scheme, host and port)
            // is exempt, and then the operator's own URL is used so a tenant cannot
            // steer the request to another path, query or fragment on that host.
            $configured = $this->configuredInstanceUrl();
            $operatorUrl = $this->operatorInstanceUrlFor($url, $configured);

            if ($operatorUrl !== null) {
                $url = $operatorUrl;
            } else {
                try {
                    $this->ssrfGuard->assertPublicUrl($url);
                } catch (\InvalidArgumentException $e) {
                    Log::warning('SearxngConnector: URL rejected by SSRF guard. If this is a self-hosted SearXNG instance on an internal address, set SEARXNG_URL (or the searxng_url platform setting) to that instance; the signal source URL must match its scheme, host and port exactly.', [
                        'url' => $url,
                        'host' => parse_url($url, PHP_URL_HOST),
                        'configured' => $configured !== null,
                        'error' => $e->getMessage(),
                    ]);

                    return [];
                }
            }

            $params = array_filter([
                'q' => $query,
                'format' => 'json',
                'categories' => $categories,
                'engines' => $engines,
                'language' => $language,
            ]);

            $response = Http::timeout($timeout)->get("{$url}/search", $params);

            if (! $response->successful()) {
                Log::warning('SearxngConnector: request failed', [
                    'url' => $url,
                    'status' => $response->status(),
                ]);

                return [];
            }

            $data = $response->json();
            $results = $data['results'] ?? [];

            if (empty($results)) {
                return [];
            }

            return $this->ingestResults(
                array_slice($results, 0, $maxResults),
                $query,
                $categories,
                $config,
            );
        } catch (\Throwable $e) {
            Log::warning('SearxngConnector: poll failed', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Execute a one-off synchronous search and return raw results (no signal ingestion).
     *
     * Used by the SearxngSearchTool for agent-driven searches.
     *
     * The $instanceUrl is always operator-configured (GlobalSetting or env var),
     * never user-supplied, so the SSRF check is intentionally skipped here.
     * This allows internal Docker hostnames like http://searxng:8888 to work
     * in production without being blocked as RFC 1918 addresses.
     *
     * @return array<int, array{title: string, url: string, content: string, score: float, engine: string}>
     */
    public function search(string $instanceUrl, string $query, array $options = []): array
    {
        $url = rtrim($instanceUrl, '/');
        $categories = implode(',', (array) ($options['categories'] ?? ['general']));
        $engines = $options['engines'] ?? '';
        $language = $options['language'] ?? 'en';
        $maxResults = min((int) ($options['max_results'] ?? 5), 20);
        $timeout = min((int) ($options['timeout'] ?? 15), 30);

        try {
            // NOTE: assertPublicUrl() is intentionally NOT called here.
            // search() is always invoked with an operator-configured URL
            // (from GlobalSetting or SEARXNG_URL env var), which may be an
            // internal Docker hostname (RFC 1918). Calling SSRF guard here
            // would block legitimate production deployments.

            $params = array_filter([
                'q' => $query,
                'format' => 'json',
                'categories' => $categories,
                'engines' => $engines,
                'language' => $language,
            ]);

            $response = Http::timeout($timeout)->get("{$url}/search", $params);

            if (! $response->successful()) {
                return [];
            }

            $results = $response->json('results', []);

            return array_map(fn (array $r) => [
                'title' => $r['title'] ?? '',
                'url' => $r['url'] ?? '',
                'content' => $r['content'] ?? '',
                'score' => (float) ($r['score'] ?? 0),
                'engine' => $r['engine'] ?? '',
            ], array_slice($results, 0, $maxResults));
        } catch (\Throwable $e) {
            Log::warning('SearxngConnector: search failed', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    public function supports(string $driver): bool
    {
        return $driver === 'searxng';
    }

    /**
     * The operator-configured Searxng base URL without a trailing slash:
     * GlobalSetting 'searxng_url', else services.searxng.url (a blank setting
     * falls through to the env value). Null when neither is set.
     */
    private function configuredInstanceUrl(): ?string
    {
        foreach ([GlobalSetting::get('searxng_url'), config('services.searxng.url')] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return rtrim(trim($candidate), '/');
            }
        }

        return null;
    }

    /**
     * The operator-configured Searxng base URL when $url points at that
     * instance — same scheme, host and port — otherwise null. A missing port
     * defaults to 80 for http and 443 for https.
     */
    private function operatorInstanceUrlFor(string $url, ?string $configured): ?string
    {
        if ($configured === null) {
            return null;
        }

        $target = $this->normalizeOrigin($url);
        $operator = $this->normalizeOrigin($configured);

        return $target !== null && $operator !== null && $target === $operator
            ? $configured
            : null;
    }

    /**
     * @return array{0: string, 1: string, 2: int}|null
     */
    private function normalizeOrigin(string $url): ?array
    {
        $parts = parse_url($url);

        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? match ($scheme) {
            'http' => 80,
            'https' => 443,
            default => null,
        };

        if ($port === null) {
            return null;
        }

        return [$scheme, strtolower($parts['host']), (int) $port];
    }

    /**
     * @return Signal[]
     */
    private function ingestResults(array $results, string $query, string $categories, array $config): array
    {
        $signals = [];
        $tags = array_merge(
            ['search', 'searxng'],
            array_filter(explode(',', $categories)),
        );

        foreach ($results as $result) {
            $title = $result['title'] ?? '';
            $resultUrl = $result['url'] ?? '';
            $content = $result['content'] ?? '';

            if (empty($resultUrl)) {
                continue;
            }

            $body = trim($title ? "{$title}\n\n{$content}" : $content) ?: $resultUrl;

            try {
                $ingested = $this->ingestAction->execute(
                    sourceType: 'searxng',
                    sourceIdentifier: $resultUrl,
                    payload: [
                        'url' => $resultUrl,
                        'title' => $title,
                        'body' => $body,
                        'engine' => $result['engine'] ?? '',
                        'score' => $result['score'] ?? null,
                        'query' => $query,
                    ],
                    tags: $tags,
                    experimentId: $config['experiment_id'] ?? null,
                );

                if ($ingested) {
                    $signals[] = $ingested;
                }
            } catch (\Throwable $e) {
                Log::warning('SearxngConnector: failed to ingest result', [
                    'url' => $resultUrl,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $signals;
    }
}
