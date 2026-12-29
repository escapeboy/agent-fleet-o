<?php

namespace App\Livewire\Crews;

use App\Domain\Crew\Actions\CreateCrewFromTemplateAction;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Exceptions\CrewTemplateLimitException;
use App\Domain\Crew\Models\Crew;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class CrewListPage extends Component
{
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $statusFilter = '';

    public string $sortField = 'created_at';

    public string $sortDirection = 'desc';

    public bool $showTemplates = false;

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

    public function clearFilters(): void
    {
        $this->reset(['search', 'statusFilter']);
        $this->resetPage();
    }

    public function createFromTemplate(string $slug, CreateCrewFromTemplateAction $action): void
    {
        Gate::authorize('edit-content');

        $team = auth()->user()?->currentTeam;
        abort_if($team === null, 403);

        $this->resetValidation();

        try {
            $crew = $action->execute($slug, $team, (string) auth()->id());
        } catch (CrewTemplateLimitException|InvalidArgumentException|ValidationException $e) {
            $this->addError('template', $e->getMessage());

            return;
        }

        session()->flash('message', 'Crew created. Enter a goal to run it.');
        $this->redirect(route('crews.execute', $crew));
    }

    public function render()
    {
        $query = Crew::query()
            ->withCount(['members', 'executions']);

        if ($this->search) {
            $query->where(function ($q) {
                $q->where('name', 'ilike', "%{$this->search}%")
                    ->orWhere('description', 'ilike', "%{$this->search}%");
            });
        }

        if ($this->statusFilter) {
            $query->where('status', $this->statusFilter);
        }

        $query->orderBy($this->sortField, $this->sortDirection);

        return view('livewire.crews.crew-list-page', [
            'crews' => $query->paginate(20),
            'statuses' => CrewStatus::cases(),
            'canCreate' => true,
            'templates' => config('crew-templates'),
            'canUseTemplates' => Gate::allows('edit-content'),
        ])->layout('layouts.app', ['header' => 'Crews']);
    }
}
