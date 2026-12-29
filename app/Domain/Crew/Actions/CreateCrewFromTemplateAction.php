<?php

namespace App\Domain\Crew\Actions;

use App\Domain\Agent\Actions\CreateAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Exceptions\CrewTemplateLimitException;
use App\Domain\Crew\Models\Crew;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Services\ProviderResolver;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CreateCrewFromTemplateAction
{
    /**
     * Create the agents and the Active crew of a template in config/crew-templates.php.
     *
     * Optional limit check: an edition may bind 'plan.structural_gate' to a
     * callable (string $teamId, string $metric, int $adding): ?string. It is
     * asked about 'agents' and 'crews' before anything is written. Null means
     * allowed; a string is the refusal message. Without a binding there is no limit.
     *
     * @throws InvalidArgumentException when the template does not exist
     * @throws CrewTemplateLimitException when the limit check refuses
     */
    public function execute(string $slug, Team $team, string $userId): Crew
    {
        $template = collect(config('crew-templates'))->firstWhere('slug', $slug);

        if ($template === null) {
            throw new InvalidArgumentException("Unknown crew template '{$slug}'.");
        }

        $llm = app(ProviderResolver::class)->resolve(team: $team);

        return DB::transaction(function () use ($template, $team, $userId, $llm): Crew {
            // Serialises simultaneous requests, so each limit check sees the other's rows.
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            $this->checkLimit($team->id, 'agents', 2 + count($template['workers']));
            $this->checkLimit($team->id, 'crews', 1);

            $createAgent = app(CreateAgentAction::class);
            $create = fn (array $agent): Agent => $createAgent->execute(
                name: $agent['name'],
                provider: $llm['provider'],
                model: $llm['model'],
                capabilities: $agent['capabilities'],
                teamId: $team->id,
                role: $agent['role'],
                goal: $agent['goal'],
                backstory: $agent['backstory'],
            );

            $coordinator = $create($template['coordinator']);
            $workerIds = array_map(fn (array $worker): string => $create($worker)->id, $template['workers']);
            $qa = $create($template['qa']);

            $crew = app(CreateCrewAction::class)->execute(
                userId: $userId,
                name: $template['name'],
                coordinatorAgentId: $coordinator->id,
                qaAgentId: $qa->id,
                description: $template['description'],
                processType: CrewProcessType::from($template['process_type']),
                maxTaskIterations: $template['max_task_iterations'],
                qualityThreshold: $template['quality_threshold'],
                workerAgentIds: $workerIds,
                teamId: $team->id,
            );

            $crew->update(['status' => CrewStatus::Active]);

            return $crew;
        });
    }

    private function checkLimit(string $teamId, string $metric, int $adding): void
    {
        if (! app()->bound('plan.structural_gate')) {
            return;
        }

        $refusal = app('plan.structural_gate')($teamId, $metric, $adding);

        if ($refusal !== null) {
            throw new CrewTemplateLimitException($refusal);
        }
    }
}
