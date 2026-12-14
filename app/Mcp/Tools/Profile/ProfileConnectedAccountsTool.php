<?php

namespace App\Mcp\Tools\Profile;

use App\Domain\Shared\Models\UserSocialAccount;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
class ProfileConnectedAccountsTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'profile_connected_accounts';

    protected string $description = 'List social providers connected to the current user\'s account (Google, GitHub, LinkedIn, X, Apple).';

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): Response
    {
        $user = auth()->user();

        if (! $user) {
            return $this->permissionDeniedError('Not authenticated.');
        }

        $supportedProviders = ['google', 'github', 'linkedin-openid', 'x', 'apple'];

        $connected = $user->socialAccounts()->get()->keyBy('provider');

        $result = array_map(function ($provider) use ($connected) {
            /** @var UserSocialAccount|null $account */
            $account = $connected->get($provider);

            return [
                'provider' => $provider,
                'connected' => $account !== null,
                'identity' => $account->email ?? $account?->name,
                'connected_at' => $account?->created_at?->toIso8601String(),
            ];
        }, $supportedProviders);

        return Response::text(json_encode($result));
    }
}
