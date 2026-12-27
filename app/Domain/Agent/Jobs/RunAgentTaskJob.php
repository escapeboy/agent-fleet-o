<?php

namespace App\Domain\Agent\Jobs;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Runs a task a user typed on the agent page.
 *
 * The page takes a lock per agent and user before dispatching and passes its
 * owner here, so only this run releases it. The outcome is cached under the
 * run id as either ['execution_id' => ...] or ['message' => ...].
 */
class RunAgentTaskJob implements ShouldQueue
{
    use Queueable;

    public const HALTED_MESSAGE = 'Agent runs are halted for this team.';

    public const MISSING_AGENT_MESSAGE = 'This agent no longer exists, so the task was not run.';

    public const FAILED_MESSAGE = 'The run failed unexpectedly. Check the Executions tab or try again.';

    public const RESULT_TTL_SECONDS = 3600;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(
        public readonly string $agentId,
        public readonly string $teamId,
        public readonly string $userId,
        public readonly string $task,
        public readonly string $runId,
        public readonly string $lockOwner,
    ) {
        $this->onQueue('experiments');
    }

    public static function lockKey(string $agentId, string $userId): string
    {
        return "agent:run-task:{$agentId}:{$userId}";
    }

    /** Where the page keeps the user's latest run, so that a reload finds it again. */
    public static function latestRunKey(string $agentId, string $userId): string
    {
        return "agent:run-task-latest:{$agentId}:{$userId}";
    }

    public static function resultKey(string $runId): string
    {
        return "agent:run-task-result:{$runId}";
    }

    public function handle(ExecuteAgentAction $action): void
    {
        try {
            // withoutGlobalScopes() also lifts the soft-delete scope.
            $agent = Agent::withoutGlobalScopes()
                ->where('id', $this->agentId)
                ->where('team_id', $this->teamId)
                ->whereNull('deleted_at')
                ->first();

            if (! $agent) {
                $this->storeResult(['message' => self::MISSING_AGENT_MESSAGE]);

                return;
            }

            // Neither the kill switch middleware nor the action covers this run.
            if (Team::isHaltedById($this->teamId)) {
                $this->storeResult(['message' => self::HALTED_MESSAGE]);

                return;
            }

            $result = $action->execute(
                agent: $agent,
                input: ['task' => $this->task],
                teamId: $this->teamId,
                userId: $this->userId,
                triggeredByUserId: $this->userId,
            );

            $this->storeResult(['execution_id' => $result['execution']->id]);
        } catch (\Throwable $e) {
            Log::warning('RunAgentTaskJob: run failed', [
                'agent_id' => $this->agentId,
                'run_id' => $this->runId,
                'error' => $e->getMessage(),
            ]);

            $this->storeResult(['message' => self::FAILED_MESSAGE]);
        } finally {
            $this->releaseLock();
        }
    }

    public function failed(?\Throwable $e): void
    {
        // add() keeps a result that handle() already stored.
        Cache::add(self::resultKey($this->runId), ['message' => self::FAILED_MESSAGE], self::RESULT_TTL_SECONDS);

        $this->releaseLock();
    }

    /**
     * @param  array{execution_id?: string, message?: string}  $result
     */
    private function storeResult(array $result): void
    {
        Cache::put(self::resultKey($this->runId), $result, self::RESULT_TTL_SECONDS);
    }

    private function releaseLock(): void
    {
        Cache::restoreLock(self::lockKey($this->agentId, $this->userId), $this->lockOwner)->release();
    }
}
