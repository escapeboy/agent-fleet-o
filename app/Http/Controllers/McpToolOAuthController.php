<?php

namespace App\Http\Controllers;

use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\McpOAuthClient;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * MCP-spec OAuth sign-in for remote MCP HTTP tools.
 */
class McpToolOAuthController extends Controller
{
    /**
     * Discover the authorization server, register the client if needed and
     * redirect the user to the authorization page.
     */
    public function connect(Request $request, Tool $tool, McpOAuthClient $client): RedirectResponse
    {
        Gate::authorize('edit-content');

        /** @var User $user */
        $user = $request->user();
        $teamId = $user->current_team_id;

        // Platform tools and other teams' tools are never connected from here.
        if (! $teamId || $tool->team_id !== $teamId) {
            abort(404);
        }

        if ($tool->type !== ToolType::McpHttp || empty($tool->transport_config['url'])) {
            return redirect()->route('tools.show', $tool)
                ->with('error', 'OAuth is only available for remote MCP (HTTP) tools with a URL.');
        }

        try {
            $metadata = $client->discover($tool);
            $url = $client->beginAuthorization($tool, (string) $teamId, (string) $user->getKey(), $metadata);
        } catch (\Throwable $e) {
            Log::warning('McpToolOAuthController: connect failed', [
                'tool_id' => $tool->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->route('tools.show', $tool)
                ->with('error', 'OAuth connection failed: '.strip_tags(mb_substr($e->getMessage(), 0, 300)));
        }

        return redirect()->away($url);
    }

    /**
     * Handle the authorization server callback and store the tokens.
     */
    public function callback(Request $request, McpOAuthClient $client): RedirectResponse
    {
        $error = $request->query('error');

        if ($error) {
            $description = strip_tags(mb_substr((string) ($request->query('error_description') ?? $error), 0, 200));

            return redirect()->route('tools.index')
                ->with('error', "Authorization denied: {$description}");
        }

        $code = $request->query('code');
        $state = $request->query('state');

        if (! is_string($code) || $code === '' || ! is_string($state) || $state === '') {
            return redirect()->route('tools.index')
                ->with('error', 'Missing authorization code or state parameter.');
        }

        /** @var User $user */
        $user = $request->user();

        try {
            $tool = $client->exchangeCode($state, $code, $user->current_team_id ? (string) $user->current_team_id : null);
        } catch (\Throwable $e) {
            return redirect()->route('tools.index')
                ->with('error', 'OAuth connection failed: '.strip_tags(mb_substr($e->getMessage(), 0, 300)));
        }

        return redirect()->route('tools.show', $tool)
            ->with('message', 'OAuth connected.');
    }
}
