<?php

use App\Http\Controllers\OAuthRevokeController;
use App\Http\Middleware\McpTeamBinding;
use App\Http\Middleware\NegotiateMcpProtocol;
use App\Http\Middleware\RequireMcpScopeForOAuthTokens;
use App\Http\Middleware\ResolveMcpAgentEndpoint;
use App\Http\Middleware\SentryMcpToolTagMiddleware;
use App\Http\Middleware\ThrottleFailedTokenAuth;
use App\Mcp\Servers\AgentFleetServer;
use App\Mcp\Servers\CompactMcpServer;
use App\Mcp\Servers\SingleAgentServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Laravel\Mcp\Server\Registrar;

// OAuth2 discovery + dynamic client registration (RFC 8414, RFC 7591)
// Must be registered before the MCP web route so the /.well-known/* routes resolve first.
//
// NOTE: We do NOT use Mcp::oauthRoutes() because it has a bug where
// `authorization_servers` is set to the protected resource URL instead of
// the issuer URL. This breaks Claude.ai's OAuth discovery chain.
// See: https://github.com/laravel/mcp/issues — authorization_servers must be
// [url('/')] (the issuer), NOT [url('/mcp')] (the protected resource).

Registrar::ensureMcpScope();

// RFC 9728 — OAuth 2.0 Protected Resource Metadata
// authorization_servers MUST point to the issuer (OAuth server root), not the MCP endpoint.
Route::get('/.well-known/oauth-protected-resource/{path?}', fn (?string $path = '') => response()->json([
    'resource' => url('/'.ltrim($path ?? '', '/')),
    'authorization_servers' => [url('/')],
    'bearer_methods_supported' => ['header'],
    'scopes_supported' => ['mcp:use'],
]))->where('path', '.*')->name('mcp.oauth.protected-resource');

// RFC 8414 — OAuth 2.0 Authorization Server Metadata
Route::get('/.well-known/oauth-authorization-server/{path?}', fn (?string $path = '') => response()->json([
    'issuer' => url('/'),
    'authorization_endpoint' => route('passport.authorizations.authorize'),
    'token_endpoint' => route('passport.token'),
    'registration_endpoint' => url('oauth/register'),
    'revocation_endpoint' => url('oauth/revoke'),
    'response_types_supported' => ['code'],
    'grant_types_supported' => ['authorization_code', 'refresh_token'],
    'code_challenge_methods_supported' => ['S256'],
    'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post'],
    'scopes_supported' => ['mcp:use'],
    'client_id_metadata_document_supported' => true,
    // Auth.md agent registration discovery — advertises that an agent can
    // self-provision a client here rather than waiting on a human.
    'agent_auth' => [
        // Points at the auth.md document itself — that is what the Auth.md
        // standard means by "skill", not an Agent Skills artifact.
        'skill' => url('/auth.md'),
        'register_uri' => url('oauth/register'),
        'revocation_uri' => url('oauth/revoke'),
        'methods' => [
            [
                'type' => 'oauth_dynamic_client_registration',
                'spec' => 'https://www.rfc-editor.org/rfc/rfc7591',
                'register_uri' => url('oauth/register'),
                'authorization_endpoint' => route('passport.authorizations.authorize'),
                'token_endpoint' => route('passport.token'),
                'grant_types_supported' => ['authorization_code', 'refresh_token'],
                'code_challenge_methods_supported' => ['S256'],
                'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post'],
                'scopes_supported' => ['mcp:use'],
                'credential_types_supported' => ['oauth_access_token', 'oauth_refresh_token'],
            ],
        ],
    ],
]))->where('path', '.*')->name('mcp.oauth.authorization-server');

// RFC 7591 — Dynamic Client Registration
// Rate limited to 20 requests per hour per IP.
Route::post('oauth/register', OAuthRegisterController::class)
    ->middleware('throttle:20,60');

// RFC 7009 — OAuth 2.0 Token Revocation
// Always returns 200, even for invalid/unknown tokens (per spec).
Route::post('oauth/revoke', OAuthRevokeController::class)
    ->middleware('throttle:120,1');

// Compact MCP endpoint (HTTP/SSE) — 33 consolidated tools for remote clients (Claude.ai, Glama).
// Each tool supports multiple actions via "action" parameter, delegating to original tools.
//
// Multi-guard auth: tries Sanctum (personal access tokens minted at Settings →
// API Tokens) first, then Passport OAuth tokens. Sanctum is the common case for
// remote MCP clients that paste a Bearer token; Passport is used by browser
// OAuth flows. The `scope:mcp:use` guard only fires for Passport tokens — Sanctum
// tokens are validated by their team-scoping ability inside the server's
// BootstrapsMcpAuth trait.
//
// NegotiateMcpProtocol runs first so both the stateless 2026-07-28 format and
// the legacy initialize/session format are served from the same endpoint.
Mcp::web('/mcp', CompactMcpServer::class)
    ->middleware([ThrottleFailedTokenAuth::class, NegotiateMcpProtocol::class, 'auth:sanctum,passport', RequireMcpScopeForOAuthTokens::class, McpTeamBinding::class, SentryMcpToolTagMiddleware::class]);

// Full MCP endpoint (HTTP/SSE) — all 670+ tools for power users and clients without tool limits
Mcp::web('/mcp/full', AgentFleetServer::class)
    ->middleware([ThrottleFailedTokenAuth::class, NegotiateMcpProtocol::class, 'auth:sanctum,passport', RequireMcpScopeForOAuthTokens::class, McpTeamBinding::class, SentryMcpToolTagMiddleware::class]);

// Per-agent MCP endpoint — one run_<agent-slug> tool for a single agent. Off by
// default: ResolveMcpAgentEndpoint returns 404 unless the agent has
// mcp_endpoint_enabled on and belongs to the caller's team. The UUID check lives
// in that middleware: a whereUuid() constraint on this POST route would turn a
// bad id into 405 (from the package's GET route) instead of 404.
Mcp::web('/mcp/agents/{agent}', SingleAgentServer::class)
    ->middleware([ThrottleFailedTokenAuth::class, NegotiateMcpProtocol::class, 'auth:sanctum,passport', RequireMcpScopeForOAuthTokens::class, McpTeamBinding::class, ResolveMcpAgentEndpoint::class, SentryMcpToolTagMiddleware::class]);

// Local MCP server (stdio) — for CLI agents like Codex, Claude Code (no tool limit)
Mcp::local('agent-fleet', AgentFleetServer::class);

// Compact stdio server — 33 consolidated tools, used by the Glama Docker image
// and any remote-tool-cap client (Claude.ai) that mounts the Dockerfile build.
Mcp::local('compact', CompactMcpServer::class);
