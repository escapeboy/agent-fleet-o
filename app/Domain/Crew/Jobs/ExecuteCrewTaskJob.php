<?php

namespace App\Domain\Crew\Jobs;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Crew\Services\CrewOrchestrator;
use App\Infrastructure\AI\Services\AgentToolAllowlistContext;
use App\Infrastructure\AI\Services\ClaudeSessionContext;
use App\Infrastructure\AI\Services\ClaudeUsageLimitWait;
use App\Infrastructure\AI\Services\LocalRunWorkdirChanges;
use App\Jobs\Middleware\CheckBudgetAvailable;
use App\Jobs\Middleware\CheckKillSwitch;
use App\Jobs\Middleware\TenantRateLimit;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ExecuteCrewTaskJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    public int $backoff = 30;

    /** Seconds added to a usage limit's reset time before the task runs again. */
    public const LIMIT_RESET_BUFFER_SECONDS = ClaudeUsageLimitWait::RESET_BUFFER_SECONDS;

    /** Wait used when the usage limit's reset time is unknown. */
    public const DEFAULT_LIMIT_WAIT_SECONDS = ClaudeUsageLimitWait::DEFAULT_WAIT_SECONDS;

    public const MAX_LIMIT_WAIT_SECONDS = ClaudeUsageLimitWait::MAX_WAIT_SECONDS;

    /** Usage limit waits per task before it fails as before. */
    public const MAX_LIMIT_WAITS = ClaudeUsageLimitWait::MAX_WAITS;

    public function __construct(
        public readonly string $crewExecutionId,
        public readonly string $taskExecutionId,
        public readonly ?string $teamId = null,
        public readonly int $limitWaits = 0,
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

    public function handle(ExecuteAgentAction $executeAgent): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $taskExecution = CrewTaskExecution::withoutGlobalScopes()->find($this->taskExecutionId);
        $execution = CrewExecution::withoutGlobalScopes()->find($this->crewExecutionId);

        if (! $taskExecution || ! $execution) {
            Log::warning('Crew task or execution not found', [
                'task_id' => $this->taskExecutionId,
                'execution_id' => $this->crewExecutionId,
            ]);

            return;
        }

        // A job queued before a pause must not run a task that already finished.
        $taskStatus = $taskExecution->getAttribute('status');

        if (in_array($taskStatus, [
            CrewTaskStatus::Completed,
            CrewTaskStatus::Validated,
            CrewTaskStatus::QaFailed,
            CrewTaskStatus::Skipped,
        ], true)) {
            return;
        }

        if ($execution->wasTerminated()) {
            return;
        }

        // Paused: put the task back to Pending without calling the agent; resume dispatches it again.
        if ($execution->getAttribute('status') === CrewExecutionStatus::Paused) {
            if (in_array($taskStatus, [CrewTaskStatus::Assigned, CrewTaskStatus::Pending], true)) {
                $taskExecution->update(['status' => CrewTaskStatus::Pending]);
            }

            return;
        }

        $agent = Agent::withoutGlobalScopes()->find($taskExecution->agent_id);

        if (! $agent) {
            $this->failTask($taskExecution, $execution, 'Assigned agent not found.');

            return;
        }

        // Record the notes this attempt receives, so QA judges it with the same ones.
        $operatorNotes = $execution->operatorNotes()->pluck('content')->all();
        $context = (array) ($taskExecution->getAttribute('input_context') ?? []);
        unset($context['operator_notes']);

        $startTime = hrtime(true);
        $taskExecution->update([
            'status' => CrewTaskStatus::Running,
            'started_at' => now(),
            'input_context' => $operatorNotes !== []
                ? $context + ['operator_notes' => $operatorNotes]
                : $context,
        ]);

        /** @var array{claude_session_id?: string, claude_session_hash?: string|null} $session */
        $session = [];

        /** @var array{limited: bool, resets_at: CarbonImmutable|null} $rateLimit */
        $rateLimit = ['limited' => false, 'resets_at' => null];

        try {
            // Build input from task description + context
            $input = [
                'task' => $taskExecution->title,
                'description' => $taskExecution->description,
                'context' => $context,
            ];

            if ($operatorNotes !== []) {
                $input['operator_notes'] = $operatorNotes;
                // Agents with tools get the input as JSON, without the prompt section that explains the notes.
                $input['operator_notes_instructions'] = 'The operator notes were added during the run, oldest first.'
                    .' Follow them; later notes take precedence.';
            }

            // Include QA feedback from previous attempt if this is a retry
            if ($taskExecution->attempt_number > 1 && $taskExecution->qa_feedback) {
                $input['previous_feedback'] = $taskExecution->qa_feedback;
                $input['retry_instructions'] = 'This is retry attempt #'.$taskExecution->attempt_number
                    .'. Please address the feedback from the previous attempt.';
            }

            // Resolve BroodMind-style worker permission policy from this agent's CrewMember config.
            // Reads tool_allowlist, max_steps, and max_credits from the JSONB config column.
            // tool_allowlist governs both the API tool set and the Claude Code --mcp-config.
            $crewMember = CrewMember::where('crew_id', $execution->crew_id)
                ->where('agent_id', $agent->id)
                ->first();
            $allowedToolIds = $crewMember ? $crewMember->allowedToolIds() : null;
            $maxSteps = $crewMember?->max_steps;
            $maxCredits = $crewMember?->max_credits;

            // Enforce per-member credit cap before dispatching.
            // Compare against credits already spent in this execution by this member.
            if ($maxCredits !== null) {
                $spentCredits = $execution->taskExecutions()
                    ->where('agent_id', $agent->id)
                    ->whereNotNull('cost_credits')
                    ->sum('cost_credits');

                if ($spentCredits >= $maxCredits) {
                    $this->failTask(
                        $taskExecution, $execution,
                        "Crew member credit limit ({$maxCredits} credits) reached for agent {$agent->name}.",
                    );

                    return;
                }
            }

            $allowlist = ! empty($allowedToolIds) ? $allowedToolIds : null;

            // The scoped contexts carry the allowlist and the task's stored Claude
            // Code session to LocalAgentGateway: Claude Code members get only the
            // allowlisted MCP tools, and a retry can resume the earlier session.
            // The recorded session is read inside the closure because with()
            // restores the previous values when it returns.
            $sessionContext = app(ClaudeSessionContext::class);
            $result = $sessionContext->with(
                $agent->id,
                $taskExecution->claude_session_id,
                $taskExecution->claude_session_hash,
                function () use ($executeAgent, $agent, $input, $execution, $allowlist, $maxSteps, $sessionContext, &$session, &$rateLimit) {
                    try {
                        return app(AgentToolAllowlistContext::class)->with(
                            $agent->id,
                            $allowlist,
                            fn () => $executeAgent->execute(
                                agent: $agent,
                                input: $input,
                                teamId: $execution->team_id,
                                userId: $execution->crew->user_id ?? $execution->team_id,
                                project: $execution->resolveProject(),
                                allowedToolIds: $allowlist,
                                maxStepsOverride: $maxSteps,
                            ),
                        );
                    } finally {
                        if ($sessionContext->resultSessionId !== null) {
                            $session = [
                                'claude_session_id' => $sessionContext->resultSessionId,
                                'claude_session_hash' => $sessionContext->resultHash,
                            ];
                        }
                        $rateLimit = [
                            'limited' => $sessionContext->rateLimited,
                            'resets_at' => $sessionContext->rateLimitResetsAt,
                        ];
                    }
                },
            );

            $durationMs = (int) ((hrtime(true) - $startTime) / 1_000_000);

            $this->storeWorkdirChanges($taskExecution, $result['execution']->workdir_changes ?? null);

            if ($result['output'] === null) {
                // Claude Code hit its usage limit: wait for the reset instead of failing.
                if ($rateLimit['limited'] && $this->limitWaits < self::MAX_LIMIT_WAITS) {
                    $this->waitForLimitReset($taskExecution, $execution, $rateLimit['resets_at'], $session);

                    return;
                }

                $this->failTask($taskExecution, $execution,
                    $result['execution']->error_message ?? 'Agent execution returned no output.',
                    $durationMs, $result['execution']->cost_credits ?? 0,
                    $session,
                );

                return;
            }

            $taskExecution->update(array_merge([
                'status' => CrewTaskStatus::Completed,
                'output' => $result['output'],
                'error_message' => null,
                'cost_credits' => $result['execution']->cost_credits ?? 0,
                'duration_ms' => $durationMs,
                'completed_at' => now(),
            ], $session));

            // Track cost on crew execution
            $execution->increment('total_cost_credits', $result['execution']->cost_credits ?? 0);

            // Terminated while the agent was running: keep output and cost, start no QA.
            if ($execution->wasTerminated()) {
                return;
            }

            // Dispatch QA validation
            ValidateCrewTaskJob::dispatch(
                crewExecutionId: $this->crewExecutionId,
                taskExecutionId: $this->taskExecutionId,
                teamId: $this->teamId,
            );
        } catch (\Throwable $e) {
            $durationMs = (int) ((hrtime(true) - $startTime) / 1_000_000);
            $this->storeWorkdirChanges($taskExecution, app(LocalRunWorkdirChanges::class)->pull($agent->id));
            $this->failTask($taskExecution, $execution, $e->getMessage(), $durationMs, 0, $session);
        }
    }

    /**
     * Add the git changes of this attempt to those of earlier attempts.
     *
     * @param  array<string, mixed>|null  $changes
     */
    private function storeWorkdirChanges(CrewTaskExecution $task, ?array $changes): void
    {
        if ($changes === null || $changes === []) {
            return;
        }

        $task->update([
            'workdir_changes' => LocalRunWorkdirChanges::merge($task->getAttribute('workdir_changes'), $changes),
        ]);
    }

    /**
     * Put the task back to Assigned and queue a fresh, delayed copy of this
     * job for after the usage limit resets. A new job (not release()) keeps
     * the job's attempts unused; the wait count is capped by MAX_LIMIT_WAITS.
     *
     * @param  array{claude_session_id?: string, claude_session_hash?: string|null}  $session  claude_session_id/claude_session_hash recorded by the run, if any
     */
    private function waitForLimitReset(
        CrewTaskExecution $task,
        CrewExecution $execution,
        ?CarbonImmutable $resetsAt,
        array $session,
    ): void {
        $delay = ClaudeUsageLimitWait::delaySeconds($resetsAt);

        $task->update(array_merge([
            'status' => CrewTaskStatus::Assigned,
            'started_at' => null,
            'error_message' => ClaudeUsageLimitWait::message(CarbonImmutable::now()->addSeconds($delay)),
        ], $session));

        self::dispatch($this->crewExecutionId, $this->taskExecutionId, $this->teamId, $this->limitWaits + 1)
            ->delay($delay);

        Log::info('Crew task waiting for Claude Code usage limit reset', [
            'task_id' => $task->id,
            'execution_id' => $execution->id,
            'resets_at' => $resetsAt?->toIso8601String(),
            'wait' => $this->limitWaits + 1,
        ]);
    }

    /**
     * @param  array{claude_session_id?: string, claude_session_hash?: string|null}  $session  claude_session_id/claude_session_hash recorded by the run, if any
     */
    private function failTask(
        CrewTaskExecution $task,
        CrewExecution $execution,
        string $error,
        int $durationMs = 0,
        int $costCredits = 0,
        array $session = [],
    ): void {
        $task->update(array_merge([
            'status' => CrewTaskStatus::Failed,
            'error_message' => $error,
            'duration_ms' => $durationMs,
            'cost_credits' => $costCredits,
            'completed_at' => now(),
        ], $session));

        $execution->increment('total_cost_credits', $costCredits);

        Log::warning('Crew task execution failed', [
            'task_id' => $task->id,
            'execution_id' => $execution->id,
            'error' => $error,
        ]);

        // Notify orchestrator of failure
        app(CrewOrchestrator::class)
            ->onTaskFailed($execution, $task->fresh());
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('ExecuteCrewTaskJob failed permanently', [
            'task_id' => $this->taskExecutionId,
            'execution_id' => $this->crewExecutionId,
            'error' => $exception->getMessage(),
            'exception' => $exception,
        ]);
    }
}
