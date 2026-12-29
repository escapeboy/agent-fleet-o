<?php

declare(strict_types=1);

namespace App\Domain\Crew\Actions;

use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Audit\Services\OcsfMapper;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class EnableCrewRunShareAction
{
    public const DEFAULT_DAYS = 30;

    public const MAX_DAYS = 90;

    /** Whether the user's role in the run's team may create and revoke public links. */
    public static function canManage(User $user, string $teamId): bool
    {
        return Team::withoutGlobalScopes()->find($teamId)?->memberRole($user)?->canEdit() === true;
    }

    /**
     * Create a public read-only link to a finished run. Every call makes a new
     * token, so an earlier link stops working.
     *
     * @throws AuthorizationException
     * @throws InvalidCrewExecutionStateException
     * @throws InvalidArgumentException
     */
    public function execute(
        CrewExecution $execution,
        User $actor,
        int $expiresInDays = self::DEFAULT_DAYS,
        bool $showCosts = false,
    ): CrewExecution {
        if (! self::canManage($actor, (string) $execution->getAttribute('team_id'))) {
            throw new AuthorizationException('You cannot share runs of this team.');
        }

        if ($expiresInDays < 1 || $expiresInDays > self::MAX_DAYS) {
            throw new InvalidArgumentException('The link must expire in 1 to '.self::MAX_DAYS.' days.');
        }

        return DB::transaction(function () use ($execution, $actor, $expiresInDays, $showCosts): CrewExecution {
            $current = CrewExecution::withoutGlobalScopes()
                ->whereKey($execution->id)
                ->lockForUpdate()
                ->firstOrFail();

            $status = $current->getAttribute('status');
            if (! $status instanceof CrewExecutionStatus || ! $status->isTerminal()) {
                throw new InvalidCrewExecutionStateException('Only finished runs can be shared.');
            }

            $expiresAt = now()->addDays($expiresInDays);

            $current->forceFill([
                'share_token' => bin2hex(random_bytes(32)),
                'share_expires_at' => $expiresAt,
                'share_config' => ['show_costs' => $showCosts],
            ])->save();

            $ocsf = OcsfMapper::classify('crew.execution_share_enabled');
            AuditEntry::create([
                'team_id' => $current->team_id,
                'user_id' => $actor->id,
                'event' => 'crew.execution_share_enabled',
                'ocsf_class_uid' => $ocsf['class_uid'],
                'ocsf_severity_id' => $ocsf['severity_id'],
                'subject_type' => CrewExecution::class,
                'subject_id' => $current->id,
                'properties' => [
                    'expires_at' => $expiresAt->toIso8601String(),
                    'show_costs' => $showCosts,
                ],
                'created_at' => now(),
            ]);

            return $current;
        });
    }
}
