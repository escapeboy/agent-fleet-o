<?php

namespace App\Domain\Agent\Actions;

use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Audit\Services\OcsfMapper;
use DomainException;
use Illuminate\Support\Facades\DB;

class RestoreAgentAction
{
    /**
     * Bring back a deleted agent, disabled, if it is still inside the restore window.
     *
     * @throws DomainException
     */
    public function execute(Agent $agent, ?string $userId = null): Agent
    {
        return DB::transaction(function () use ($agent, $userId) {
            $locked = Agent::withoutGlobalScopes()
                ->where('id', $agent->id)
                ->where('team_id', $agent->team_id)
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof Agent
                || $locked->deleted_at === null
                || $locked->deleted_at->lt(now()->subDays(Agent::RESTORE_WINDOW_DAYS))) {
                throw new DomainException('This agent can no longer be restored.');
            }

            $previousStatus = $locked->status;

            $locked->status = AgentStatus::Disabled;
            $locked->restore();

            $ocsf = OcsfMapper::classify('agent.restored');
            AuditEntry::create([
                'team_id' => $locked->team_id,
                'user_id' => $userId,
                'event' => 'agent.restored',
                'ocsf_class_uid' => $ocsf['class_uid'],
                'ocsf_severity_id' => $ocsf['severity_id'],
                'subject_type' => Agent::class,
                'subject_id' => $locked->id,
                'properties' => [
                    'agent_name' => $locked->name,
                    'previous_status' => $previousStatus->value,
                ],
                'created_at' => now(),
            ]);

            return $locked;
        });
    }
}
