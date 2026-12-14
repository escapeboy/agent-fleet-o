<?php

namespace App\Mcp\Tools\Shared;

use App\Infrastructure\Auth\SanctumTokenIssuer;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
class ApiTokenManageTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'api_token_manage';

    protected string $description = 'Manage Sanctum API tokens for the current user. List active tokens, create a new token (returned ONCE, never again), revoke a token by ID, or rotate a token by ID (issues a new token with the same name, abilities and lifetime, returned ONCE, and revokes the old one).';

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()
                ->description('Action to perform: list, create, revoke, rotate')
                ->enum(['list', 'create', 'revoke', 'rotate'])
                ->required(),
            'name' => $schema->string()
                ->description('Token name/label (required for create action)'),
            'token_id' => $schema->integer()
                ->description('Token ID to revoke or rotate (required for revoke and rotate actions)'),
            'expires_in_days' => $schema->integer()
                ->min(1)
                ->description('Create action: days until the token expires (1-'.SanctumTokenIssuer::MAX_TTL_DAYS.'). Leave unset for the 90-day default.'),
            'never_expires' => $schema->boolean()
                ->description('Create action: true creates a token that never expires.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $user = Auth::user();

        if (! $user) {
            return $this->permissionDeniedError('Not authenticated.');
        }

        $action = $request->get('action');

        return match ($action) {
            'list' => $this->listTokens($user),
            'create' => $this->createToken($user, $request),
            'revoke' => $this->revokeToken($user, $request),
            'rotate' => $this->rotateToken($user, $request),
            default => $this->invalidArgumentError("Unknown action: {$action}"),
        };
    }

    private function listTokens($user): Response
    {
        $tokens = $user->sanctumTokens()
            ->get(['id', 'name', 'last_used_at', 'expires_at', 'created_at'])
            ->map(fn ($t) => [
                'id' => $t->id,
                'name' => $t->name,
                'last_used_at' => $t->last_used_at?->toIso8601String(),
                'expires_at' => $t->expires_at?->toIso8601String(),
                'never_expires' => $t->expires_at === null,
                'created_at' => $t->created_at->toIso8601String(),
            ]);

        return Response::text(json_encode([
            'count' => $tokens->count(),
            'tokens' => $tokens->toArray(),
        ]));
    }

    private function createToken($user, Request $request): Response
    {
        $name = $request->get('name');

        if (! $name) {
            return $this->invalidArgumentError('name is required for create action.');
        }

        $days = $request->get('expires_in_days');

        if ($days !== null && (! is_numeric($days) || (int) $days != $days || (int) $days < 1 || (int) $days > SanctumTokenIssuer::MAX_TTL_DAYS)) {
            return $this->invalidArgumentError('expires_in_days must be an integer between 1 and '.SanctumTokenIssuer::MAX_TTL_DAYS.'.');
        }

        $expiresAt = match (true) {
            filter_var($request->get('never_expires', false), FILTER_VALIDATE_BOOLEAN) => null,
            $days !== null => SanctumTokenIssuer::expiresAtFromDays((int) $days),
            default => SanctumTokenIssuer::expiresAtFromDays(90),
        };

        $abilities = $user->is_super_admin ? ['*'] : ['team:'.$user->current_team_id];
        $token = SanctumTokenIssuer::create($user, $name, $abilities, $expiresAt);

        // The plaintext token is returned only once and must not be logged
        return Response::text(json_encode([
            'success' => true,
            'token_id' => $token->accessToken->id,
            'name' => $name,
            'token' => $token->plainTextToken,
            'expires_at' => $expiresAt?->toIso8601String(),
            'never_expires' => $expiresAt === null,
            'warning' => 'This token will not be shown again. Store it securely.',
        ]));
    }

    private function rotateToken($user, Request $request): Response
    {
        $tokenId = $request->get('token_id');

        if (! $tokenId) {
            return $this->invalidArgumentError('token_id is required for rotate action. Use the list action to find token IDs.');
        }

        $old = $user->sanctumTokens()->whereKey($tokenId)->first();

        if (! $old) {
            return $this->notFoundError('token', (string) $tokenId);
        }

        if (! SanctumTokenIssuer::canRotate($user, $old)) {
            return $this->permissionDeniedError('Only team owners and admins can rotate this token.');
        }

        $oldId = $old->getKey();
        $token = SanctumTokenIssuer::rotate($user, $old);
        $new = $token->accessToken;

        // The plaintext token is returned only once and must not be logged
        return Response::text(json_encode([
            'success' => true,
            'token_id' => $new->getKey(),
            'name' => $new->name,
            'token' => $token->plainTextToken,
            'expires_at' => $new->expires_at?->toIso8601String(),
            'never_expires' => $new->expires_at === null,
            'revoked_token_id' => $oldId,
            'warning' => 'This token will not be shown again. Store it securely.',
        ]));
    }

    private function revokeToken($user, Request $request): Response
    {
        $tokenId = $request->get('token_id');

        if (! $tokenId) {
            return $this->invalidArgumentError('token_id is required for revoke action. Use the list action to find token IDs.');
        }

        $deleted = $user->sanctumTokens()->where('id', $tokenId)->delete();

        if (! $deleted) {
            return $this->notFoundError('token', $tokenId);
        }

        return Response::text(json_encode([
            'success' => true,
            'token_id' => $tokenId,
            'message' => "Token {$tokenId} has been revoked.",
        ]));
    }
}
