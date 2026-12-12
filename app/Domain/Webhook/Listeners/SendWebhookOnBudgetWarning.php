<?php

namespace App\Domain\Webhook\Listeners;

use App\Domain\Webhook\Actions\SendWebhookAction;
use App\Domain\Webhook\Enums\WebhookEvent;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends budget.warning when an agent's credit cap or a member's monthly spend
 * cap crosses the alert threshold. Called by AlertOnAgentBudgetThreshold and
 * AlertOnMemberSpendThreshold after their once-per-period claim succeeds.
 */
class SendWebhookOnBudgetWarning
{
    public function __construct(
        private readonly SendWebhookAction $sendWebhook,
    ) {}

    /**
     * @param  'agent'|'member'  $scope
     * @param  array<string, mixed>  $data
     */
    public function send(string $teamId, string $scope, array $data): void
    {
        // The once-per-period claim may sit inside a caller's transaction; if it
        // rolls back the claim is undone, so only announce it once it commits.
        DB::afterCommit(function () use ($teamId, $scope, $data): void {
            try {
                $this->sendWebhook->execute(
                    event: WebhookEvent::BudgetWarning->value,
                    data: ['scope' => $scope] + $data,
                    teamId: $teamId,
                );
            } catch (Throwable $e) {
                // A webhook failure must never block the budget alert.
                report($e);
            }
        });
    }
}
