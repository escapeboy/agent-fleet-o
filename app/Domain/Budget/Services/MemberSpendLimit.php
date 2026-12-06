<?php

namespace App\Domain\Budget\Services;

use App\Domain\Agent\Models\AgentExecution;
use Illuminate\Support\Facades\DB;

/**
 * Optional per-member monthly spend cap, stored on the team_user pivot row.
 * Spend is the sum of cost_credits of agent runs the member started this
 * calendar month (agent_executions.triggered_by_user_id).
 */
class MemberSpendLimit
{
    public const ERROR_PREFIX = 'Your monthly spend limit for this team is reached';

    /**
     * The member's monthly cap in credits, or null when there is no cap.
     */
    public function capFor(string $teamId, string $userId): ?int
    {
        $cap = DB::table('team_user')
            ->where('team_id', $teamId)
            ->where('user_id', $userId)
            ->value('monthly_budget_cap_credits');

        if ($cap === null || (int) $cap <= 0) {
            return null;
        }

        return (int) $cap;
    }

    public function monthToDateSpend(string $teamId, string $userId): int
    {
        return (int) AgentExecution::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('triggered_by_user_id', $userId)
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('cost_credits');
    }

    /**
     * Set or clear (null / 0) the member's monthly cap.
     */
    public function setCap(string $teamId, string $userId, ?int $cap): void
    {
        DB::table('team_user')
            ->where('team_id', $teamId)
            ->where('user_id', $userId)
            ->update(['monthly_budget_cap_credits' => ($cap !== null && $cap > 0) ? $cap : null]);
    }

    /**
     * Null when the member may start a new run; otherwise the refusal message.
     */
    public function check(string $teamId, string $userId): ?string
    {
        $cap = $this->capFor($teamId, $userId);
        if ($cap === null) {
            return null;
        }

        $spent = $this->monthToDateSpend($teamId, $userId);
        if ($spent < $cap) {
            return null;
        }

        return self::ERROR_PREFIX.": {$spent} of {$cap} credits used. Ask the team owner to raise it or wait for next month.";
    }
}
