<?php

namespace App\Domain\Tool\Services;

use App\Domain\Shared\Services\SsrfGuard;
use App\Domain\Tool\Models\Tool;
use App\Support\McpEndpointUrl;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * OAuth 2.1 client for remote MCP HTTP servers (MCP authorization spec).
 *
 * Discovery: WWW-Authenticate resource_metadata → RFC 9728 protected-resource
 * metadata → RFC 8414 authorization-server metadata. Registers itself via RFC 7591
 * dynamic client registration when no client_id is stored, signs in with PKCE S256
 * and keeps the tokens in the tool's encrypted credentials['oauth'].
 */
class McpOAuthClient
{
    public const STATUS_CONNECTED = 'connected';

    public const STATUS_NEEDS_RECONNECT = 'needs_reconnect';

    /** Refresh the access token when it expires within this many seconds. */
    public const REFRESH_LEEWAY_SECONDS = 60;

    private const STATE_CACHE_PREFIX = 'mcp_oauth_state:';

    private const STATE_TTL_MINUTES = 10;

    private const TIMEOUT = 15;

    public function __construct(
        private readonly SsrfGuard $ssrfGuard,
    ) {}

    /**
     * Discover the authorization server of the tool's MCP server.
     *
     * @return array{issuer: string, authorization_endpoint: string, token_endpoint: string, registration_endpoint: string|null, scope: string|null, resource: string}
     */
    public function discover(Tool $tool): array
    {
        $mcpUrl = $this->mcpUrl($tool);
        $this->assertSafeUrl($mcpUrl);

        $resourceMetadataUrl = null;
        try {
            $response = $this->http()
                ->withHeaders(['Accept' => 'application/json, text/event-stream'])
                ->post($mcpUrl, [
                    'jsonrpc' => '2.0',
                    'method' => 'initialize',
                    'params' => [
                        'protocolVersion' => '2025-06-18',
                        'capabilities' => new \stdClass,
                        'clientInfo' => ['name' => 'FleetQ', 'version' => '1.0'],
                    ],
                    'id' => 1,
                ]);

            if ($response->status() === 401) {
                $resourceMetadataUrl = $this->resourceMetadataFromHeader(
                    $response->toPsrResponse()->getHeaderLine('WWW-Authenticate'),
                );
            }
        } catch (ConnectionException) {
            // Discovery continues with the well-known locations.
        }

        $origin = $this->origin($mcpUrl);
        $path = rtrim((string) parse_url($mcpUrl, PHP_URL_PATH), '/');

        $candidates = array_filter([
            $resourceMetadataUrl,
            $path !== '' ? $origin.'/.well-known/oauth-protected-resource'.$path : null,
            $origin.'/.well-known/oauth-protected-resource',
        ]);

        $resourceMetadata = null;
        foreach (array_unique($candidates) as $candidate) {
            $resourceMetadata = $this->getJson($candidate);
            if ($resourceMetadata !== null) {
                break;
            }
        }

        $authServers = is_array($resourceMetadata['authorization_servers'] ?? null)
            ? array_values(array_filter($resourceMetadata['authorization_servers'], 'is_string'))
            : [];
        // 2025-03-26 spec: without protected-resource metadata the MCP origin is the authorization server.
        $issuer = rtrim($authServers[0] ?? $origin, '/');
        $this->assertSafeUrl($issuer);

        $metadata = null;
        foreach ($this->authorizationServerMetadataUrls($issuer) as $candidate) {
            $metadata = $this->getJson($candidate);
            if ($metadata !== null) {
                break;
            }
        }

        if ($metadata === null) {
            throw new \RuntimeException("Could not find OAuth authorization server metadata for {$issuer}.");
        }

        $authorizationEndpoint = $metadata['authorization_endpoint'] ?? null;
        $tokenEndpoint = $metadata['token_endpoint'] ?? null;
        if (! is_string($authorizationEndpoint) || $authorizationEndpoint === '' || ! is_string($tokenEndpoint) || $tokenEndpoint === '') {
            throw new \RuntimeException('The OAuth authorization server metadata has no authorization_endpoint or token_endpoint.');
        }
        $this->assertSafeUrl($authorizationEndpoint);
        $this->assertSafeUrl($tokenEndpoint);

        $methods = $metadata['code_challenge_methods_supported'] ?? null;
        if (is_array($methods) && ! in_array('S256', $methods, true)) {
            throw new \RuntimeException('The OAuth authorization server does not support PKCE S256.');
        }

        $registration = $metadata['registration_endpoint'] ?? null;
        $scopes = $resourceMetadata['scopes_supported'] ?? $metadata['scopes_supported'] ?? null;

        return [
            'issuer' => $issuer,
            'authorization_endpoint' => $authorizationEndpoint,
            'token_endpoint' => $tokenEndpoint,
            'registration_endpoint' => is_string($registration) && $registration !== '' ? $registration : null,
            'scope' => is_array($scopes) && $scopes !== [] ? implode(' ', array_filter($scopes, 'is_string')) : null,
            'resource' => $this->canonicalResource($mcpUrl),
        ];
    }

