<?php

namespace App\Domain\Crew\Services;

use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Exceptions\CyclicDependencyException;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use Illuminate\Support\Collection;

class DependencyGraph
{
    // Protected, not private: PHPStan treats autoUnblock() past its status check as
    // unreachable (baselined), so it would report a private property as never read.
    public function __construct(protected readonly TaskDependencyResolver $dependencyResolver) {}

    /**
     * All tasks that depend on $taskId, directly or indirectly (without the task itself).
     *
     * @param  Collection<int, CrewTaskExecution>  $tasks
     * @return list<string>
     */
    public function downstreamIds(Collection $tasks, string $taskId): array
    {
        $dependents = [];

        foreach ($tasks as $task) {
            foreach ((array) $task->getAttribute('depends_on') as $dependencyId) {
                $dependents[(string) $dependencyId][] = (string) $task->id;
            }
        }

        $visited = [$taskId => true];
        $queue = [$taskId];
        $found = [];

        while ($queue !== []) {
            foreach ($dependents[array_shift($queue)] ?? [] as $id) {
                if (! isset($visited[$id])) {
                    $visited[$id] = true;
                    $queue[] = $id;
                    $found[] = $id;
                }
            }
        }

        return $found;
    }

    /**
     * Detect cycles in the depends_on graph for a given crew execution.
     *
     * Simulates adding $newDependsOn to $taskId and runs DFS cycle detection
     * across all tasks in the same execution. Throws if a cycle is detected.
     *
     * @param  string[]  $newDependsOn  UUIDs of tasks this task will depend on
     *
     * @throws CyclicDependencyException
     */
    public function detectCycle(
        string $crewExecutionId,
        string $taskId,
        array $newDependsOn,
        string $teamId = '',
    ): void {
        // Build adjacency map from the current DB state, then simulate the new edges
        $graph = $this->buildAdjacencyMap($crewExecutionId, $teamId);

        // Merge the proposed new dependencies into the graph
        $graph[$taskId] = array_unique(
            array_merge($graph[$taskId] ?? [], $newDependsOn),
        );

        // Run DFS cycle detection from every node
        $visited = [];
        $inStack = [];

        foreach (array_keys($graph) as $node) {
            if (! isset($visited[$node])) {
                if ($this->hasCycleDfs($node, $graph, $visited, $inStack)) {
                    throw new CyclicDependencyException($taskId, $crewExecutionId);
                }
            }
        }
    }

    /**
     * Auto-unblock dependent tasks when a task reaches a satisfied terminal state.
     *
     * Must be called inside an existing DB::transaction. Finds all Blocked tasks
     * in the same execution that list $completedTask->id in their depends_on array.
     * For each, checks whether ALL their dependencies are now terminal
     * (Validated or Skipped). If so, stores their outputs in
     * input_context.dependency_outputs, marks the task Assigned and dispatches
     * ExecuteCrewTaskJob. While the run is paused, or in a Sequential run, it only
     * marks the task Pending and dispatches nothing: resume() or dispatchSequential()
     * queues it.
     */
    public function autoUnblock(
        CrewExecution $execution,
        CrewTaskExecution $completedTask,
    ): void {
        // Only unblock when the triggering task has reached a satisfied terminal state
        if (! in_array($completedTask->status, [CrewTaskStatus::Validated, CrewTaskStatus::Skipped], true)) {
            return;
        }

        // Find all Blocked tasks in this execution that depend on the completed task
        $dependents = CrewTaskExecution::query()
            ->where('crew_execution_id', $execution->id)
            ->where('status', CrewTaskStatus::Blocked)
            ->whereJsonContains('depends_on', $completedTask->id)
            ->get();

        if ($dependents->isEmpty()) {
            return;
        }

        // Read from the database: the passed model may be stale.
        $paused = CrewExecution::withoutGlobalScopes()
            ->whereKey($execution->id)
            ->value('status') === CrewExecutionStatus::Paused;

        // Sequential runs dispatch the next task through dispatchSequential() right after
        // this call, which applies skip conditions, dependency outputs and one-at-a-time order.
        $snapshot = $execution->config_snapshot;
        $leavePending = $paused
            || (is_array($snapshot) && ($snapshot['process_type'] ?? null) === CrewProcessType::Sequential->value);

        foreach ($dependents as $dependent) {
            // Re-acquire the row with a pessimistic lock to prevent duplicate dispatch
            // when two tasks complete concurrently and both try to unblock the same dependent.
            $locked = CrewTaskExecution::query()
                ->where('id', $dependent->id)
                ->where('status', CrewTaskStatus::Blocked)
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                // Another process has already transitioned this task
                continue;
            }

            $depIds = $locked->depends_on ?? [];

            if (empty($depIds)) {
                continue;
            }

            // Check if any dependency is still not in a satisfied terminal state
            $hasPendingDep = CrewTaskExecution::query()
                ->whereIn('id', $depIds)
                ->whereNotIn('status', [
                    CrewTaskStatus::Validated->value,
                    CrewTaskStatus::Skipped->value,
                ])
                ->exists();

            if (! $hasPendingDep) {
                // Pass the upstream results on, stored before any job can read the task.
                $changes = [];
                $outputs = $this->dependencyResolver->gatherDependencyOutputs(
                    $locked,
                    CrewTaskExecution::query()->whereIn('id', $depIds)->orderBy('sort_order')->get(),
                );

                if ($outputs !== []) {
                    $context = $locked->input_context ?? [];
                    $context['dependency_outputs'] = $outputs;
                    $changes['input_context'] = $context;
                }

                if ($leavePending) {
                    // The orchestrator (or resume()) picks the task up through resolveReady.
                    $locked->update($changes + ['status' => CrewTaskStatus::Pending]);

                    continue;
                }

                // Assigned marks the task as queued so it is not dispatched a second time.
                $locked->update($changes + ['status' => CrewTaskStatus::Assigned]);

                ExecuteCrewTaskJob::dispatch(
                    crewExecutionId: $execution->id,
                    taskExecutionId: $locked->id,
                    teamId: $execution->team_id,
                );
            }
        }
    }

    /**
     * Build a node → [depends_on_ids] adjacency map for all tasks in an execution.
     *
     * @return array<string, string[]>
     */
    private function buildAdjacencyMap(string $crewExecutionId, string $teamId = ''): array
    {
        $tasks = CrewTaskExecution::query()
            ->where('crew_execution_id', $crewExecutionId)
            ->when($teamId !== '', fn ($q) => $q->where('team_id', $teamId))
            ->get(['id', 'depends_on']);

        $graph = [];

        foreach ($tasks as $task) {
            $graph[$task->id] = $task->depends_on ?? [];
        }

        return $graph;
    }

    /**
     * DFS back-edge detection. Returns true if a cycle is found reachable from $node.
     *
     * @param  array<string, string[]>  $graph
     * @param  array<string, bool>  $visited
     * @param  array<string, bool>  $inStack
     */
    private function hasCycleDfs(
        string $node,
        array $graph,
        array &$visited,
        array &$inStack,
    ): bool {
        $visited[$node] = true;
        $inStack[$node] = true;

        foreach ($graph[$node] ?? [] as $neighbour) {
            if (! isset($visited[$neighbour])) {
                if ($this->hasCycleDfs($neighbour, $graph, $visited, $inStack)) {
                    return true;
                }
            } elseif (isset($inStack[$neighbour]) && $inStack[$neighbour]) {
                // Back edge — cycle detected
                return true;
            }
        }

        $inStack[$node] = false;

        return false;
    }
}
