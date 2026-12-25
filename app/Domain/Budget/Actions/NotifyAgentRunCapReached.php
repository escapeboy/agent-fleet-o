<?php

namespace App\Domain\Budget\Actions;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Services\NotificationService;

class NotifyAgentRunCapReached
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly AlertOnAgentBudgetThreshold $budgetAlert,
    ) {}

    /**
     * Tell the agent's owner (or the team's owners/admins) that the run cap is
     * reached. Agent::claimRun() decides when this is due.
     */
    public function execute(Agent $agent): void
    {
        if ($agent->team_id === null) {
            return;
        }

        $used = $agent->effectiveRunCount();
        $cap = (int) $agent->run_cap;
        $windowHours = $agent->runCapWindowHours();
        $resetsAt = $agent->runCapResetsAt()?->toIso8601String();
        $url = '/agents/'.$agent->id;

        foreach ($this->budgetAlert->recipientIds($agent) as $userId) {
            $this->notifications->notify(
                userId: $userId,
                teamId: $agent->team_id,
                type: 'agent.run_cap.reached',
                title: 'Agent Run Cap Reached',
                body: sprintf(
                    'Agent "%s" has used %d of %d runs in its %d-hour window. New runs are refused until %s.',
                    $agent->name,
                    $used,
                    $cap,
                    $windowHours,
                    $resetsAt,
                ),
                actionUrl: $url,
                data: [
                    'agent_id' => $agent->id,
                    'agent_name' => $agent->name,
                    'runs_used' => $used,
                    'cap' => $cap,
                    'window_hours' => $windowHours,
                    'resets_at' => $resetsAt,
                    'url' => $url,
                ],
            );
        }
    }
}
