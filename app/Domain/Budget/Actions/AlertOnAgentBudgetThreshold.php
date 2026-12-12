<?php

namespace App\Domain\Budget\Actions;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Services\NotificationService;
use App\Domain\Webhook\Listeners\SendWebhookOnBudgetWarning;
use App\Models\GlobalSetting;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class AlertOnAgentBudgetThreshold
{
    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * Warn the agent's owner (or the team's owners/admins) once per budget period
     * when spend reaches the alert threshold of the agent's credit cap.
     */
    public function execute(Agent $agent): bool
    {
        $cap = $agent->budget_cap_credits;
        if ($cap === null || $cap <= 0 || $agent->team_id === null) {
            return false;
        }

        $spent = $agent->effectiveBudgetSpentCredits();
        $threshold = (float) GlobalSetting::get('budget_alert_threshold_pct', 80);
        $pctUsed = ($spent / $cap) * 100;

        if ($pctUsed < $threshold) {
            return false;
        }

        // Claim the warning atomically so only one is sent per period (or ever, for a lifetime cap).
        $periodStart = $agent->currentBudgetPeriodStart();
        $claimed = Agent::withoutGlobalScopes()
            ->where('id', $agent->id)
            ->where(function ($q) use ($periodStart) {
                $q->whereNull('budget_warned_at');
                if ($periodStart !== null) {
                    $q->orWhere('budget_warned_at', '<', $periodStart);
                }
            })
            ->update(['budget_warned_at' => now()]);

        if ($claimed === 0) {
            return false;
        }

        $recipientIds = $this->recipientIds($agent);

        $period = $agent->budget_period ?? 'lifetime';
        $pctRounded = (int) round($pctUsed);
        $url = '/agents/'.$agent->id;
        $resetsAt = $agent->resetsAt()?->toIso8601String();

        app(SendWebhookOnBudgetWarning::class)->send($agent->team_id, 'agent', [
            'agent_id' => $agent->id,
            'agent_name' => $agent->name,
            'pct_used' => round($pctUsed, 1),
            'spent' => $spent,
            'cap' => $cap,
            'threshold_pct' => $threshold,
            'period' => $period,
            'resets_at' => $resetsAt,
            'url' => $url,
        ]);

        foreach ($recipientIds as $userId) {
            $this->notifications->notify(
                userId: $userId,
                teamId: $agent->team_id,
                type: 'agent.budget.warning',
                title: 'Agent Budget Warning',
                body: sprintf(
                    'Agent "%s" has used %d%% of its %s credit cap (%d/%d). Raise the cap or pause it before it stops.',
                    $agent->name,
                    $pctRounded,
                    $period,
                    $spent,
                    $cap,
                ),
                actionUrl: $url,
                data: [
                    'agent_id' => $agent->id,
                    'pct_used' => round($pctUsed, 1),
                    'spent' => $spent,
                    'cap' => $cap,
                    'period' => $period,
                    'resets_at' => $resetsAt,
                    'url' => $url,
                ],
            );
        }

        Log::info('AlertOnAgentBudgetThreshold: Agent budget warning', [
            'agent_id' => $agent->id,
            'pct_used' => round($pctUsed, 1),
            'recipients' => count($recipientIds),
        ]);

        return true;
    }

    /**
     * @return list<string>
     */
    private function recipientIds(Agent $agent): array
    {
        $ownerId = $agent->getAttribute('owner_user_id');
        if (is_string($ownerId) && $ownerId !== '' && User::whereKey($ownerId)->exists()) {
            return [$ownerId];
        }

        /** @var list<string> $ids */
        $ids = User::whereHas('teams', fn ($q) => $q->where('teams.id', $agent->team_id)
            ->whereIn('team_user.role', ['owner', 'admin']),
        )->pluck('id')->map(fn ($id) => (string) $id)->values()->all();

        return $ids;
    }
}
