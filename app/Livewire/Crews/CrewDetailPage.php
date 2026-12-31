<?php

namespace App\Livewire\Crews;

use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Services\BudgetCapPermission;
use App\Domain\Crew\Actions\EnableCrewRunShareAction;
use App\Domain\Crew\Actions\ExportCrewYamlAction;
use App\Domain\Crew\Actions\ReorderCrewMembersAction;
use App\Domain\Crew\Actions\RerunCrewTaskAction;
use App\Domain\Crew\Actions\RetryCrewFinalQaAction;
use App\Domain\Crew\Actions\RevokeCrewRunShareAction;
use App\Domain\Crew\Actions\UpdateCrewAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Crew\Models\CrewTaskExecution;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CrewDetailPage extends Component
{
    use WithPagination;

    public Crew $crew;

    public string $activeTab = 'overview';

    public string $orgChartView = 'chart';

    // Editing state
    public bool $editing = false;

    public string $editName = '';

    public string $editDescription = '';

    public string $editProcessType = '';

    public string $editCoordinatorId = '';

    public string $editQaId = '';

    public array $editWorkerIds = [];

    /**
     * Per-worker constraint overrides keyed by agent_id.
     *
     * @var array<string, array{tool_allowlist: string, max_steps: string, max_credits: string}>
     */
    public array $editWorkerConstraints = [];

    public int $editMaxIterations = 3;

    public float $editQualityThreshold = 0.70;

    /** Per-run credit cap; empty means no cap. */
    public string $editMaxCreditsPerRun = '';

    // Inline member policy editing state
    public ?string $editingMemberId = null;

    public string $editMemberToolAllowlist = '';

    public string $editMemberMaxSteps = '';

    public string $editMemberMaxCredits = '';

    /** The run whose share dialog is open. */
    #[Locked]
    public ?string $shareRunId = null;

    public int $shareExpiresInDays = EnableCrewRunShareAction::DEFAULT_DAYS;

    public bool $shareShowCosts = false;

    public function mount(Crew $crew): void
    {
        $this->crew = $crew;
    }

    public function downloadYaml(): StreamedResponse
    {
        abort_unless($this->crew->team_id === auth()->user()->current_team_id, 403);

        $crew = $this->crew;
        $yaml = app(ExportCrewYamlAction::class)->execute($crew)['yaml'];
        $filename = (Str::slug($crew->name) ?: 'crew').'.crew.yaml';

        return response()->streamDownload(function () use ($yaml): void {
            echo $yaml;
        }, $filename, ['Content-Type' => 'application/yaml']);
    }

    public function toggleStatus(): void
    {
        Gate::authorize('edit-content');

        $newStatus = $this->crew->status === CrewStatus::Active
            ? CrewStatus::Archived
            : CrewStatus::Active;

        $this->crew->update(['status' => $newStatus]);
        $this->crew->refresh();
    }

    public function activate(): void
    {
        Gate::authorize('edit-content');

        $this->crew->update(['status' => CrewStatus::Active]);
        $this->crew->refresh();
    }

    public function startEdit(): void
    {
        $this->editName = $this->crew->name;
        $this->editDescription = $this->crew->description ?? '';
        $this->editProcessType = $this->crew->process_type->value;
        $this->editCoordinatorId = $this->crew->coordinator_agent_id;
        $this->editQaId = $this->crew->qa_agent_id;
        $workerMembers = $this->crew->workerMembers()->get();
        $this->editWorkerIds = $workerMembers->pluck('agent_id')->toArray();
        // Populate existing constraint values for each current worker
        $this->editWorkerConstraints = [];
        foreach ($workerMembers as $member) {
            $this->editWorkerConstraints[$member->agent_id] = [
                'tool_allowlist' => implode(', ', $member->tool_allowlist ?? []),
                'max_steps' => $member->max_steps !== null ? (string) $member->max_steps : '',
                'max_credits' => $member->max_credits !== null ? (string) $member->max_credits : '',
            ];
        }
        $this->editMaxIterations = $this->crew->max_task_iterations;
        $this->editQualityThreshold = $this->crew->quality_threshold;
        $this->editMaxCreditsPerRun = $this->crew->max_credits_per_run !== null ? (string) $this->crew->max_credits_per_run : '';
        $this->editing = true;
    }

    public function cancelEdit(): void
    {
        $this->editing = false;
        $this->resetValidation();
    }

    public function toggleWorker(string $agentId): void
    {
        if (in_array($agentId, $this->editWorkerIds)) {
            $this->editWorkerIds = array_values(array_diff($this->editWorkerIds, [$agentId]));
            unset($this->editWorkerConstraints[$agentId]);
        } else {
            $this->editWorkerIds[] = $agentId;
            $this->editWorkerConstraints[$agentId] ??= ['tool_allowlist' => '', 'max_steps' => '', 'max_credits' => ''];
        }
    }

    /**
     * Open inline constraint editor for a specific crew member.
     */
    public function startEditMemberPolicy(string $memberId): void
    {
        $member = CrewMember::find($memberId);
        if (! $member || $member->crew_id !== $this->crew->id) {
            return;
        }

        $this->editingMemberId = $memberId;
        $this->editMemberToolAllowlist = implode(', ', $member->tool_allowlist ?? []);
        $this->editMemberMaxSteps = $member->max_steps !== null ? (string) $member->max_steps : '';
        $this->editMemberMaxCredits = $member->max_credits !== null ? (string) $member->max_credits : '';
    }

    /**
     * Save inline constraint edits for a specific crew member.
     */
    public function saveMemberPolicy(UpdateCrewAction $action): void
    {
        Gate::authorize('edit-content');

        $this->validate([
            'editMemberMaxSteps' => 'nullable|integer|min:1|max:100',
            'editMemberMaxCredits' => 'nullable|integer|min:1|max:1000000',
        ]);

        $member = CrewMember::find($this->editingMemberId);
        if (! $member || $member->crew_id !== $this->crew->id) {
            $this->editingMemberId = null;

            return;
        }

        $action->updateMemberPolicy($member, [
            'tool_allowlist' => $this->editMemberToolAllowlist,
            'max_steps' => $this->editMemberMaxSteps,
            'max_credits' => $this->editMemberMaxCredits,
        ]);

        $this->editingMemberId = null;
        $this->resetValidation();
        session()->flash('message', "Member policy updated for {$member->agent->name}.");
    }

    /**
     * Cancel inline member policy editing.
     */
    public function cancelMemberPolicy(): void
    {
        $this->editingMemberId = null;
        $this->resetValidation();
    }

    public function save(UpdateCrewAction $action): void
    {
        Gate::authorize('edit-content');

        $teamId = auth()->user()->current_team_id;

        $this->validate([
            'editName' => 'required|min:2|max:255',
            'editCoordinatorId' => "required|exists:agents,id,team_id,{$teamId}",
            'editQaId' => "required|exists:agents,id,team_id,{$teamId}|different:editCoordinatorId",
            'editProcessType' => 'required|in:sequential,parallel,hierarchical',
            'editMaxIterations' => 'required|integer|min:1|max:10',
            'editQualityThreshold' => 'required|numeric|min:0|max:1',
            'editMaxCreditsPerRun' => 'nullable|integer|min:1',
        ]);

        // Spending limits: only the team owner or an admin may change the per-run cap.
        $newCap = (int) $this->editMaxCreditsPerRun > 0 ? (int) $this->editMaxCreditsPerRun : null;
        if ($newCap !== $this->crew->max_credits_per_run && ! BudgetCapPermission::canChange(auth()->user(), $this->crew->team_id)) {
            $this->addError('editMaxCreditsPerRun', BudgetCapPermission::DENIED_MESSAGE);

            return;
        }

        try {
            $action->execute(
                crew: $this->crew,
                name: $this->editName,
                description: $this->editDescription ?: null,
                coordinatorAgentId: $this->editCoordinatorId,
                qaAgentId: $this->editQaId,
                processType: CrewProcessType::from($this->editProcessType),
                maxTaskIterations: $this->editMaxIterations,
                qualityThreshold: $this->editQualityThreshold,
                workerAgentIds: $this->editWorkerIds,
                workerConstraints: $this->editWorkerConstraints,
                // Empty field clears the cap (0), otherwise set it
                maxCreditsPerRun: $this->editMaxCreditsPerRun === '' ? 0 : (int) $this->editMaxCreditsPerRun,
            );

            $this->crew->refresh();
            $this->editing = false;
            session()->flash('message', 'Crew updated successfully.');
        } catch (\InvalidArgumentException $e) {
            $this->addError('editCoordinatorId', $e->getMessage());
        }
    }

    /**
     * Persist a new worker ordering. Called from the org-chart drag/drop handler.
     *
     * @param  array<int, string>  $orderedMemberIds
     */
    public function reorderWorkers(array $orderedMemberIds, ReorderCrewMembersAction $action): void
    {
        Gate::authorize('edit-content');

        try {
            $action->execute($this->crew, $orderedMemberIds);
        } catch (\InvalidArgumentException $e) {
            $this->addError('crew', $e->getMessage());

            return;
        }

        $this->crew->load('members.agent');
        session()->flash('message', 'Worker order updated.');
    }

    /**
     * Run one task of a completed run again, with the tasks that depend on it.
     */
    public function rerunTask(string $executionId, string $taskId, RerunCrewTaskAction $action): void
    {
        Gate::authorize('edit-content');

        $this->resetErrorBag('rerun');

        // Through the relation, so runs of another crew or team are not found.
        /** @var CrewExecution $execution */
        $execution = $this->crew->executions()->whereKey($executionId)->firstOrFail();

        try {
            $action->execute($execution, $taskId);
        } catch (InvalidCrewExecutionStateException $e) {
            $this->addError('rerun', $e->getMessage());
        }
    }

    /**
     * Run only the final quality check of a completed run again.
     */
    public function retryFinalQa(string $executionId, RetryCrewFinalQaAction $action): void
    {
        Gate::authorize('edit-content');

        $this->resetErrorBag('rerun');
        $execution = $this->findRun($executionId);

        try {
            $action->execute($execution);
        } catch (InvalidCrewExecutionStateException $e) {
            $this->addError('rerun', $e->getMessage());
        }
    }

    public function openShare(string $executionId): void
    {
        Gate::authorize('edit-content');
        $this->authorizeSharing();

        $this->shareRunId = $this->findRun($executionId)->id;
        $this->shareExpiresInDays = EnableCrewRunShareAction::DEFAULT_DAYS;
        $this->shareShowCosts = false;
        $this->resetErrorBag('share');
    }

    public function createShareLink(EnableCrewRunShareAction $action): void
    {
        Gate::authorize('edit-content');
        $this->authorizeSharing();
        $execution = $this->findRun((string) $this->shareRunId);

        $this->resetErrorBag('share');
        $this->validate(['shareExpiresInDays' => 'required|integer|in:7,30,90']);

        try {
            $action->execute($execution, auth()->user(), $this->shareExpiresInDays, $this->shareShowCosts);
        } catch (InvalidCrewExecutionStateException $e) {
            $this->addError('share', $e->getMessage());
        }
    }

    public function revokeShareLink(RevokeCrewRunShareAction $action): void
    {
        Gate::authorize('edit-content');
        $this->authorizeSharing();

        $action->execute($this->findRun((string) $this->shareRunId), auth()->user());
    }

    public function closeShare(): void
    {
        Gate::authorize('edit-content');
        $this->authorizeSharing();

        $this->shareRunId = null;
        $this->resetErrorBag('share');
    }

    /** The user's role in the crew's own team; the edit-content gate is checked by each caller. */
    private function authorizeSharing(): void
    {
        abort_unless(EnableCrewRunShareAction::canManage(auth()->user(), (string) $this->crew->team_id), 403);
    }

    /** Through the relation, so runs of another crew or team are not found. */
    private function findRun(string $executionId): CrewExecution
    {
        /** @var CrewExecution $execution */
        $execution = $this->crew->executions()->whereKey($executionId)->firstOrFail();

        return $execution;
    }

    public function deleteCrew(): void
    {
        Gate::authorize('edit-content');

        $this->crew->delete();
        session()->flash('message', 'Crew deleted.');
        $this->redirect(route('crews.index'));
    }

    /**
     * Resolve agent IDs currently executing tasks in the latest active CrewExecution.
     * Used to drive the pulse indicator on the org-chart.
     *
     * @return array<int, string>
     */
    private function resolveActiveAgentIds(): array
    {
        $latest = $this->crew->executions()
            ->whereIn('status', [CrewExecutionStatus::Executing, CrewExecutionStatus::Planning])
            ->latest()
            ->first();

        if (! $latest) {
            return [];
        }

        return $latest->taskExecutions()
            ->where('status', CrewTaskStatus::Running)
            ->whereNotNull('agent_id')
            ->pluck('agent_id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Summarise the crew's latest execution for the org chart: goal, run total,
     * per-branch (worker) task + spend, and the coordination+QA remainder.
     *
     * @return array{goal: ?string, totalCost: ?int, coordinationCost: ?int, branchCosts: array<string, int>, branchTasks: array<string, string>}
     */
    private function resolveOrgChartSummary(?CrewExecution $latest): array
    {
        if ($latest === null) {
            return [
                'goal' => null,
                'totalCost' => null,
                'coordinationCost' => null,
                'branchCosts' => [],
                'branchTasks' => [],
            ];
        }

        /** @var array<string, int> $branchCosts */
        $branchCosts = [];
        /** @var array<string, string> $branchTasks */
        $branchTasks = [];
        /** @var array<string, bool> $branchRunning */
        $branchRunning = [];

        // The relation is ordered by sort_order, so a later task always supersedes an
        // earlier one — unless the earlier one is running and the later one is not.
        /** @var CrewTaskExecution $task */
        foreach ($latest->taskExecutions as $task) {
            $key = $task->agent_id ?? $task->external_agent_id;
            if ($key === null) {
                continue;
            }
            $key = (string) $key;

            $branchCosts[$key] = ($branchCosts[$key] ?? 0) + (int) $task->cost_credits;

            // Larastan types the column as string, but the model casts it to the enum.
            $isRunning = $task->getAttribute('status') === CrewTaskStatus::Running;
            if ($isRunning || ! ($branchRunning[$key] ?? false)) {
                $branchTasks[$key] = (string) $task->title;
                $branchRunning[$key] = $isRunning;
            }
        }

        $totalCost = (int) $latest->total_cost_credits;

        // Tasks the coordinator assigned to itself (or to QA) are coordination spend,
        // not a worker branch — keep them in the remainder shown on the coordinator.
        $workerSpend = array_sum(array_diff_key(
            $branchCosts,
            array_flip(array_filter([(string) $this->crew->coordinator_agent_id, (string) $this->crew->qa_agent_id])),
        ));

        return [
            'goal' => (string) $latest->goal !== '' ? (string) $latest->goal : null,
            'totalCost' => $totalCost,
            'coordinationCost' => max(0, $totalCost - $workerSpend),
            'branchCosts' => $branchCosts,
            'branchTasks' => $branchTasks,
        ];
    }

    /**
     * One page of the crew's runs, newest first. The id breaks ties between equal
     * timestamps, so no run repeats or goes missing between pages.
     */
    private function paginatedRuns(): LengthAwarePaginator
    {
        return $this->crew->executions()
            ->with(['taskExecutions', 'artifacts'])
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'runsPage');
    }

    public function render()
    {
        $agents = Agent::where('status', AgentStatus::Active)->orderBy('name')->get();
        $members = $this->crew->members()->with('agent')->orderBy('sort_order')->get();
        // Only the Executions tab lists runs, so the polling Overview tab does not load them.
        if ($this->activeTab === 'executions') {
            $executions = $this->paginatedRuns();
            if ($executions->currentPage() > $executions->lastPage()) {
                $this->setPage($executions->lastPage(), 'runsPage');
                $executions = $this->paginatedRuns();
            }
            $executionCount = $executions->total();
        } else {
            $executions = collect();
            $executionCount = $this->crew->executions()->count();
        }

        $activeAgentIds = $this->resolveActiveAgentIds();
        // The org chart shows the latest run, whatever page of runs is open.
        $latestExecution = $this->activeTab === 'overview'
            ? $this->crew->executions()->with('taskExecutions')->orderByDesc('id')->first()
            : null;

        $rerunnableTasks = [];
        if ($this->activeTab === 'executions' && Gate::allows('edit-content')) {
            $rerun = app(RerunCrewTaskAction::class);
            /** @var CrewExecution $execution */
            foreach ($executions as $execution) {
                $rerunnableTasks[$execution->id] = $rerun->rerunnableTasks($execution);
            }
        }

        $retryableQaRuns = [];
        $pendingQaRuns = [];
        if ($this->activeTab === 'executions') {
            $retryQa = app(RetryCrewFinalQaAction::class);
            $canEdit = Gate::allows('edit-content');
            /** @var CrewExecution $execution */
            foreach ($executions as $execution) {
                if ($retryQa->isPending($execution)) {
                    $pendingQaRuns[] = $execution->id;
                } elseif ($canEdit && $retryQa->canRetry($execution)) {
                    $retryableQaRuns[] = $execution->id;
                }
            }
        }

        $canShare = Gate::allows('edit-content')
            && EnableCrewRunShareAction::canManage(auth()->user(), (string) $this->crew->team_id);

        return view('livewire.crews.crew-detail-page', [
            'canShare' => $canShare,
            // Larastan types the column as string, but the model casts it to the enum.
            'canRunAgain' => Gate::allows('edit-content') && $this->crew->getAttribute('status') === CrewStatus::Active,
            'shareRun' => $canShare && $this->shareRunId !== null
                ? $this->crew->executions()->whereKey($this->shareRunId)->first()
                : null,
            'agents' => $agents,
            'members' => $members,
            'executions' => $executions,
            'executionCount' => $executionCount,
            'rerunnableTasks' => $rerunnableTasks,
            'retryableQaRuns' => $retryableQaRuns,
            'pendingQaRuns' => $pendingQaRuns,
            'processTypes' => CrewProcessType::cases(),
            'activeAgentIds' => $activeAgentIds,
            'hasActiveExecution' => count($activeAgentIds) > 0,
            // Crew::executions() carries no generic annotation, so narrow explicitly for static analysis.
            'orgChartSummary' => $this->resolveOrgChartSummary($latestExecution instanceof CrewExecution ? $latestExecution : null),
        ])->layout('layouts.app', ['header' => $this->crew->name]);
    }
}
