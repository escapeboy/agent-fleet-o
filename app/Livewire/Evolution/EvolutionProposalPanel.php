<?php

namespace App\Livewire\Evolution;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Evolution\Actions\AnalyzeExecutionForEvolutionAction;
use App\Domain\Evolution\Actions\ApplyEvolutionProposalAction;
use App\Domain\Evolution\Enums\EvolutionProposalStatus;
use App\Domain\Evolution\Models\EvolutionProposal;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

class EvolutionProposalPanel extends Component
{
    public Agent $agent;

    public ?string $error = null;

    public ?string $success = null;

    public bool $analyzing = false;

    public function analyze(): void
    {
        Gate::authorize('edit-content');

        $this->error = null;
        $this->success = null;

        try {
            /** @var AgentExecution|null $latestExecution */
            $latestExecution = $this->agent->executions()->latest()->first();

            $proposal = app(AnalyzeExecutionForEvolutionAction::class)->execute(
                $this->agent,
                $latestExecution,
            );

            $this->success = $proposal !== null
                ? 'Analysis complete. New evolution proposal created.'
                : 'Analysis complete. Agent is performing well — no changes proposed (KEEP_BASE).';
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
        }
    }

    public function approve(string $proposalId): void
    {
        Gate::authorize('edit-content');

        $proposal = EvolutionProposal::findOrFail($proposalId);
        $proposal->update([
            'status' => EvolutionProposalStatus::Approved,
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        $this->success = 'Proposal approved. You can now apply it.';
    }

    public function apply(string $proposalId): void
    {
        Gate::authorize('edit-content');

        $this->error = null;

        try {
            $proposal = EvolutionProposal::findOrFail($proposalId);

            app(ApplyEvolutionProposalAction::class)->execute(
                $proposal,
                auth()->id(),
            );

            $this->agent->refresh();
            $this->success = 'Evolution applied to agent successfully.';
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
        }
    }

    public function reject(string $proposalId): void
    {
        Gate::authorize('edit-content');

        $proposal = EvolutionProposal::findOrFail($proposalId);
        $proposal->update([
            'status' => EvolutionProposalStatus::Rejected,
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        $this->success = 'Proposal rejected.';
    }

    public function render()
    {
        $proposals = EvolutionProposal::where('agent_id', $this->agent->id)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        return view('livewire.evolution.evolution-proposal-panel', [
            'proposals' => $proposals,
        ]);
    }
}
