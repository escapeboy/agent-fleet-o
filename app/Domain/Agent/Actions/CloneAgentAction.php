<?php

namespace App\Domain\Agent\Actions;

use App\Domain\Agent\Enums\AgentPolicyStatus;
use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentHook;
use App\Domain\Agent\Models\AgentPolicy;
use App\Domain\Agent\Models\AgentRuntimeState;
use App\Domain\AgentChatProtocol\Enums\AgentChatVisibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Duplicate an agent with its configuration and attachments. The copy stays in
 * the source team, is created disabled and starts with fresh runtime state.
 */
class CloneAgentAction
{
    private const PIVOT_TABLES = ['agent_tool', 'agent_skill', 'agent_toolset', 'agent_knowledge_base'];

    public function __construct(private readonly CreateAgentPolicyAction $createPolicy) {}

    public function execute(Agent $source, ?string $name = null, ?string $userId = null): Agent
    {
        $teamId = $source->team_id;
        if ($teamId === null) {
            throw new InvalidArgumentException('Platform agents cannot be cloned.');
        }

        $name = trim((string) $name);
        if ($name === '') {
            $suffix = ' (copy)';
            $name = mb_substr($source->name, 0, 255 - mb_strlen($suffix)).$suffix;
        }

        return DB::transaction(function () use ($source, $teamId, $name, $userId): Agent {
            $clone = $source->replicate();
            $clone->forceFill($this->resetAttributes($source) + [
                'name' => $name,
                'slug' => $this->uniqueSlug($name, $teamId),
                'status' => AgentStatus::Disabled,
            ]);
            $clone->save();

            AgentRuntimeState::create([
                'agent_id' => $clone->id,
                'team_id' => $teamId,
            ]);

            $this->copyPivots($source, $clone);
            $this->copyHooks($source, $clone, $teamId);
            $this->copyPolicy($source, $clone, $teamId, $userId);

            return $clone;
        });
    }

    /**
     * Runtime state starts fresh, and nothing that publishes or triggers the
     * agent is carried over.
     *
     * @return array<string, mixed>
     */
    private function resetAttributes(Agent $source): array
    {
        /** @var array<string, mixed>|null $heartbeat */
        $heartbeat = $source->getAttribute('heartbeat_definition');
        if ($heartbeat !== null) {
            $heartbeat['enabled'] = false;
            unset($heartbeat['next_run_at']);
        }

        $config = $source->config;
        if ($config !== null) {
            // The copy is not attached to a chatbot; the flag would hide it from agent lists.
            unset($config['is_chatbot_agent']);
        }

        return [
            'budget_spent_credits' => 0,
            'budget_period_started_at' => null,
            'budget_warned_at' => null,
            'last_health_check' => null,
            'equivocation_count' => 0,
            'last_equivocated_at' => null,
            'risk_score' => null,
            'risk_profile' => null,
            'risk_profile_updated_at' => null,
            'chat_protocol_enabled' => false,
            'chat_protocol_visibility' => AgentChatVisibility::Private,
            'chat_protocol_slug' => null,
            'chat_protocol_secret' => null,
            'mcp_endpoint_enabled' => false,
            'run_window_count' => 0,
            'run_window_started_at' => null,
            'run_cap_notified_at' => null,
            'heartbeat_definition' => $heartbeat,
            'config' => $config,
        ];
    }

    private function uniqueSlug(string $name, string $teamId): string
    {
        // Leave room for the numeric suffix within the slug column.
        $baseSlug = Str::limit(Str::slug($name) ?: 'agent', 240, '');
        $slug = $baseSlug;
        $suffix = 1;
        // Without global scopes: soft-deleted rows are covered by the unique index too.
        while (Agent::withoutGlobalScopes()->where('team_id', $teamId)->where('slug', $slug)->exists()) {
            $slug = $baseSlug.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }

    /**
     * Raw rows: every column is copied, and JSON values are not encoded again by
     * the pivot casts.
     */
    private function copyPivots(Agent $source, Agent $clone): void
    {
        $now = now();

        foreach (self::PIVOT_TABLES as $table) {
            $rows = DB::table($table)->where('agent_id', $source->id)->get()
                ->map(fn (object $row): array => array_merge((array) $row, [
                    'agent_id' => $clone->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]))
                ->all();

            DB::table($table)->insert($rows);
        }
    }

    private function copyHooks(Agent $source, Agent $clone, string $teamId): void
    {
        $hooks = AgentHook::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('agent_id', $source->id)
            ->get();

        foreach ($hooks as $hook) {
            $copy = $hook->replicate();
            $copy->agent_id = $clone->id;
            $copy->save();
        }
    }

    private function copyPolicy(Agent $source, Agent $clone, string $teamId, ?string $userId): void
    {
        $policy = AgentPolicy::withoutGlobalScopes()
            ->with(['currentVersion' => fn ($query) => $query->withoutGlobalScopes()])
            ->where('team_id', $teamId)
            ->where('agent_id', $source->id)
            ->where('status', AgentPolicyStatus::Active)
            ->latest('updated_at')
            ->first();

        if ($policy?->currentVersion === null) {
            return;
        }

        $this->createPolicy->execute(
            teamId: $teamId,
            name: $policy->name,
            agentId: $clone->id,
            rules: $policy->currentVersion->rules,
            enabled: $policy->enabled,
            createdBy: $userId,
        );
    }
}
