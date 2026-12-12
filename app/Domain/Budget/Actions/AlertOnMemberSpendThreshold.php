<?php

namespace App\Domain\Budget\Actions;

use App\Domain\Budget\Services\MemberSpendLimit;
use App\Domain\Shared\Services\NotificationService;
use App\Domain\Webhook\Listeners\SendWebhookOnBudgetWarning;
use App\Models\GlobalSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AlertOnMemberSpendThreshold
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly MemberSpendLimit $limits,
    ) {}

    /**
     * Warn the member and the team's owners/admins once per calendar month
     * when the member's month-to-date spend reaches the alert threshold of
     * their monthly cap.
     */
    public function execute(string $teamId, string $userId): bool
    {
        $cap = $this->limits->capFor($teamId, $userId);
        if ($cap === null) {
            return false;
        }

        $spent = $this->limits->monthToDateSpend($teamId, $userId);
        $threshold = (float) GlobalSetting::get('budget_alert_threshold_pct', 80);
        $pctUsed = ($spent / $cap) * 100;

        if ($pctUsed < $threshold) {
            return false;
        }

        // Claim the warning atomically so only one is sent per calendar month.
        $monthStart = now()->startOfMonth();
        $claimed = DB::table('team_user')
            ->where('team_id', $teamId)
            ->where('user_id', $userId)
            ->where(function ($q) use ($monthStart) {
                $q->whereNull('budget_warned_at')
                    ->orWhere('budget_warned_at', '<', $monthStart);
            })
            ->update(['budget_warned_at' => now()]);

        if ($claimed === 0) {
            return false;
        }

        $recipientIds = $this->recipientIds($teamId, $userId);

        $member = User::find($userId);
        $memberName = $member !== null ? (string) $member->name : $userId;
        $pctRounded = (int) round($pctUsed);
        $url = '/team';
        $resetsAt = now()->startOfMonth()->addMonth()->toIso8601String();

        app(SendWebhookOnBudgetWarning::class)->send($teamId, 'member', [
            'user_id' => $userId,
            'pct_used' => round($pctUsed, 1),
            'spent' => $spent,
            'cap' => $cap,
            'threshold_pct' => $threshold,
            'resets_at' => $resetsAt,
            'url' => $url,
        ]);

        foreach ($recipientIds as $recipientId) {
            $this->notifications->notify(
                userId: $recipientId,
                teamId: $teamId,
                type: 'member.budget.warning',
                title: 'Member Spend Warning',
                body: sprintf(
                    '%s has used %d%% of their monthly spend cap (%d/%d credits). Their runs stop at 100%% unless the cap is raised.',
                    $memberName,
                    $pctRounded,
                    $spent,
                    $cap,
                ),
                actionUrl: $url,
                data: [
                    'user_id' => $userId,
                    'pct_used' => round($pctUsed, 1),
                    'spent' => $spent,
                    'cap' => $cap,
                    'threshold_pct' => $threshold,
                    'resets_at' => $resetsAt,
                    'url' => $url,
                ],
            );
        }

        Log::info('AlertOnMemberSpendThreshold: Member spend warning', [
            'team_id' => $teamId,
            'user_id' => $userId,
            'pct_used' => round($pctUsed, 1),
            'recipients' => count($recipientIds),
        ]);

        return true;
    }

    /**
     * The member plus the team's owners and admins, deduplicated.
     *
     * @return list<string>
     */
    private function recipientIds(string $teamId, string $userId): array
    {
        $managerIds = DB::table('team_user')
            ->where('team_id', $teamId)
            ->whereIn('role', ['owner', 'admin'])
            ->pluck('user_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        return array_values(array_unique([$userId, ...$managerIds]));
    }
}
