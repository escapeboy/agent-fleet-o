<?php

namespace App\Domain\Crew\Actions;

use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewMemberRole;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Crew\Support\CrewYamlSerializer;
use App\Domain\Shared\Scopes\TeamScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Imports a crew YAML document (see CrewYamlSerializer) into a team as a new
 * draft crew. Agent refs resolve by slug, then by name, within that team only;
 * when the slug or name matches several agents the oldest one is used. When
 * any ref is unresolved nothing is written and the refs are returned.
 */
class ImportCrewYamlAction
{
    public function __construct(
        private readonly CrewYamlSerializer $serializer,
        private readonly CreateCrewAction $createCrew,
    ) {}

    /**
     * @return array{crew: ?Crew, unresolved_agents: list<string>}
     *
     * @throws ValidationException
     */
    public function execute(string $yaml, string $teamId, string $userId, ?string $nameOverride = null): array
    {
        $spec = $this->serializer->parse($yaml);

        $name = $nameOverride !== null && trim($nameOverride) !== '' ? trim($nameOverride) : $spec['name'];
        if ($name === null) {
            $this->fail('metadata.name is required when no name override is given.');
        }

        $refs = [$spec['coordinator']];
        if ($spec['qa'] !== null) {
            $refs[] = $spec['qa'];
        }
        foreach ($spec['members'] as $member) {
            $refs[] = $member['agent'];
        }
        $refs = array_values(array_unique($refs));

        /** @var array<string, Agent> $resolved */
        $resolved = [];
        $unresolved = [];
        foreach ($refs as $ref) {
            $agent = $this->resolveAgent($ref, $teamId);
            if ($agent === null) {
                $unresolved[] = $ref;
            } else {
                $resolved[$ref] = $agent;
            }
        }

        if ($unresolved !== []) {
            return ['crew' => null, 'unresolved_agents' => $unresolved];
        }

        foreach ($resolved as $agent) {
            if ($agent->status !== AgentStatus::Active) {
                $this->fail("Agent '{$agent->name}' is not active.");
            }
        }

        $coordinatorId = (string) $resolved[$spec['coordinator']]->id;
        $qaId = $spec['qa'] !== null ? (string) $resolved[$spec['qa']]->id : null;

        // CreateCrewAction drops workers that are the coordinator or QA, so do
        // the same here to keep created worker rows aligned with this list.
        $excluded = array_filter([$coordinatorId, $qaId ?? $coordinatorId]);
        $workers = [];
        $others = [];
        foreach ($spec['members'] as $member) {
            $agentId = (string) $resolved[$member['agent']]->id;
            if ($member['role'] === CrewMemberRole::Worker) {
                if (! in_array($agentId, $excluded, true)) {
                    $workers[] = ['agent_id' => $agentId] + $member;
                }
            } else {
                $others[] = ['agent_id' => $agentId] + $member;
            }
        }

        // crew_members has a unique (crew_id, agent_id) index: one row per agent.
        $seen = [];
        foreach (array_merge($workers, $others) as $member) {
            if (isset($seen[$member['agent_id']])) {
                $this->fail("Agent '{$member['agent']}' appears more than once in spec.members; each agent can hold only one member row.");
            }
            $seen[$member['agent_id']] = true;
        }

        $workerConstraints = [];
        foreach ($workers as $worker) {
            $workerConstraints[$worker['agent_id']] = [
                'tool_allowlist' => $worker['tool_allowlist'],
                'max_steps' => $worker['max_steps'],
                'max_credits' => $worker['max_credits'],
            ];
        }

        try {
            $crew = DB::transaction(function () use ($spec, $name, $userId, $teamId, $coordinatorId, $qaId, $workers, $others, $workerConstraints): Crew {
                $crew = $this->createCrew->execute(
                    userId: $userId,
                    name: $name,
                    coordinatorAgentId: $coordinatorId,
                    qaAgentId: $qaId,
                    description: $spec['description'],
                    processType: $spec['process_type'],
                    maxTaskIterations: $spec['max_task_iterations'],
                    qualityThreshold: $spec['quality_threshold'],
                    workerAgentIds: array_column($workers, 'agent_id'),
                    settings: $spec['settings'],
                    teamId: $teamId,
                    workerConstraints: $workerConstraints,
                );

                // Workers were created with sort_order = index; restore the
                // document's sort order and per-member config (incl. model override).
                $workerRows = CrewMember::query()
                    ->where('crew_id', $crew->id)
                    ->where('role', CrewMemberRole::Worker->value)
                    ->orderBy('sort_order')
                    ->get()
                    ->values();
                foreach ($workers as $index => $worker) {
                    $row = $workerRows->get($index);
                    if ($row instanceof CrewMember) {
                        $row->update([
                            'sort_order' => $worker['sort_order'],
                            'config' => $this->memberConfig($worker),
                        ]);
                    }
                }

                foreach ($others as $member) {
                    CrewMember::create([
                        'crew_id' => $crew->id,
                        'agent_id' => $member['agent_id'],
                        'role' => $member['role'],
                        'sort_order' => $member['sort_order'],
                        'config' => $this->memberConfig($member),
                    ]);
                }

                activity()
                    ->performedOn($crew)
                    ->withProperties([
                        'source' => 'yaml',
                        'member_count' => count($workers) + count($others),
                        'process_type' => $spec['process_type']->value,
                    ])
                    ->log('crew.imported');

                return $crew;
            });
        } catch (InvalidArgumentException $e) {
            $this->fail($e->getMessage());
        }

        return ['crew' => $crew->fresh(['members']), 'unresolved_agents' => []];
    }

    private function resolveAgent(string $ref, string $teamId): ?Agent
    {
        foreach (['slug', 'name'] as $column) {
            $agent = Agent::withoutGlobalScope(TeamScope::class)
                ->where('team_id', $teamId)
                ->where($column, $ref)
                ->orderBy('created_at')
                ->first();
            if ($agent !== null) {
                return $agent;
            }
        }

        return null;
    }

    /**
     * Same shape CreateCrewAction stores: only non-empty keys are set.
     *
     * @param  array{tool_allowlist: list<string>, max_steps: ?int, max_credits: ?int, model_override: array{provider: string, model: string}|null}  $member
     * @return array<string, mixed>
     */
    private function memberConfig(array $member): array
    {
        $config = [];
        $allowlist = array_values(array_filter(array_map('trim', $member['tool_allowlist']), fn (string $t) => $t !== ''));
        if ($allowlist !== []) {
            $config['tool_allowlist'] = $allowlist;
        }
        if ($member['max_steps'] !== null) {
            $config['max_steps'] = max(1, $member['max_steps']);
        }
        if ($member['max_credits'] !== null) {
            $config['max_credits'] = max(1, $member['max_credits']);
        }
        if ($member['model_override'] !== null) {
            $config['model_override'] = $member['model_override'];
        }

        return $config;
    }

    /**
     * @throws ValidationException
     */
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['yamlImport' => $message]);
    }
}
