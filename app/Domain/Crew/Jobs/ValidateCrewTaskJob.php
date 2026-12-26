<?php

namespace App\Domain\Crew\Jobs;

use App\Domain\Crew\Actions\ValidateTaskOutputAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Crew\Services\CrewOrchestrator;
use App\Jobs\Middleware\CheckBudgetAvailable;
use App\Jobs\Middleware\CheckKillSwitch;
use App\Jobs\Middleware\TenantRateLimit;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ValidateCrewTaskJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    public int $backoff = 15;

    public function __construct(
        public readonly string $crewExecutionId,
        public readonly string $taskExecutionId,
        public readonly ?string $teamId = null,
    ) {
        $this->onQueue('ai-calls');
    }

    public function middleware(): array
    {
        return [
            new CheckKillSwitch,
            new CheckBudgetAvailable,
            new TenantRateLimit('ai-calls', 30),
        ];
    }

    public function handle(
        ValidateTaskOutputAction $validateAction,
        CrewOrchestrator $orchestrator,
    ): void {
        $taskExecution = CrewTaskExecution::withoutGlobalScopes()->find($this->taskExecutionId);
        $execution = CrewExecution::withoutGlobalScopes()->find($this->crewExecutionId);

        if (! $taskExecution || ! $execution) {
            Log::warning('Crew task or execution not found for validation', [
                'task_id' => $this->taskExecutionId,
                'execution_id' => $this->crewExecutionId,
            ]);

            return;
        }

        if ($execution->wasTerminated()) {
            return;
        }

        try {
            $crew = $execution->crew;
            $parallelValidation = (bool) ($crew?->settings['parallel_validation'] ?? false);

            $validation = $parallelValidation
                ? $validateAction->executeParallel($taskExecution, $execution)
                : $validateAction->execute($taskExecution, $execution);

            // Refresh after update
            $taskExecution->refresh();

            if ($validation['passed']) {
                $orchestrator->onTaskValidated($execution, $taskExecution);
            } else {
                $orchestrator->onTaskRejected($execution, $taskExecution);
            }
        } catch (\Throwable $e) {
            Log::error('QA validation failed', [
                'task_id' => $this->taskExecutionId,
                'execution_id' => $this->crewExecutionId,
                'error' => $e->getMessage(),
                'exception' => $e,
            ]);

            // QA agent failure is serious — fail the task
            $taskExecution->update([
                'status' => CrewTaskStatus::Failed,
                'error_message' => 'QA validation error: '.$e->getMessage(),
            ]);

            $orchestrator->onTaskFailed($execution, $taskExecution->fresh());
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('ValidateCrewTaskJob failed permanently', [
            'task_id' => $this->taskExecutionId,
            'execution_id' => $this->crewExecutionId,
            'error' => $exception->getMessage(),
            'exception' => $exception,
        ]);

        // Mark the task for tasks:recover-stuck. An assigned or running task belongs to a newer attempt.
        CrewTaskExecution::query()
            ->whereKey($this->taskExecutionId)
            ->where('crew_execution_id', $this->crewExecutionId)
            ->whereNotIn('status', [CrewTaskStatus::Assigned->value, CrewTaskStatus::Running->value])
            ->whereHas('crewExecution', fn ($q) => $q->withoutGlobalScopes()->whereIn('status', [
                CrewExecutionStatus::Executing->value,
                CrewExecutionStatus::Paused->value,
            ]))
            ->update(['stalled_at' => now()]);
    }
}
