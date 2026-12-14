<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Shared\Events\TeamMemberRemoved;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\TeamProviderCredential;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\TeamResource;
use App\Infrastructure\Auth\SanctumTokenIssuer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * @tags Team
 */
class TeamController extends Controller
{
    public function show(Request $request): TeamResource
    {
        $team = Team::withCount('users')->findOrFail($request->user()->current_team_id);

        return new TeamResource($team);
    }

    public function update(Request $request): TeamResource
    {
        Gate::authorize('manage-team');

        $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'settings' => ['sometimes', 'array'],
        ]);

        $team = Team::findOrFail($request->user()->current_team_id);

        $team->update($request->only(['name', 'settings']));

        return new TeamResource($team);
    }

    /**
     * @response 200 {"data": [{"id": "uuid", "name": "Alice", "email": "alice@example.com", "role": "owner", "joined_at": "2026-01-01T00:00:00.000000Z"}]}
     */
    public function members(Request $request): JsonResponse
    {
        $team = Team::findOrFail($request->user()->current_team_id);

        $members = $team->users->map(fn ($user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->pivot->role,
            'joined_at' => $user->pivot->created_at?->toISOString(),
        ]);

        return response()->json(['data' => $members]);
    }

    /**
     * @response 200 {"message": "Member removed."}
     * @response 403 {"message": "Cannot remove the team owner."}
     */
    public function removeMember(Request $request, string $userId): JsonResponse
    {
        Gate::authorize('manage-team');

        $team = Team::findOrFail($request->user()->current_team_id);

        if ($userId === $team->owner_id) {
            return response()->json(['message' => 'Cannot remove the team owner.'], 403);
        }

        $team->users()->detach($userId);

        event(new TeamMemberRemoved($team, $userId));

        return response()->json(['message' => 'Member removed.']);
    }

    /**
     * @response 200 {"data": [{"id": "uuid", "provider": "anthropic", "is_active": true, "created_at": "2026-01-01T00:00:00.000000Z"}]}
     */
    public function credentials(Request $request): JsonResponse
    {
        $credentials = TeamProviderCredential::where('team_id', $request->user()->current_team_id)
            ->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'provider' => $c->provider,
                'is_active' => $c->is_active,
                'created_at' => $c->created_at->toISOString(),
            ]);

        return response()->json(['data' => $credentials]);
    }

    /**
     * @response 201 {"data": {"id": "uuid", "provider": "anthropic", "is_active": true}}
     * @response 422 {"message": "Validation error.", "errors": {"provider": ["The provider field is required."]}}
     */
    public function storeCredential(Request $request): JsonResponse
    {
        $request->validate([
            'provider' => ['required', 'string', 'max:50'],
            'credentials' => ['required', 'array'],
            'credentials.api_key' => ['required', 'string'],
        ]);

        $credential = TeamProviderCredential::create([
            'team_id' => $request->user()->current_team_id,
            'provider' => $request->provider,
            'credentials' => $request->credentials,
            'is_active' => true,
        ]);

        return response()->json([
            'data' => [
                'id' => $credential->id,
                'provider' => $credential->provider,
                'is_active' => $credential->is_active,
            ],
        ], 201);
    }

    /**
     * @response 200 {"message": "Credential removed."}
     * @response 403 {"message": "This resource belongs to another team."}
     */
    public function deleteCredential(Request $request, TeamProviderCredential $credential): JsonResponse
    {
        if ($credential->team_id !== $request->user()->current_team_id) {
            abort(403, 'This resource belongs to another team.');
        }

        $credential->delete();

        return response()->json(['message' => 'Credential removed.']);
    }

    /**
     * @response 200 {"data": [{"id": 1, "name": "my-token", "abilities": ["*"], "last_used_at": "2026-02-24T10:00:00.000000Z", "created_at": "2026-01-01T00:00:00.000000Z", "expires_at": "2026-01-31T00:00:00.000000Z", "never_expires": false}]}
     */
    public function tokens(Request $request): JsonResponse
    {
        $tokens = $request->user()->sanctumTokens()->get()->map(fn ($token) => [
            'id' => $token->id,
            'name' => $token->name,
            'abilities' => $token->abilities,
            'last_used_at' => $token->last_used_at?->toISOString(),
            'created_at' => $token->created_at->toISOString(),
            'expires_at' => $token->expires_at?->toISOString(),
            'never_expires' => $token->expires_at === null,
        ]);

        return response()->json(['data' => $tokens]);
    }

    /**
     * Optional non-team abilities (owners/admins only): `sentry-fixes` and
     * `automation` (higher per-minute API rate limit).
     *
     * Lifetime: `expires_in_days` (1-3650) sets the expiry; `never_expires: true`
     * or `expires_in_days: null` creates a token that never expires. Default is
     * 30 days (sentry-fixes tokens: sentry_watchdog.fix_token_ttl_days).
     *
     * @response 201 {"data": {"token": "3|plaintext...", "name": "my-token", "expires_at": "2026-02-01T00:00:00.000000Z"}}
     * @response 403 {"message": "Only team owners and admins can issue a token with the automation ability.", "error": "forbidden"}
     * @response 422 {"message": "Validation error.", "errors": {"name": ["The name field is required."]}}
     */
    public function createToken(Request $request): JsonResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'abilities' => ['sometimes', 'array'],
            'expires_in_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.SanctumTokenIssuer::MAX_TTL_DAYS],
            'never_expires' => ['sometimes', 'boolean'],
        ]);

        // Force team-scoped ability — reject wildcard or foreign-team abilities.
        // Only two non-team abilities may be opted into, both by owners/admins:
        // `sentry-fixes` grants access to the external Sentry fix worker queue,
        // `automation` gives the token the higher per-minute 'api' rate limit.
        $teamAbility = 'team:'.$request->user()->current_team_id;
        $requested = $request->input('abilities', [$teamAbility]);
        $privileged = ['sentry-fixes', 'automation'];

        if (in_array('*', $requested, true) || array_diff($requested, [$teamAbility, ...$privileged])) {
            abort(422, 'Token abilities must be limited to the current team.');
        }

        $requestedPrivileged = array_values(array_intersect($privileged, $requested));

        if ($requestedPrivileged !== []) {
            $team = $request->user()->currentTeam;
            abort_unless(
                $team !== null && $team->memberRole($request->user())?->canManageTeam(),
                403,
                'Only team owners and admins can issue a token with the '.implode(' or ', $requestedPrivileged).' ability.',
            );
        }

        $abilities = array_values(array_unique(array_merge([$teamAbility], $requested)));

        // Lifetime: never_expires=true or an explicit expires_in_days=null means
        // no expiry; expires_in_days=N means N days; otherwise the default.
        if ($request->boolean('never_expires') || ($request->has('expires_in_days') && $request->input('expires_in_days') === null)) {
            $expiresAt = null;
        } elseif ($request->filled('expires_in_days')) {
            $expiresAt = SanctumTokenIssuer::expiresAtFromDays((int) $request->input('expires_in_days'));
        } else {
            $expiresAt = in_array('sentry-fixes', $abilities, true)
                ? now()->addDays(max(1, (int) config('sentry_watchdog.fix_token_ttl_days', 90)))
                : SanctumTokenIssuer::expiresAtFromDays(SanctumTokenIssuer::DEFAULT_TTL_DAYS);
        }

        $token = SanctumTokenIssuer::create($request->user(), $request->name, $abilities, $expiresAt);

        return response()->json([
            'data' => [
                'token' => $token->plainTextToken,
                'name' => $request->name,
                'expires_at' => $expiresAt?->toISOString(),
            ],
        ], 201);
    }

    /**
     * @response 200 {"message": "Token revoked."}
     */
    public function revokeToken(Request $request, string $tokenId): JsonResponse
    {
        $request->user()->sanctumTokens()->where('id', $tokenId)->delete();

        return response()->json(['message' => 'Token revoked.']);
    }

    /**
     * Rotate one of your own tokens: issues a new token with the same name,
     * abilities and lifetime, returns it once and revokes the old one.
     *
     * @response 201 {"data": {"id": 4, "token": "4|plaintext...", "name": "my-token", "abilities": ["team:uuid"], "expires_at": "2026-02-01T00:00:00.000000Z", "revoked_token_id": 3}}
     * @response 403 {"message": "Only team owners and admins can rotate this token."}
     * @response 404 {"message": "Not Found"}
     */
    public function rotateToken(Request $request, string $tokenId): JsonResponse
    {
        $user = $request->user();
        $old = $user->sanctumTokens()->whereKey($tokenId)->first();

        abort_if($old === null, 404);
        abort_unless(SanctumTokenIssuer::canRotate($user, $old), 403, 'Only team owners and admins can rotate this token.');

        $oldId = $old->getKey();
        $token = SanctumTokenIssuer::rotate($user, $old);
        $new = $token->accessToken;

        return response()->json([
            'data' => [
                'id' => $new->getKey(),
                'token' => $token->plainTextToken,
                'name' => $new->name,
                'abilities' => $new->abilities,
                'expires_at' => $new->expires_at?->toISOString(),
                'revoked_token_id' => $oldId,
            ],
        ], 201);
    }
}
