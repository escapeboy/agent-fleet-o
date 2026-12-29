<?php

namespace App\Livewire\Crews;

use App\Domain\Crew\Actions\CreateCrewFromTemplateAction;
use App\Domain\Crew\Actions\ImportCrewYamlAction;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Exceptions\CrewTemplateLimitException;
use App\Domain\Crew\Models\Crew;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class CrewListPage extends Component
{
    use WithFileUploads, WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $statusFilter = '';

    public string $sortField = 'created_at';

    public string $sortDirection = 'desc';

    public bool $showTemplates = false;

    public bool $showImportModal = false;

    /** @var TemporaryUploadedFile|null */
    public $importFile = null;

    /** Pasted YAML; also the error key of ImportCrewYamlAction and CrewYamlSerializer. */
    public string $yamlImport = '';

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

    public function closeImport(): void
    {
        $this->reset(['showImportModal', 'importFile', 'yamlImport']);
        $this->resetValidation();
    }

    public function importYaml(ImportCrewYamlAction $action): void
    {
        Gate::authorize('edit-content');

        $teamId = auth()->user()?->current_team_id;
        abort_if($teamId === null, 403);

        $this->resetValidation();

        $this->validate([
            'importFile' => ['nullable', 'file', 'extensions:yaml,yml', 'max:64'],
        ]);

        $yaml = $this->importFile !== null ? (string) $this->importFile->get() : $this->yamlImport;

        // Windows editors may save a UTF-8 byte order mark, which the parser reads as part of the first key.
        if (str_starts_with($yaml, "\xEF\xBB\xBF")) {
            $yaml = substr($yaml, 3);
        }

        if (trim($yaml) === '') {
            $this->addError('yamlImport', 'Choose a YAML file or paste the YAML.');

            return;
        }

        $result = $action->execute($yaml, (string) $teamId, (string) auth()->id());

        if ($result['crew'] === null) {
            $this->addError('yamlImport', 'These agents were not found in this team: '.implode(', ', $result['unresolved_agents']).'. Create them or change the names in the YAML, then import again.');

            return;
        }

        $this->closeImport();
        session()->flash('message', "Crew '{$result['crew']->name}' imported as a draft.");
        $this->redirect(route('crews.show', $result['crew']));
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
