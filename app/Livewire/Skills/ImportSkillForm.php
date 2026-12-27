<?php

namespace App\Livewire\Skills;

use App\Domain\Skill\Actions\ImportSkillFromAgentSkillsAction;
use App\Domain\Skill\Actions\ImportSkillFromGitHubAction;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

class ImportSkillForm extends Component
{
    public string $skillMd = '';

    public string $githubSource = '';

    /**
     * Result of a multi-skill import that has warnings.
     *
     * @var array{imported?: int, failed?: array<string, string>, flagged?: list<array{id: string, name: string, findings: list<array<string, string>>}>}
     */
    #[Locked]
    public array $importSummary = [];

    public function import(ImportSkillFromAgentSkillsAction $action)
    {
        Gate::authorize('edit-content');
        $this->importSummary = [];

        $this->validate([
            'skillMd' => 'required|string',
        ]);

        try {
            $skill = $action->execute(
                teamId: auth()->user()->current_team_id,
                skillMd: $this->skillMd,
                createdBy: auth()->id(),
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('skillMd', $e->getMessage());

            return null;
        }

        return $this->redirectRoute('skills.show', ['skill' => $skill->id], navigate: true);
    }

    public function importFromGitHub(ImportSkillFromGitHubAction $action)
    {
        Gate::authorize('edit-content');
        $this->importSummary = [];

        $this->validate([
            'githubSource' => 'required|string',
        ]);

        try {
            $result = $action->execute(
                teamId: auth()->user()->current_team_id,
                source: $this->githubSource,
                createdBy: auth()->id(),
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('githubSource', $e->getMessage());

            return null;
        }

        $imported = $result['imported'];

        if (count($imported) === 1 && $result['failed'] === []) {
            return $this->redirectRoute('skills.show', ['skill' => $imported[0]->id], navigate: true);
        }

        $flagged = [];
        foreach ($imported as $skill) {
            if ($skill->importScanFindings() !== []) {
                $flagged[] = ['id' => $skill->id, 'name' => $skill->name, 'findings' => $skill->importScanFindings()];
            }
        }

        // Stay here so the warnings are seen.
        if ($flagged !== []) {
            $this->importSummary = ['imported' => count($imported), 'failed' => $result['failed'], 'flagged' => $flagged];
            // A second submit of the same source would fail on the unique skill slugs.
            $this->reset('githubSource');

            return null;
        }

        session()->flash('status', sprintf(
            'Imported %d skill(s) from %s%s.',
            count($imported),
            $this->githubSource,
            $result['failed'] !== [] ? ', '.count($result['failed']).' skipped' : '',
        ));

        return $this->redirectRoute('skills.index', navigate: true);
    }

    public function render()
    {
        return view('livewire.skills.import-skill-form');
    }
}
