<?php

namespace App\Domain\Crew\Actions;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewBudgetBlockReason;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Jobs\RetryCrewFinalQaJob;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Services\CrewOrchestrator;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Runs only the final quality check of a completed run again. The pending check is a
 * claim in error_metadata.qa_retry; no task and no synthesis is repeated.
 */
class RetryCrewFinalQaAction
{
    /**
     * After this time a claim is considered lost and a new retry is accepted. Counted from
     * the request, and again from the start of the check. Must exceed RetryCrewFinalQaJob::$timeout.
     */
    private const CLAIM_MINUTES = 15;

    public function __construct(
        private readonly CrewOrchestrator $orchestrator,
    ) {}

    /**
     * Claim the run and queue the quality check.
     *
     * @throws InvalidCrewExecutionStateException
     */
    public function execute(CrewExecution $execution): CrewExecution
    {
        $token = (string) Str::uuid();

        DB::transaction(function () use ($execution, $token): void {
            $current = CrewExecution::withoutGlobalScopes()
                ->whereKey($execution->id)
                ->lockForUpdate()
                ->firstOrFail();

            $reason = $this->stateBlockReason($current) ?? $this->agentBlockReason($current) ?? $this->spendBlockReason($current);

            if ($reason !== null) {
                throw new InvalidCrewExecutionStateException($reason);
            }

            $metadata = $this->metadata($current);
            $metadata['qa_retry'] = $this->newClaim($token);
            $current->update(['error_metadata' => $metadata]);
        });

        try {
            RetryCrewFinalQaJob::dispatch($execution->id, $token, $execution->team_id);
        } catch (\Throwable $e) {
            // No job will ever run for this claim, so do not block the run until it expires.
            $this->release($execution->id, $token);

            throw $e;
        }

        activity()
            ->performedOn($execution)
            ->log('crew.final_qa_retry_requested');

        return $execution->refresh();
    }

    /** State only; budget and emergency stop are explained when the retry is requested. */
    public function canRetry(CrewExecution $execution): bool
    {
        return $this->stateBlockReason($execution) === null;
    }

    public function isPending(CrewExecution $execution): bool
    {
        return $execution->getAttribute('status') === CrewExecutionStatus::Completed
            && $this->hasFreshClaim($execution);
    }

    /** The queued part: run the check for the claim that holds this token. */
    public function perform(string $executionId, string $token): void
    {
        $execution = CrewExecution::withoutGlobalScopes()->find($executionId);

        if (! $execution || ! $this->holdsClaim($execution, $token)) {
            return;
        }

        $reason = $this->spendBlockReason($execution);

        if ($reason !== null) {
            $this->release($executionId, $token);
            Log::info('Crew final QA retry skipped', ['crew_execution_id' => $executionId, 'reason' => $reason]);

            return;
        }

        // Time spent in the queue must not let the claim expire while the check runs.
        $renewed = $this->updateClaimed($executionId, $token, fn (array $metadata): array => [
            'error_metadata' => [...$metadata, 'qa_retry' => $this->newClaim($token)],
        ]);

        if (! $renewed) {
            return;
        }

        // Outside any transaction: this calls the model.
        $result = $this->orchestrator->runFinalQa($execution);
        $qaError = $result['qa_error'] ?? null;

        // total_cost_credits is not written: ValidateTaskOutputAction already added the cost.
        $saved = $this->updateClaimed($executionId, $token, function (array $metadata) use ($result, $qaError): array {
            if ($qaError !== null) {
                $metadata['qa_error'] = $qaError;

                return ['error_metadata' => $metadata];
            }

            unset($metadata['qa_error']);

            return ['quality_score' => $result['score'], 'error_metadata' => $metadata ?: null];
        });

        if ($saved) {
            activity()
                ->performedOn($execution)
                ->withProperties(['quality_score' => $result['score'], 'qa_error' => $qaError !== null])
                ->log('crew.final_qa_retried');
        }
    }

    /** Drop the claim of this token, keeping qa_error so the check can be retried. */
    public function release(string $executionId, string $token): void
    {
        $this->updateClaimed($executionId, $token, fn (array $metadata): array => ['error_metadata' => $metadata]);
    }

    /** @return array{token: string, requested_at: string} */
    private function newClaim(string $token): array
    {
        return ['token' => $token, 'requested_at' => now()->toIso8601String()];
    }

    /**
     * Write to the run only while it still holds this claim. The claim is removed
     * unless the written attributes contain it again.
     *
     * @param  \Closure(array<string, mixed>): array<string, mixed>  $attributes
     */
    private function updateClaimed(string $executionId, string $token, \Closure $attributes): bool
    {
        return DB::transaction(function () use ($executionId, $token, $attributes): bool {
            $current = CrewExecution::withoutGlobalScopes()
                ->whereKey($executionId)
                ->lockForUpdate()
                ->first();

            if (! $current || ! $this->holdsClaim($current, $token)) {
                return false;
            }

            $metadata = $this->metadata($current);
            unset($metadata['qa_retry']);
            $current->update($attributes($metadata));

            return true;
        });
    }

    private function holdsClaim(CrewExecution $execution, string $token): bool
    {
        return $execution->getAttribute('status') === CrewExecutionStatus::Completed
            && data_get($this->metadata($execution), 'qa_retry.token') === $token;
    }

    private function hasFreshClaim(CrewExecution $execution): bool
    {
        $requestedAt = data_get($this->metadata($execution), 'qa_retry.requested_at');

        return is_string($requestedAt)
            && Carbon::parse($requestedAt)->addMinutes(self::CLAIM_MINUTES)->isFuture();
    }

    /** @return array<string, mixed> */
    private function metadata(CrewExecution $execution): array
    {
        $metadata = $execution->getAttribute('error_metadata');

        return is_array($metadata) ? $metadata : [];
    }

    private function stateBlockReason(CrewExecution $execution): ?string
    {
        return match (true) {
            $execution->getAttribute('status') !== CrewExecutionStatus::Completed => 'Only completed runs can retry the quality check.',
            empty($this->metadata($execution)['qa_error']) => 'The quality check of this run is not marked as unavailable.',
            empty($execution->getAttribute('final_output')) => 'This run has no final result to check.',
            $this->hasFreshClaim($execution) => 'A quality check is already in progress.',
            default => null,
        };
    }

    private function agentBlockReason(CrewExecution $execution): ?string
    {
        $agentId = data_get($execution->getAttribute('config_snapshot'), 'qa_agent.id');

        return $agentId && Agent::withoutGlobalScopes()->whereKey($agentId)->exists()
            ? null
            : 'The QA agent of this run no longer exists.';
    }

    /** Checked on request and again in the worker, before any credits are spent. */
    private function spendBlockReason(CrewExecution $execution): ?string
    {
        if (Team::isHaltedById($execution->team_id)) {
            return 'The team emergency stop is active.';
        }

        $experimentId = $execution->getAttribute('experiment_id');

        if ($experimentId && Experiment::withoutGlobalScopes()
            ->whereKey($experimentId)
            ->where('status', ExperimentStatus::Killed->value)
            ->exists()) {
            return 'The experiment of this run was killed.';
        }

        if ($execution->runBudgetExceeded()) {
            return 'This run reached its credit cap.';
        }

        return match ($execution->budgetBlockReason()) {
            null => null,
            CrewBudgetBlockReason::TeamCreditsExhausted => 'The team has no credits left.',
            default => 'The experiment of this run reached its budget cap.',
        };
    }
}
