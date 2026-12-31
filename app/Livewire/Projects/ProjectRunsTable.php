<?php

namespace App\Livewire\Projects;

use App\Domain\Credential\Services\SecretRedactor;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithPagination;

class ProjectRunsTable extends Component
{
    use WithPagination;

    public Project $project;

    public string $statusFilter = '';

    public function mount(Project $project): void
    {
        $this->project = $project;
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function render()
    {
        $query = ProjectRun::where('project_id', $this->project->id)
            ->withCount('artifacts')
            ->orderByDesc('created_at');

        if ($this->statusFilter) {
            $query->where('status', $this->statusFilter);
        }

        $runs = $query->paginate(20);

        $runErrors = [];

        foreach ($runs->items() as $run) {
            if ($run->getRawOriginal('status') !== ProjectRunStatus::Failed->value || blank($run->error_message)) {
                continue;
            }

            // Redact the full text before any cut, so a cut cannot leave part of a secret behind.
            $text = $this->redactedError($run->error_message);
            $squished = Str::squish($text);
            $preview = Str::limit($squished, 80);

            $runErrors[$run->id] = [
                'preview' => $preview,
                'text' => Str::substr($text, 0, 5000),
                'truncated' => Str::length($text) > 5000,
                'expandable' => $preview !== $squished,
            ];
        }

        return view('livewire.projects.project-runs-table', [
            'runs' => $runs,
            'runErrors' => $runErrors,
        ]);
    }

    private function redactedError(string $error): string
    {
        try {
            return (string) app(SecretRedactor::class)->redact($error);
        } catch (\Throwable $e) {
            report($e);

            return SecretRedactor::FAILED;
        }
    }
}
