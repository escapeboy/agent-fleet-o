<?php

namespace App\Domain\Crew\Jobs;

use App\Domain\Crew\Actions\RetryCrewFinalQaAction;
use App\Jobs\Middleware\TenantRateLimit;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class RetryCrewFinalQaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Releases by the rate limit count as tries. */
    public int $tries = 10;

    public int $maxExceptions = 1;

    public int $timeout = 600;

    public function __construct(
        public readonly string $crewExecutionId,
        public readonly string $token,
        public readonly ?string $teamId = null,
    ) {
        $this->onQueue('ai-calls');
    }

    public function middleware(): array
    {
        // No CheckKillSwitch or CheckBudgetAvailable: CheckKillSwitch::allowsCrewJob() skips
        // every job of a terminal run, so this job would never run for its completed run.
        // RetryCrewFinalQaAction::perform() checks the emergency stop and budget itself.
        return [
            new TenantRateLimit('ai-calls', 30),
        ];
    }

    public function handle(RetryCrewFinalQaAction $action): void
    {
        $action->perform($this->crewExecutionId, $this->token);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('RetryCrewFinalQaJob failed permanently', [
            'execution_id' => $this->crewExecutionId,
            'error' => $exception->getMessage(),
            'exception' => $exception,
        ]);

        app(RetryCrewFinalQaAction::class)->release($this->crewExecutionId, $this->token);
    }
}
