<?php

namespace App\Livewire\Policies;

use App\Domain\Agent\Actions\RollbackAgentPolicyAction;
use App\Domain\Agent\Actions\UpdateAgentPolicyAction;
use App\Domain\Agent\Models\AgentPolicy;
use App\Domain\Agent\Models\AgentPolicyVersion;
use App\Domain\Agent\Support\AgentPolicyYamlSerializer;
use App\Domain\Release\Services\Diff\JsonStructuralDiff;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PolicyDetailPage extends Component
{
    public AgentPolicy $policy;

    public string $yamlImport = '';

    public ?string $compareVersionId = null;

    // Route-model binding already applies TeamScope (foreign ids 404); assert
    // ownership explicitly so the mutation methods below can't act on another
    // team's policy even if the bound instance were ever set differently.
    public function mount(AgentPolicy $policy): void
    {
        abort_unless($policy->team_id === auth()->user()->current_team_id, 403);
        $this->policy = $policy;
    }

    public function toggleEnabled(): void
    {
        Gate::authorize('edit-content');

        app(UpdateAgentPolicyAction::class)->execute(
            policy: $this->policy,
            enabled: ! $this->policy->enabled,
            createdBy: auth()->id(),
        );
        $this->policy->refresh();
    }

    public function rollback(string $versionId): void
    {
        Gate::authorize('edit-content');

        app(RollbackAgentPolicyAction::class)->execute($this->policy, $versionId, auth()->id());
        $this->policy->refresh();
        session()->flash('status', 'Rolled back — a new version was minted.');
    }

    // Read-only: show the rule-level diff between an earlier version and the
    // current one. Scoped to this policy, so a foreign version id 404s.
    public function compare(string $versionId): void
    {
        abort_unless($this->policy->team_id === auth()->user()->current_team_id, 403);

        $version = AgentPolicyVersion::where('agent_policy_id', $this->policy->id)->findOrFail($versionId);
        $this->compareVersionId = $version->id;
    }

    public function clearCompare(): void
    {
        $this->compareVersionId = null;
    }

    /**
     * Versions written by UpdateAgentPolicyAction are stored without defaults,
     * so fill them in on both sides (as the YAML export does) before diffing.
     *
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     * @return array<int, array<string, mixed>>
     */
    private function diffRules(array $left, array $right): array
    {
        $defaults = config('agent_policies.default_rules', []);

        return (new JsonStructuralDiff)->diff(
            (string) json_encode(array_merge($defaults, $left)),
            (string) json_encode(array_merge($defaults, $right)),
        );
    }

    public function downloadYaml(): StreamedResponse
    {
        abort_unless($this->policy->team_id === auth()->user()->current_team_id, 403);

        $policy = $this->policy;
        $yaml = app(AgentPolicyYamlSerializer::class)->serialize($policy);
        $filename = (Str::slug($policy->name) ?: 'policy').'-v'.($policy->currentVersion->version ?? 1).'.policy.yaml';

        return response()->streamDownload(function () use ($yaml): void {
            echo $yaml;
        }, $filename, ['Content-Type' => 'application/yaml']);
    }

    public function importYaml(): void
    {
        Gate::authorize('edit-content');

        abort_unless($this->policy->team_id === auth()->user()->current_team_id, 403);

        $parsed = app(AgentPolicyYamlSerializer::class)->parse($this->yamlImport);

        app(UpdateAgentPolicyAction::class)->execute(
            policy: $this->policy,
            rules: $parsed['rules'],
            createdBy: auth()->id(),
            notes: 'Imported from YAML',
        );

        $this->yamlImport = '';
        $this->policy->refresh();
        session()->flash('status', 'Imported — a new version was minted.');
    }

    public function render()
    {
        $versions = AgentPolicyVersion::where('agent_policy_id', $this->policy->id)
            ->orderByDesc('version')
            ->get();

        $current = $this->policy->currentVersion;
        $compareVersion = null;
        $diff = null;
        if ($this->compareVersionId !== null) {
            $compareVersion = AgentPolicyVersion::where('agent_policy_id', $this->policy->id)
                ->findOrFail($this->compareVersionId);
            $diff = $this->diffRules($compareVersion->rules ?? [], $current->rules ?? []);
        }

        return view('livewire.policies.policy-detail-page', [
            'versions' => $versions,
            'current' => $current,
            'compareVersion' => $compareVersion,
            'diff' => $diff,
        ])->layout('layouts.app', ['header' => 'Policy: '.$this->policy->name]);
    }
}
