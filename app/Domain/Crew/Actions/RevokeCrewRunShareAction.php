<?php

declare(strict_types=1);

namespace App\Domain\Crew\Actions;

use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Audit\Services\OcsfMapper;
use App\Domain\Crew\Models\CrewExecution;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class RevokeCrewRunShareAction
{
    /**
     * Turn off the public link of a run, whatever its status. Does nothing when
     * there is no link.
     *
     * @throws AuthorizationException
     */
    public function execute(CrewExecution $execution, User $actor): void
    {
        if (! EnableCrewRunShareAction::canManage($actor, (string) $execution->getAttribute('team_id'))) {
            throw new AuthorizationException('You cannot share runs of this team.');
        }

        DB::transaction(function () use ($execution, $actor): void {
            $current = CrewExecution::withoutGlobalScopes()
                ->whereKey($execution->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($current->getAttribute('share_token') === null) {
                return;
            }

            $expiresAt = $current->getAttribute('share_expires_at');
            $config = $current->getAttribute('share_config');

            $current->forceFill([
                'share_token' => null,
                'share_expires_at' => null,
                'share_config' => null,
            ])->save();

            $ocsf = OcsfMapper::classify('crew.execution_share_revoked');
            AuditEntry::create([
                'team_id' => $current->team_id,
                'user_id' => $actor->id,
                'event' => 'crew.execution_share_revoked',
                'ocsf_class_uid' => $ocsf['class_uid'],
                'ocsf_severity_id' => $ocsf['severity_id'],
                'subject_type' => CrewExecution::class,
                'subject_id' => $current->id,
                'properties' => [
                    'expires_at' => $expiresAt?->toIso8601String(),
                    'show_costs' => ($config['show_costs'] ?? false) === true,
                ],
                'created_at' => now(),
            ]);
        });
    }
}
