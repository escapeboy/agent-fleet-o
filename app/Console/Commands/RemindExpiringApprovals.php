<?php

namespace App\Console\Commands;

use App\Domain\Approval\Actions\RemindApproversOfExpiringApprovalsAction;
use Illuminate\Console\Command;

class RemindExpiringApprovals extends Command
{
    protected $signature = 'approvals:remind-expiring';

    protected $description = 'Remind approvers of pending approvals that expire soon';

    public function handle(RemindApproversOfExpiringApprovalsAction $action): int
    {
        $reminded = $action->execute();

        $this->info("Sent reminders for {$reminded} expiring approval request(s).");

        return self::SUCCESS;
    }
}
