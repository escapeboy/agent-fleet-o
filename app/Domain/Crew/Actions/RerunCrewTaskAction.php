<?php

namespace App\Domain\Crew\Actions;

use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Crew\Services\DependencyGraph;
use App\Domain\Crew\Services\TaskDependencyResolver;
use App\Domain\Project\Actions\SyncProjectRunWithCrewExecutionAction;
use App\Domain\Shared\Scopes\TeamScope;
use App\Domain\Website\Models\Website;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RerunCrewTaskAction
{
    /** Process types whose tasks are linked through depends_on and can be dispatched again. */
    private const PROCESS_TYPES = [
        CrewProcessType::Sequential,
        CrewProcessType::Parallel,
        CrewProcessType::SelfClaim,
    ];

    private const RERUNNABLE_TASK_STATUSES = [
        CrewTaskStatus::Validated,
        CrewTaskStatus::QaFailed,
        CrewTaskStatus::Skipped,
        CrewTaskStatus::Failed,
    ];

    public function __construct(
        private readonly DependencyGraph $dependencyGraph,
        private readonly TaskDependencyResolver $dependencyResolver,
    ) {}

    /**
     * Run one task of a completed run again, together with every task that depends on it.
     * All other task outputs are kept and the final result is synthesized again.
     *
     * @throws InvalidCrewExecutionStateException
     */
    public function execute(CrewExecution $execution, string $taskId): CrewExecution
    {
        DB::transaction(function () use ($execution, $taskId): void {
            $current = CrewExecution::withoutGlobalScopes()
                ->whereKey($execution->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->refuseWhen($this->runBlockReason($current));

            $tasks = $this->loadTasks($current);
            $target = $tasks->firstWhere('id', $taskId);

            if ($target === null) {
                throw new InvalidCrewExecutionStateException('This task does not belong to the run.');
            }

            $this->refuseWhen($this->taskBlockReason(
                $tasks,
                $target,
                $this->agentBlockReasons($current, $tasks),
                $this->claimingAgentId($current),
            ));

            $resetIds = [$taskId, ...$this->dependencyGraph->downstreamIds($tasks, $taskId)];
            $this->resetTasks($tasks, $target, $resetIds);
            $this->restartRun($current, $taskId, $resetIds);
        });

        app(SyncProjectRunWithCrewExecutionAction::class)->execute($execution);

        ExecuteCrewJob::dispatch($execution->id, $execution->team_id, resume: true);

        activity()
            ->performedOn($execution)
            ->withProperties(['task_id' => $taskId])
            ->log('crew.task_rerun');

        return $execution->refresh();
    }

    /**
     * The tasks of this run that can be run again, each with the number of dependent
     * tasks that would run with it.
     *
     * @return array<string, int>
     */
    public function rerunnableTasks(CrewExecution $execution): array
    {
        if ($this->runBlockReason($execution) !== null) {
            return [];
        }

        $tasks = $this->loadTasks($execution);
        $agentBlockReasons = $this->agentBlockReasons($execution, $tasks);
        $claimingAgentId = $this->claimingAgentId($execution);
        $rerunnable = [];

        foreach ($tasks as $task) {
            if ($this->taskBlockReason($tasks, $task, $agentBlockReasons, $claimingAgentId) === null) {
                $rerunnable[(string) $task->id] = count($this->dependencyGraph->downstreamIds($tasks, (string) $task->id));
            }
        }

        return $rerunnable;
    }

    /** @return Collection<int, CrewTaskExecution> */
    private function loadTasks(CrewExecution $execution): Collection
    {
        return CrewTaskExecution::query()
            ->where('crew_execution_id', $execution->id)
            ->orderBy('sort_order')
            ->get();
    }

    private function runBlockReason(CrewExecution $execution): ?string
    {
        if ($execution->getAttribute('status') !== CrewExecutionStatus::Completed) {
            return 'Only completed runs can re-run a task.';
        }

        $snapshot = $execution->getAttribute('config_snapshot');
        $rawType = is_array($snapshot) ? ($snapshot['process_type'] ?? null) : null;
        $processType = is_string($rawType) ? CrewProcessType::tryFrom($rawType) : null;

        if (! in_array($processType, self::PROCESS_TYPES, true)) {
            return 'Tasks of this process type cannot be re-run; start a new run.';
        }

        $crewExists = Crew::withoutGlobalScope(TeamScope::class)
            ->whereKey($execution->getAttribute('crew_id'))
            ->where('team_id', $execution->team_id)
            ->exists();

        if (! $crewExists) {
            return 'The crew of this run no longer exists.';
        }

        if ($execution->getAttribute('experiment_id') !== null) {
            return 'This run belongs to a workflow; retry it from the workflow.';
        }

        if (Website::withoutGlobalScopes()->where('crew_execution_id', $execution->id)->exists()) {
            return 'This run generated a website, so its tasks cannot be re-run.';
        }

        // Both agents come from the snapshot; without them every task fails QA or synthesis fails.
        $requiredIds = array_unique(array_filter([
            data_get($snapshot, 'coordinator.id'),
            data_get($snapshot, 'qa_agent.id'),
        ]));

        if (Agent::withoutGlobalScopes()->whereKey($requiredIds)->count() < count($requiredIds)) {
            return 'The coordinator or QA agent of this run no longer exists.';
        }

        if ($execution->runBudgetExceeded()) {
            return 'This run reached its credit cap.';
        }

        // Runs with an experiment were refused above, so only empty team credits can block here.
        return $execution->budgetBlockReason() !== null ? 'The team has no credits left.' : null;
    }

    /**
     * The agent that will claim the re-run task in a Self-Claim run, or null for other
     * process types. CrewOrchestrator::dispatchSelfClaim() seeds one worker per pending
     * task, so the single pending task always goes to the first worker of the snapshot,
     * or to the coordinator when there are no workers.
     */
    private function claimingAgentId(CrewExecution $execution): ?string
    {
        $snapshot = $execution->getAttribute('config_snapshot');

        if (data_get($snapshot, 'process_type') !== CrewProcessType::SelfClaim->value) {
            return null;
        }

        $id = empty(data_get($snapshot, 'workers'))
            ? data_get($snapshot, 'coordinator.id')
            : data_get($snapshot, 'workers.0.id');

        return is_string($id) ? $id : null;
    }

    /**
     * Agents of this run that would refuse every task, keyed by agent ID. Re-running one
     * of their tasks would only discard its output. Mirrors the checks made by
     * ExecuteCrewTaskJob and ExecuteAgentAction.
     *
     * @param  Collection<int, CrewTaskExecution>  $tasks
     * @return array<string, string>
     */
    private function agentBlockReasons(CrewExecution $execution, Collection $tasks): array
    {
        $agentIds = $tasks->pluck('agent_id')->push($this->claimingAgentId($execution))->filter()->unique()->values()->all();
        $agents = Agent::withoutGlobalScopes()->whereKey($agentIds)->get()->keyBy('id');
        $members = CrewMember::query()
            ->where('crew_id', $execution->getAttribute('crew_id'))
            ->whereIn('agent_id', $agentIds)
            ->get();
        $reasons = [];

        foreach ($agentIds as $agentId) {
            $agent = $agents->get($agentId);
            $maxCredits = $members->firstWhere('agent_id', $agentId)?->max_credits;

            $reason = match (true) {
                $agent === null => 'its agent no longer exists',
                $agent->getAttribute('status') === AgentStatus::Disabled => 'its agent is disabled',
                ! $agent->hasBudgetRemaining() => 'its agent reached its budget cap',
                $maxCredits !== null && $tasks->where('agent_id', $agentId)->sum('cost_credits') >= $maxCredits => 'its agent reached its credit limit for this run',
                default => null,
            };

            if ($reason !== null) {
                $reasons[(string) $agentId] = $reason;
            }
        }

        return $reasons;
    }

    /**
     * Why the task cannot be run again. The rules refuse a re-run whose dependents could
     * never be unblocked, because of a kept task without a result or a skipped task.
     *
     * @param  Collection<int, CrewTaskExecution>  $tasks
     * @param  array<string, string>  $agentBlockReasons
     * @param  string|null  $claimingAgentId  the agent that takes over the target (Self-Claim only)
     */
    private function taskBlockReason(
        Collection $tasks,
        CrewTaskExecution $target,
        array $agentBlockReasons,
        ?string $claimingAgentId,
    ): ?string {
        if (! in_array($target->getAttribute('status'), self::RERUNNABLE_TASK_STATUSES, true)) {
            return 'Only finished tasks can be re-run.';
        }

        $resetIds = array_flip([(string) $target->id, ...$this->dependencyGraph->downstreamIds($tasks, (string) $target->id)]);
        $byId = $tasks->keyBy('id');

        foreach ($tasks as $task) {
            if (! isset($resetIds[(string) $task->id])) {
                if (! $task->isTerminal()) {
                    return 'Another task of this run is not finished.';
                }

                continue;
            }

            if ($task->agent_id === null) {
                return "Task \"{$task->title}\" has no agent to run it.";
            }

            $runningAgentId = $task->id === $target->id ? ($claimingAgentId ?? $task->agent_id) : $task->agent_id;
            $agentBlockReason = $agentBlockReasons[(string) $runningAgentId] ?? null;

            if ($agentBlockReason !== null) {
                return "Task \"{$task->title}\" cannot run: {$agentBlockReason}.";
            }

            // CrewOrchestrator::dispatchTask() does not unblock the dependents of a task it
            // skips, so the run would stay in Executing with their outputs already erased.
            if (! empty($task->getAttribute('skip_condition'))
                && $this->dependencyGraph->downstreamIds($tasks, (string) $task->id) !== []) {
                return "Task \"{$task->title}\" may be skipped by its condition, which would leave its dependent tasks blocked.";
            }

            foreach ((array) $task->getAttribute('depends_on') as $dependencyId) {
                if (isset($resetIds[(string) $dependencyId])) {
                    continue;
                }

                $status = $byId->get((string) $dependencyId)?->getAttribute('status');

                if (! in_array($status, [CrewTaskStatus::Validated, CrewTaskStatus::Skipped], true)) {
                    return "Task \"{$task->title}\" depends on a task without a usable result.";
                }
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, CrewTaskExecution>  $tasks
     * @param  list<string>  $resetIds
     */
    private function resetTasks(Collection $tasks, CrewTaskExecution $target, array $resetIds): void
    {
        $rerunId = (string) Str::uuid7();

        foreach ($tasks->whereIn('id', $resetIds) as $task) {
            $context = (array) $task->getAttribute('input_context');
            unset($context['dependency_outputs']);

            // The context is part of the prompt. Without a new value in it the prompt equals the
            // first run's, and the gateway's IdempotencyCheck replays the stored answer.
            $context['rerun_id'] = $rerunId;

            $isTarget = $task->id === $target->id;

            if ($isTarget) {
                // Every dependency of the target lies upstream and keeps its output.
                $outputs = $this->dependencyResolver->gatherDependencyOutputs($task, $tasks);

                if ($outputs !== []) {
                    $context['dependency_outputs'] = $outputs;
                }
            }

            // cost_credits is kept, so per-member caps still count that spend.
            $task->update([
                'status' => $isTarget ? CrewTaskStatus::Pending : CrewTaskStatus::Blocked,
                'input_context' => $context,
                'attempt_number' => 1,
                'recovery_attempts' => 0,
                'output' => null,
                'qa_feedback' => null,
                'qa_score' => null,
                'belief_state' => null,
                'error_message' => null,
                'error_metadata' => null,
                'batch_id' => null,
                'started_at' => null,
                'completed_at' => null,
                'claimed_at' => null,
                'duration_ms' => null,
                'claude_session_id' => null,
                'claude_session_hash' => null,
            ]);
        }
    }

    /**
     * final_output and quality_score stay until synthesis replaces them, so a failed
     * re-run does not lose the earlier result.
     *
     * @param  list<string>  $resetIds
     */
    private function restartRun(CrewExecution $execution, string $taskId, array $resetIds): void
    {
        $metadata = $execution->getAttribute('error_metadata');
        $metadata = is_array($metadata) ? $metadata : [];
        unset($metadata['qa_error'], $metadata['qa_retry']);
        $metadata['task_rerun'] = [
            'task_id' => $taskId,
            'reset_task_ids' => $resetIds,
            'rerun_at' => now()->toIso8601String(),
        ];

        $updated = CrewExecution::withoutGlobalScopes()
            ->whereKey($execution->id)
            ->where('status', CrewExecutionStatus::Completed->value)
            ->update([
                'status' => CrewExecutionStatus::Executing->value,
                'error_message' => null,
                'error_metadata' => json_encode($metadata),
                'started_at' => now(),
                'completed_at' => null,
                'duration_ms' => null,
            ]);

        $this->refuseWhen($updated === 0 ? 'Only completed runs can re-run a task.' : null);
    }

    private function refuseWhen(?string $reason): void
    {
        if ($reason !== null) {
            throw new InvalidCrewExecutionStateException($reason);
        }
    }
}
