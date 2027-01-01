<?php

namespace App\Domain\Agent\Actions;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentConfigRevision;
use App\Domain\Budget\Services\CostCalculator;
use Illuminate\Support\Facades\DB;

class RollbackAgentConfigAction
{
    public function __construct(
        private readonly RecordAgentConfigRevisionAction $recordRevision,
        private readonly CostCalculator $costCalculator,
    ) {}

    /**
     * Roll back an agent's configuration to the state captured in a specific revision.
     *
     * Creates a new revision with source='rollback' pointing to the source revision.
     */
    public function execute(
        Agent $agent,
        AgentConfigRevision $revision,
        ?string $userId = null,
    ): Agent {
        // The "target" state is what the config was BEFORE the revision was applied
        /** @var array<string, mixed> $targetConfig */
        $targetConfig = $revision->getAttribute('before_config');

        return DB::transaction(function () use ($agent, $revision, $targetConfig, $userId) {
            // Record the rollback as a new revision (before applying the change)
            $this->recordRevision->execute(
                agent: $agent,
                newData: $targetConfig,
                source: 'rollback',
                userId: $userId,
                rolledBackFromRevisionId: $revision->id,
                notes: "Rolled back to state before revision {$revision->id}",
            );

            $update = $targetConfig;
            $provider = $targetConfig['provider'] ?? $agent->provider;
            $model = $targetConfig['model'] ?? $agent->model;

            // The cost columns follow the model, as on a manual edit.
            if ($provider !== $agent->provider || $model !== $agent->model) {
                $pricing = $this->costCalculator->pricing($provider, $model);
                $update['cost_per_1k_input'] = $pricing['input'] ?? 0;
                $update['cost_per_1k_output'] = $pricing['output'] ?? 0;
            }

            $agent->update($update);
            $agent->refresh();

            return $agent;
        });
    }
}
