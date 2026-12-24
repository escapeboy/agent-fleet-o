<?php

namespace App\Jobs\Middleware;

use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Crew\Actions\FailCrewExecutionForBudgetAction;
use App\Domain\Crew\Enums\CrewBudgetBlockReason;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Experiment\Models\Experiment;
use Closure;
use Illuminate\Support\Facades\Log;

class CheckBudgetAvailable
{
    public function handle(object $job, Closure $next): void
    {
        $execution = null;

        if (property_exists($job, 'experimentId')) {
            $experiment = Experiment::find($job->experimentId);

            if (! $experiment) {
                $next($job);

                return;
            }

            $teamId = $experiment->team_id;
        } elseif (property_exists($job, 'crewExecutionId')) {
            // Queue workers have no auth/team context, so bypass the team scope.
            $execution = CrewExecution::withoutGlobalScopes()->find($job->crewExecutionId);

            if (! $execution) {
                $next($job);

                return;
            }

            $experiment = $execution->experiment_id
                ? Experiment::withoutGlobalScopes()->find($execution->experiment_id)
                : null;
            $teamId = $execution->team_id;
        } else {
            $next($job);

            return;
        }

        $crewContext = $execution ? ['crew_execution_id' => $execution->id] : [];

        // Check experiment budget cap
        if ($experiment && $experiment->budgetCapReached()) {
            Log::warning('CheckBudgetAvailable: Experiment budget exceeded, skipping job', [
                'experiment_id' => $experiment->id,
                'team_id' => $teamId,
                'spent' => $experiment->budget_spent_credits,
                'cap' => $experiment->budget_cap_credits,
                'job' => class_basename($job),
            ] + $crewContext);

            if ($execution) {
                app(FailCrewExecutionForBudgetAction::class)->execute(
                    $execution,
                    CrewBudgetBlockReason::ExperimentBudgetExceeded,
                    ['spent' => (int) $experiment->budget_spent_credits, 'cap' => (int) $experiment->budget_cap_credits],
                );
            }

            return;
        }

        // Check the crew run's own per-run credit cap (soft cap, checked between jobs)
        if ($execution && $execution->runBudgetExceeded()) {
            Log::warning('CheckBudgetAvailable: Crew run budget exceeded, skipping job', [
                'crew_execution_id' => $execution->id,
                'team_id' => $teamId,
                'spent' => $execution->total_cost_credits,
                'cap' => $execution->max_credits_per_run,
                'job' => class_basename($job),
            ]);

            $execution->markRunBudgetExceeded();

            return;
        }

        // Check global team balance — only enforce if credits have been explicitly purchased.
        // Community/self-hosted installs never have purchase entries, so we skip this check
        // to avoid blocking jobs on deployments where no billing is configured.
        // The CreditLedger helpers use withoutGlobalScopes() so this works in queue
        // workers (console context) and tests.
        if (CreditLedger::teamCreditsExhausted($teamId)) {
            $balance = (int) CreditLedger::latestBalance($teamId);

            Log::warning('CheckBudgetAvailable: User has no credits, skipping job', [
                'experiment_id' => $experiment?->id,
                'user_id' => $experiment?->user_id,
                'team_id' => $teamId,
                'balance' => $balance,
                'job' => class_basename($job),
            ] + $crewContext);

            if ($execution) {
                app(FailCrewExecutionForBudgetAction::class)->execute(
                    $execution,
                    CrewBudgetBlockReason::TeamCreditsExhausted,
                    ['balance' => $balance],
                );
            }

            return;
        }

        $next($job);
    }
}
