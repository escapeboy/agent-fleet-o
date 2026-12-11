<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Http\Controllers\Controller;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only queue of crew task executions across all crew runs of the
 * authenticated user's current team.
 *
 * @group Crews
 */
class CrewTaskQueueController extends Controller
{
    private const DEFAULT_STATUSES = ['pending', 'blocked', 'assigned'];

    /**
     * List crew tasks waiting for work. `status` is a comma-separated list of
     * task statuses (default: pending,blocked,assigned). Results are ordered by
     * the parent run's creation time, then by the task's sort order.
     *
     * @response 200 {"data": [{"id": "uuid", "crew_execution_id": "uuid", "crew_id": "uuid", "title": "Research", "description": "...", "status": "pending", "agent_id": "uuid", "external_agent_id": null, "sort_order": 1, "depends_on": [], "attempt_number": 1, "claimed_at": null, "created_at": "2026-01-01T00:00:00.000000Z"}]}
     * @response 422 {"message": "Unknown status: nonsense"}
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', 'string', 'max:255'],
            'crew_id' => ['sometimes', 'uuid'],
            'external_agent_id' => ['sometimes', 'uuid'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);

        $statuses = self::DEFAULT_STATUSES;
        if ($request->filled('status')) {
            $statuses = array_values(array_filter(array_map('trim', explode(',', (string) $request->query('status')))));
            $invalid = array_diff($statuses, array_map(static fn (CrewTaskStatus $s): string => $s->value, CrewTaskStatus::cases()));
            if ($invalid !== []) {
                abort(422, 'Unknown status: '.implode(', ', $invalid));
            }
        }

        $teamId = $request->user()->current_team_id;
        $crewId = $request->filled('crew_id') ? (string) $request->query('crew_id') : null;

        $query = CrewTaskExecution::query()
            ->whereHas('crewExecution', function (Builder $q) use ($teamId, $crewId): void {
                $q->where('team_id', $teamId);
                if ($crewId !== null) {
                    $q->where('crew_id', $crewId);
                }
            })
            ->whereIn('status', $statuses);

        if ($request->filled('external_agent_id')) {
            $query->where('external_agent_id', (string) $request->query('external_agent_id'));
        }

        $tasks = $query
            ->orderBy(
                CrewExecution::withoutGlobalScopes()
                    ->select('created_at')
                    ->whereColumn('crew_executions.id', 'crew_task_executions.crew_execution_id')
                    ->limit(1),
            )
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit((int) $request->query('limit', 50))
            ->with(['crewExecution' => fn ($q) => $q->withoutGlobalScopes()->select(['id', 'crew_id'])])
            ->get();

        $data = [];
        foreach ($tasks as $task) {
            $data[] = $this->toQueueItem($task);
        }

        return response()->json(['data' => $data]);
    }

    /**
     * Only queue metadata: output, input_context and error_metadata are never exposed.
     *
     * @return array<string, mixed>
     */
    private function toQueueItem(CrewTaskExecution $task): array
    {
        $status = $task->getAttribute('status');
        $run = $task->getRelation('crewExecution');

        return [
            'id' => $task->getKey(),
            'crew_execution_id' => $task->getAttribute('crew_execution_id'),
            'crew_id' => $run instanceof CrewExecution ? $run->getAttribute('crew_id') : null,
            'title' => $task->getAttribute('title'),
            'description' => $task->getAttribute('description'),
            'status' => $status instanceof CrewTaskStatus ? $status->value : $status,
            'agent_id' => $task->getAttribute('agent_id'),
            'external_agent_id' => $task->getAttribute('external_agent_id'),
            'sort_order' => $task->getAttribute('sort_order'),
            'depends_on' => $task->getAttribute('depends_on') ?? [],
            'attempt_number' => $task->getAttribute('attempt_number'),
            'claimed_at' => $this->isoDate($task->getAttribute('claimed_at')),
            'created_at' => $this->isoDate($task->getAttribute('created_at')),
        ];
    }

    private function isoDate(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->toIso8601String() : null;
    }
}