    /**
     * Reuse the stored client_id or register a new public client (RFC 7591).
     *
     * @param  array<string, mixed>  $metadata  Result of discover()
     * @return array{client_id: string, client_secret: string|null}
     */
    public function ensureClient(Tool $tool, array $metadata): array
    {
        $oauth = $this->oauth($tool);
        if (is_string($oauth['client_id'] ?? null) && $oauth['client_id'] !== '') {
            return [
                'client_id' => $oauth['client_id'],
                'client_secret' => is_string($oauth['client_secret'] ?? null) ? $oauth['client_secret'] : null,
            ];
        }

        $registrationEndpoint = $metadata['registration_endpoint'] ?? null;
        if (! is_string($registrationEndpoint) || $registrationEndpoint === '') {
            throw new \RuntimeException('The OAuth server does not support dynamic client registration and no client_id is stored for this tool.');
        }

        $this->assertSafeUrl($registrationEndpoint);
        $response = $this->http()->post($registrationEndpoint, [
            'client_name' => 'FleetQ',
            'redirect_uris' => [route('tools.oauth.callback')],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ]);

        $clientId = $response->json('client_id');
        if (! $response->successful() || ! is_string($clientId) || $clientId === '') {
            throw new \RuntimeException("OAuth client registration failed (HTTP {$response->status()}).");
        }

        $clientSecret = $response->json('client_secret');
        $client = [
            'client_id' => $clientId,
            'client_secret' => is_string($clientSecret) && $clientSecret !== '' ? $clientSecret : null,
        ];

        $this->persist($tool, $client);

        return $client;
    }

    /**
     * Store a one-time, team-bound state and return the authorization URL.
     *
     * @param  array<string, mixed>  $metadata  Result of discover()
     */
    public function beginAuthorization(Tool $tool, string $teamId, string $userId, array $metadata): string
    {
        $client = $this->ensureClient($tool, $metadata);

        $state = Str::random(40);
        $codeVerifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
        $redirectUri = route('tools.oauth.callback');

        Cache::put(self::STATE_CACHE_PREFIX.$state, [
            'tool_id' => $tool->id,
            'team_id' => $teamId,
            'user_id' => $userId,
            'code_verifier' => $codeVerifier,
            'redirect_uri' => $redirectUri,
            'authorization_endpoint' => $metadata['authorization_endpoint'],
            'token_endpoint' => $metadata['token_endpoint'],
            'resource' => $metadata['resource'],
        ], now()->addMinutes(self::STATE_TTL_MINUTES));

        $params = [
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'resource' => $metadata['resource'],
        ];

        if (! empty($metadata['scope'])) {
            $params['scope'] = $metadata['scope'];
        }

        $endpoint = (string) $metadata['authorization_endpoint'];

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').http_build_query($params);
    }

