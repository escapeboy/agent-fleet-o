<?php

namespace App\Domain\Budget\Services;

use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Decides who may change an existing spending limit (agent/crew/experiment caps).
 * Only the team owner or an admin may; members, viewers and their tokens may not.
 */
final class BudgetCapPermission
{
    public const DENIED_MESSAGE = 'Only the team owner or an admin can change spending limits.';

    public static function canChange(?Authenticatable $user, ?string $teamId): bool
    {
        if (! $user instanceof User || $teamId === null || $teamId === '') {
            return false;
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if ($team === null) {
            return false;
        }

        if ($team->owner_id === $user->id) {
            return true;
        }

        return $team->users()
            ->where('users.id', $user->id)
            ->wherePivotIn('role', ['owner', 'admin'])
            ->exists();
    }
}
