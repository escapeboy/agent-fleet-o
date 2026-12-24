<?php

namespace App\Domain\Crew\Enums;

/** Why a crew run was stopped by the budget check before one of its jobs ran. */
enum CrewBudgetBlockReason: string
{
    case ExperimentBudgetExceeded = 'experiment_budget_exceeded';
    case TeamCreditsExhausted = 'team_credits_exhausted';

    public function notificationTitle(): string
    {
        return match ($this) {
            self::ExperimentBudgetExceeded => 'Crew run stopped: experiment budget exceeded',
            self::TeamCreditsExhausted => 'Crew run stopped: out of credits',
        };
    }

    public function errorMessage(): string
    {
        return match ($this) {
            self::ExperimentBudgetExceeded => 'The linked experiment has spent its budget cap, so this crew run was stopped. Raise the experiment budget.',
            self::TeamCreditsExhausted => 'The team has no credits left, so this crew run was stopped. Add credits.',
        };
    }

    public function resumeRefusedMessage(): string
    {
        return match ($this) {
            self::ExperimentBudgetExceeded => 'The experiment budget cap is still spent. Raise it before resuming.',
            self::TeamCreditsExhausted => 'The team still has no credits. Add credits before resuming.',
        };
    }
}