    /**
     * Complete the flow: check the state, exchange the code and store the tokens.
     */
    public function exchangeCode(string $state, string $code, ?string $authenticatedTeamId): Tool
    {
        $payload = Cache::pull(self::STATE_CACHE_PREFIX.$state);
        if (! is_array($payload)) {
            throw new \RuntimeException('Invalid or expired OAuth state. Please start the connection again.');
        }

        if ($authenticatedTeamId === null || ($payload['team_id'] ?? null) !== $authenticatedTeamId) {
            throw new \RuntimeException('OAuth state does not belong to your current team.');
        }

        $tool = Tool::withoutGlobalScopes()
            ->where('team_id', $authenticatedTeamId)
            ->find($payload['tool_id'] ?? null);
        if (! $tool instanceof Tool) {
            throw new \RuntimeException('The tool for this OAuth connection no longer exists.');
        }

        $oauth = $this->oauth($tool);
        $clientId = $oauth['client_id'] ?? null;
        if (! is_string($clientId) || $clientId === '') {
            throw new \RuntimeException('No OAuth client is registered for this tool.');
        }

        $tokenEndpoint = (string) $payload['token_endpoint'];
        $params = array_filter([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $payload['redirect_uri'],
            'client_id' => $clientId,
            'client_secret' => $oauth['client_secret'] ?? null,
            'code_verifier' => $payload['code_verifier'],
            'resource' => $payload['resource'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $this->assertSafeUrl($tokenEndpoint);
        $response = $this->http()->asForm()->acceptJson()->post($tokenEndpoint, $params);

        $accessToken = $response->json('access_token');
        if (! $response->successful() || ! is_string($accessToken) || $accessToken === '') {
            throw new \RuntimeException('Token exchange failed: '.$this->describeError($response));
        }

        $this->persist($tool, array_merge($this->tokenFields($response, null), [
            'token_endpoint' => $tokenEndpoint,
            'authorization_endpoint' => $payload['authorization_endpoint'] ?? null,
            'resource' => $payload['resource'] ?? null,
            'status' => self::STATUS_CONNECTED,
            'last_error' => null,
            'connected_at' => now()->toIso8601String(),
        ]));

        return $tool;
    }

    /**
     * Refresh the access token. Returns false when it failed.
     * A rejected refresh (4xx) marks the tool as needing re-connection.
     */
    public function refresh(Tool $tool): bool
    {
        $seenRefreshToken = $this->oauth($tool)['refresh_token'] ?? null;

        try {
            return Cache::lock('mcp_oauth_refresh:'.$tool->id, 30)
                ->block(20, fn () => $this->refreshLocked($tool, $seenRefreshToken));
        } catch (LockTimeoutException) {
            $fresh = Tool::withoutGlobalScopes()->find($tool->id);

            return $fresh instanceof Tool && ! $this->expiresSoon($this->oauth($fresh), self::REFRESH_LEEWAY_SECONDS);
        }
    }

    /**
     * A usable access token, refreshed first when it expires within 60 seconds.
     * Null when the tool has no OAuth tokens or needs re-connection.
     */
    public function validAccessToken(Tool $tool): ?string
    {
        $oauth = $this->oauth($tool);
        $accessToken = $oauth['access_token'] ?? null;

        if (! is_string($accessToken) || $accessToken === '') {
            return null;
        }

        if (($oauth['status'] ?? null) === self::STATUS_NEEDS_RECONNECT) {
            return null;
        }

        if (! $this->expiresSoon($oauth, self::REFRESH_LEEWAY_SECONDS)) {
            return $accessToken;
        }

        if (! $this->refresh($tool)) {
            return null;
        }

        $token = $this->oauth($tool)['access_token'] ?? null;

        return is_string($token) && $token !== '' ? $token : null;
    }

    public function lastError(Tool $tool): ?string
    {
        $error = $this->oauth($tool)['last_error'] ?? null;

        return is_string($error) && $error !== '' ? $error : null;
    }

    /**
     * @param  array<string, mixed>  $oauth
     */
    public function expiresSoon(array $oauth, int $withinSeconds): bool
    {
        $expiresAt = $oauth['expires_at'] ?? null;
        if (! is_string($expiresAt) || $expiresAt === '') {
            return false;
        }

        try {
            return Carbon::parse($expiresAt)->lte(now()->addSeconds($withinSeconds));
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function oauth(Tool $tool): array
    {
        $oauth = ((array) ($tool->credentials ?? []))['oauth'] ?? [];

        return is_array($oauth) ? $oauth : [];
    }

    private function refreshLocked(Tool $tool, mixed $seenRefreshToken): bool
    {
        $fresh = Tool::withoutGlobalScopes()->find($tool->id);
        if (! $fresh instanceof Tool) {
            return false;
        }

        $oauth = $this->oauth($fresh);
        $refreshToken = $oauth['refresh_token'] ?? null;

        // Another worker rotated the token while we waited for the lock.
        if (is_string($refreshToken) && $refreshToken !== $seenRefreshToken
            && ($oauth['status'] ?? null) === self::STATUS_CONNECTED) {
            $this->syncInMemory($tool, (array) $fresh->credentials);

            return true;
        }

        $tokenEndpoint = $oauth['token_endpoint'] ?? null;
        $clientId = $oauth['client_id'] ?? null;
        if (! is_string($refreshToken) || $refreshToken === '' || ! is_string($tokenEndpoint) || ! is_string($clientId)) {
            $this->markNeedsReconnect($tool, 'No refresh token is stored. Connect with OAuth again.');

            return false;
        }

        $params = array_filter([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $clientId,
            'client_secret' => $oauth['client_secret'] ?? null,
            'resource' => $oauth['resource'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        try {
            $this->assertSafeUrl($tokenEndpoint);
            $response = $this->http()->asForm()->acceptJson()->post($tokenEndpoint, $params);
        } catch (ConnectionException $e) {
            $this->persist($tool, ['last_error' => 'Token refresh failed: '.Str::limit(strip_tags($e->getMessage()), 200)]);

            return false;
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->markNeedsReconnect($tool, 'Token refresh failed: '.Str::limit(strip_tags($e->getMessage()), 200));

            return false;
        }

        $accessToken = $response->json('access_token');
        if ($response->successful() && is_string($accessToken) && $accessToken !== '') {
            $this->persist($tool, array_merge($this->tokenFields($response, $refreshToken), [
                'status' => self::STATUS_CONNECTED,
                'last_error' => null,
            ]));

            return true;
        }

        $message = 'Token refresh failed: '.$this->describeError($response);

        if ($response->clientError()) {
            $this->markNeedsReconnect($tool, $message);
        } else {
            // Server errors may be temporary: keep the connection, record the error.
            $this->persist($tool, ['last_error' => $message]);
        }

        return false;
    }

    private function markNeedsReconnect(Tool $tool, string $message): void
    {
        $this->persist($tool, [
            'status' => self::STATUS_NEEDS_RECONNECT,
            'last_error' => $message,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function tokenFields(Response $response, ?string $previousRefreshToken): array
    {
        $refreshToken = $response->json('refresh_token');
        $expiresIn = $response->json('expires_in');

        return [
            'access_token' => (string) $response->json('access_token'),
            'refresh_token' => is_string($refreshToken) && $refreshToken !== '' ? $refreshToken : $previousRefreshToken,
            'expires_at' => is_numeric($expiresIn) ? now()->addSeconds((int) $expiresIn)->toIso8601String() : null,
            'token_type' => is_string($response->json('token_type')) ? $response->json('token_type') : 'Bearer',
        ];
    }

    /**
     * Merge changes into credentials['oauth'] of a fresh copy; other credential keys stay.
     *
     * @param  array<string, mixed>  $changes
     */
    private function persist(Tool $tool, array $changes): void
    {
        $fresh = Tool::withoutGlobalScopes()->find($tool->id);
        if (! $fresh instanceof Tool) {
            throw new \RuntimeException('The tool no longer exists.');
        }

        $credentials = (array) ($fresh->credentials ?? []);
        $oauth = is_array($credentials['oauth'] ?? null) ? $credentials['oauth'] : [];
        $credentials['oauth'] = array_merge($oauth, $changes);

        $fresh->update(['credentials' => $credentials]);
        $this->syncInMemory($tool, $credentials);
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function syncInMemory(Tool $tool, array $credentials): void
    {
        $tool->setAttribute('credentials', $credentials);
        $tool->syncOriginalAttribute('credentials');
    }

    private function describeError(Response $response): string
    {
        $error = $response->json('error');
        $description = $response->json('error_description');
        $detail = is_string($error) ? $error : '';
        if (is_string($description) && $description !== '') {
            $detail .= ($detail !== '' ? ': ' : '').$description;
        }

        return 'HTTP '.$response->status().($detail !== '' ? ' ('.Str::limit(strip_tags($detail), 200).')' : '');
    }

    private function http(): PendingRequest
    {
        return Http::timeout(self::TIMEOUT)
            ->connectTimeout(5)
            ->withoutRedirecting();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getJson(string $url): ?array
    {
        $this->assertSafeUrl($url);

        try {
            $response = $this->http()->acceptJson()->get($url);
        } catch (ConnectionException) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $data = $response->json();

        return is_array($data) ? $data : null;
    }

    /**
     * @return list<string>
     */
    private function authorizationServerMetadataUrls(string $issuer): array
    {
        $origin = $this->origin($issuer);
        $path = rtrim((string) parse_url($issuer, PHP_URL_PATH), '/');

        if ($path === '') {
            return [
                $origin.'/.well-known/oauth-authorization-server',
                $origin.'/.well-known/openid-configuration',
            ];
        }

        return [
            $origin.'/.well-known/oauth-authorization-server'.$path,
            $origin.'/.well-known/openid-configuration'.$path,
            $origin.$path.'/.well-known/openid-configuration',
        ];
    }

    private function resourceMetadataFromHeader(string $header): ?string
    {
        if ($header === '') {
            return null;
        }

        if (preg_match('/resource_metadata\s*=\s*"([^"]+)"/i', $header, $m)
            || preg_match('/resource_metadata\s*=\s*([^\s,]+)/i', $header, $m)) {
            return $m[1];
        }

        return null;
    }

    private function mcpUrl(Tool $tool): string
    {
        $url = $tool->transport_config['url'] ?? null;
        if (! is_string($url) || $url === '') {
            throw new \RuntimeException('This tool has no MCP server URL.');
        }

        return McpEndpointUrl::normalize(rtrim($url, '/'));
    }

    /**
     * RFC 8707 resource indicator: the MCP endpoint without fragment, lower-case scheme and host.
     */
    private function canonicalResource(string $mcpUrl): string
    {
        $parts = parse_url($mcpUrl);
        $resource = $this->origin($mcpUrl).rtrim((string) ($parts['path'] ?? ''), '/');

        return isset($parts['query']) ? $resource.'?'.$parts['query'] : $resource;
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return "{$scheme}://{$host}{$port}";
    }

    /**
     * https only (http allowed for localhost), no credentials in the URL, and the
     * SSRF guard when host validation is on (same rule as CustomEndpointUrlValidator).
     */
    private function assertSafeUrl(string $url): void
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            throw new \InvalidArgumentException('Invalid OAuth URL.');
        }

        if (! empty($parts['user']) || ! empty($parts['pass'])) {
            throw new \InvalidArgumentException('OAuth URLs must not contain credentials.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) $parts['host'], '[]'));
        $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.localhost');

        if ($scheme !== 'https' && ! ($scheme === 'http' && $isLocal)) {
            throw new \InvalidArgumentException('OAuth URLs must use https.');
        }

        if (config('services.ssrf.validate_host', false)) {
            $this->ssrfGuard->assertPublicUrl($url);
        }
    }
}
