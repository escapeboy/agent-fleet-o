<?php

namespace App\Livewire\Agents;

use App\Domain\Agent\Actions\ImportAgentWorkspaceAction;
use App\Domain\Agent\Actions\RestoreAgentAction;
use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Evolution\Enums\EvolutionProposalStatus;
use App\Domain\Shared\Models\Team;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class AgentListPage extends Component
{
    use WithFileUploads, WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $statusFilter = '';

    #[Url]
    public string $scopeFilter = 'all';

    /** '' = all owners, 'mine', 'unassigned', or a team member's user id. */
    #[Url]
    public string $ownerFilter = '';

    /** '' = any last run, 'failed' = the newest run failed. */
    #[Url]
    public string $lastRunFilter = '';

    #[Url]
    public bool $showDeleted = false;

    public string $sortField = 'created_at';

    public string $sortDirection = 'desc';

    // Import
    public $importFile = null;

    public string $importMode = 'create';

    public ?string $mergeAgentId = null;

    public bool $showImportModal = false;

    public function sortBy(string $field): void
    {
        if ($this->sortField === $field) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortField = $field;
            $this->sortDirection = 'asc';
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedOwnerFilter(): void
    {
        $this->resetPage();
    }

    public function updatedLastRunFilter(): void
    {
        $this->resetPage();
    }

    public function updatedShowDeleted(): void
    {
        $this->resetPage();
    }

    public function restoreAgent(string $agentId, RestoreAgentAction $action): void
    {
        $this->authorize('edit-content');

        // A non-UUID would raise a PostgreSQL 22P02 (500).
        abort_unless(Str::isUuid($agentId), 404);

        $agent = $this->restorableAgentsQuery()->findOrFail($agentId);

        try {
            $restored = $action->execute($agent, userId: auth()->id());
        } catch (DomainException) {
            abort(404);
        }

        session()->flash('message', 'Agent restored. It is disabled and ready for review.');
        $this->redirect(route('agents.show', $restored));
    }

    /**
     * Deleted agents of the current team that the user may see and restore.
     *
     * @return Builder<Agent>
     */
    private function restorableAgentsQuery(): Builder
    {
        return Agent::query()
            ->restorable()
            ->recoverableBy(auth()->user());
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'statusFilter', 'scopeFilter', 'ownerFilter', 'lastRunFilter']);
        $this->resetPage();
    }

    public function importWorkspace(): void
    {
        $this->authorize('edit-content');

        $this->validate(['importFile' => 'required|file|mimes:zip,yaml,yml|max:10240']);

        $action = app(ImportAgentWorkspaceAction::class);
        $result = $action->execute(
            $this->importFile,
            auth()->user()->current_team_id,
            $this->importMode,
            $this->mergeAgentId,
        );

        $this->showImportModal = false;
        $this->importFile = null;
        $this->importMode = 'create';
        $this->mergeAgentId = null;

        session()->flash('message', "Agent imported: {$result['agent_name']}");
        $this->redirect(route('agents.show', $result['agent_id']));
    }

    public function render()
    {
        $query = Agent::query()->notChatbotAgent()
            ->with('owner:id,name')
            ->withCount('skills')
            ->withCount(['evolutionProposals as pending_evolution_proposals_count' => fn ($q) => $q->where('status', EvolutionProposalStatus::Pending)])
            ->withLatestExecution();

        if ($this->lastRunFilter === 'failed') {
            $query->whereLatestExecutionStatus('failed');
        } elseif ($this->lastRunFilter !== '') {
            $this->lastRunFilter = '';
        }

        if ($this->search) {
            $query->where(function ($q) {
                $q->where('name', 'ilike', "%{$this->search}%")
                    ->orWhere('role', 'ilike', "%{$this->search}%")
                    ->orWhere('goal', 'ilike', "%{$this->search}%");
            });
        }

        if ($this->statusFilter) {
            $query->where('status', $this->statusFilter);
        }

        if ($this->scopeFilter !== 'all') {
            $query->where('scope', $this->scopeFilter);
        }

        if ($this->ownerFilter === 'mine') {
            $query->where('owner_user_id', auth()->id());
        } elseif ($this->ownerFilter === 'unassigned') {
            $query->whereNull('owner_user_id');
        } elseif ($this->ownerFilter !== '') {
            // User-controlled via #[Url]: a non-UUID would raise a PostgreSQL 22P02 (500), so reset it.
            if (Str::isUuid($this->ownerFilter)) {
                $query->where('owner_user_id', $this->ownerFilter);
            } else {
                $this->ownerFilter = '';
            }
        }

        if (auth()->check()) {
            $query->visibleTo(auth()->user());
        }

        $team = Team::find(auth()->user()?->current_team_id);
        $teamMembers = $team
            ? $team->users()->orderBy('name')->get(['users.id', 'users.name'])
            : collect();

        $allowedSorts = ['name', 'created_at', 'status', 'updated_at', 'provider', 'model'];
        $sortField = in_array($this->sortField, $allowedSorts) ? $this->sortField : 'created_at';
        $query->orderBy($sortField, $this->sortDirection);

        if ($this->showDeleted) {
            $query = $this->restorableAgentsQuery()
                ->with('owner:id,name')
                ->orderByDesc('deleted_at');
        }

        return view('livewire.agents.agent-list-page', [
            'agents' => $query->paginate(20),
            'statuses' => AgentStatus::cases(),
            'canCreate' => true,
            'teamMembers' => $teamMembers,
        ])->layout('layouts.app', ['header' => 'Agents']);
    }
}
