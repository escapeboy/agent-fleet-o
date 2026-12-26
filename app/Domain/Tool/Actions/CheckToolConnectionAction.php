<?php

namespace App\Domain\Tool\Actions;

use App\Domain\Credential\Services\SecretRedactor;
use App\Domain\Shared\Services\SsrfGuard;
use App\Domain\Tool\DTOs\ToolConnectionCheckResult;
use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\McpHttpClient;
use App\Domain\Tool\Services\McpOAuthClient;
use App\Domain\Tool\Services\ToolDefinitionPinner;
use App\Domain\Tool\Services\ToolErrorGuard;
use Illuminate\Support\Facades\Log;

/**
 * Checks that an HTTP MCP tool's server answers tools/list, stores the outcome on
 * the tool and syncs the definitions it returned.
 */
class CheckToolConnectionAction
{
    private const MAX_REASON_CHARS = 500;

    private const MIN_SECRET_CHARS = 6;

    /** OAuth metadata that is not secret and may be part of the reason itself. */
    private const PUBLIC_CREDENTIAL_KEYS = ['status', 'last_error', 'token_type', 'expires_at'];

    public function __construct(
        private readonly McpHttpClient $client,
        private readonly ToolDefinitionPinner $pinner,
        private readonly McpOAuthClient $oauthClient,
        private readonly SsrfGuard $ssrfGuard,
        private readonly SecretRedactor $redactor,
    ) {}

    public function execute(Tool $tool, ?float $timeoutSeconds = null): ToolConnectionCheckResult
    {
        if ($tool->type !== ToolType::McpHttp) {
            return new ToolConnectionCheckResult(false, 'Only HTTP MCP tools can be checked.');
        }

        $url = '';
        $headers = [];

        try {
            $url = (string) ($tool->transport_config['url'] ?? '');
            if ($url === '') {
                throw new \RuntimeException('No server URL is configured for this tool.');
            }

            // Platform tools are configured by operators and may use internal addresses.
            if (! $tool->isPlatformTool()) {
                $this->ssrfGuard->assertPublicUrl($url);
            }

            $headers = $this->buildHeaders($tool);
            $definitions = $this->client->listTools($url, $headers, $timeoutSeconds);
        } catch (\Throwable $e) {
            $reason = $this->redact($e->getMessage(), $tool, $url, $headers);

            $tool->update([
                'health_status' => 'unreachable',
                'last_health_check' => now(),
                'health_error' => $reason,
            ]);

            return new ToolConnectionCheckResult(false, $reason);
        }

        $tool->update([
            'health_status' => 'healthy',
            'last_health_check' => now(),
            'health_error' => null,
        ]);

        // A definition-sync failure says nothing about reachability.
        try {
            $outcome = $this->pinner->sync($tool, $definitions);
        } catch (\Throwable $e) {
            Log::warning('ToolHealthCheck: definition sync failed', [
                'tool_id' => $tool->id,
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);
            $outcome = null;
        }

        return new ToolConnectionCheckResult(true, definitionsOutcome: $outcome);
    }

    /**
     * Build auth headers from tool credentials/transport_config.
     *
     * @return array<string, string>
     */
    private function buildHeaders(Tool $tool): array
    {
        $headers = [];
        $config = $tool->transport_config ?? [];

        if (! empty($config['headers'])) {
            $headers = $config['headers'];
        }

        $creds = $tool->credentials ?? [];
        if (! empty($creds['api_key'])) {
            $headers['Authorization'] = 'Bearer '.$creds['api_key'];
        } elseif (! empty($creds['token'])) {
            $headers['Authorization'] = 'Bearer '.$creds['token'];
        } elseif (! empty($creds['bearer_token'])) {
            $headers['Authorization'] = 'Bearer '.$creds['bearer_token'];
        }

        if (! empty($creds['oauth']['access_token'])) {
            $accessToken = $this->oauthClient->validAccessToken($tool);

            if ($accessToken === null) {
                $reason = $this->oauthClient->lastError($tool) ?? 'the OAuth connection is no longer valid';

                throw new \RuntimeException("The tool needs to be re-connected via OAuth: {$reason}");
            }

            $headers = array_filter(
                $headers,
                fn ($key) => strcasecmp((string) $key, 'Authorization') !== 0,
                ARRAY_FILTER_USE_KEY,
            );
            $headers['Authorization'] = "Bearer {$accessToken}";
        }

        return $headers;
    }

    /**
     * @param  array<string, mixed>  $headers  Headers that were about to be sent
     */
    private function redact(string $message, Tool $tool, string $url, array $headers): string
    {
        try {
            $secrets = $this->knownSecrets($tool, $url, $headers);
            $message = str_replace($secrets, SecretRedactor::PLACEHOLDER, $message);
            $message = (string) preg_replace_callback(
                '#https?://[^\s"\'<>]+#i',
                fn (array $m): string => McpHttpClient::redactUrl($m[0]),
                $message,
            );
            $message = $this->redactor->redactString($message)->text;

            return ToolErrorGuard::capMessage(strip_tags($message), self::MAX_REASON_CHARS);
        } catch (\Throwable) {
            return SecretRedactor::FAILED;
        }
    }

    /**
     * Literal secret values of this tool, longest first so that a value containing
     * another one is replaced whole.
     *
     * @param  array<string, mixed>  $headers
     * @return list<string>
     */
    private function knownSecrets(Tool $tool, string $url, array $headers): array
    {
        $secrets = [];

        $credentials = (array) ($tool->credentials ?? []);
        array_walk_recursive($credentials, function (mixed $value, int|string $key) use (&$secrets): void {
            if (is_string($value) && ! in_array($key, self::PUBLIC_CREDENTIAL_KEYS, true)) {
                $secrets[] = $value;
            }
        });

        $configured = (array) ($tool->transport_config['headers'] ?? []);
        foreach ([...array_values($configured), ...array_values($headers)] as $value) {
            if (is_string($value)) {
                $secrets[] = $value;
                $secrets[] = (string) preg_replace('/^Bearer\s+/i', '', $value);
            }
        }

        $parts = parse_url($url) ?: [];
        $values = [$parts['pass'] ?? ''];
        foreach (explode('&', $parts['query'] ?? '') as $pair) {
            $values[] = explode('=', $pair, 2)[1] ?? '';
        }
        foreach ($values as $value) {
            $secrets[] = $value;
            $secrets[] = urldecode($value);
        }

        $secrets = array_values(array_unique(array_filter(
            $secrets,
            fn (string $secret): bool => strlen($secret) >= self::MIN_SECRET_CHARS,
        )));
        usort($secrets, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $secrets;
    }
}
