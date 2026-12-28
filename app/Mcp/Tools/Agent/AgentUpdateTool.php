<?php

namespace App\Mcp\Tools\Agent;

use App\Domain\Agent\Actions\EvaluateAgentConfigGateAction;
use App\Domain\Agent\Actions\RecordAgentConfigRevisionAction;
use App\Domain\Agent\DTOs\CommandRule;
use App\Domain\Agent\Enums\AgentScope;
use App\Domain\Agent\Enums\ExecutionTier;
use App\Domain\Agent\Enums\ToolJudgeMode;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Services\AgentEgressPolicy;
use App\Domain\Budget\Services\BudgetCapPermission;
use App\Domain\Evaluation\Models\EvaluationDataset;
use App\Domain\Knowledge\Models\KnowledgeBase;
use App\Domain\Shared\Models\Team;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
class AgentUpdateTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'agent_update';

    protected string $description = 'Update an existing AI agent. Only provided fields will be changed.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'agent_id' => $schema->string()
                ->description('The agent UUID')
                ->required(),
            'name' => $schema->string()
                ->description('New agent name'),
            'role' => $schema->string()
                ->description('New role description'),
            'goal' => $schema->string()
                ->description('New goal'),
            'backstory' => $schema->string()
                ->description('New backstory'),
            'taste' => $schema->string()
                ->description('New taste — aesthetic/judgment preferences (tone, what "good" looks like).'),
            'personality' => $schema->object()
                ->description('New personality traits: {tone, communication_style, traits[], behavioral_rules[], response_format_preference}'),
            'provider' => $schema->string()
                ->description('Override LLM provider (e.g. anthropic, openai, google, claude-code, codex)'),
            'model' => $schema->string()
                ->description('Override LLM model name (e.g. claude-sonnet-4-5, gpt-4o)'),
            'budget_cap_credits' => $schema->integer()
                ->description('Per-agent budget cap in credits. Set to 0 to remove cap. Owner/admin only.'),
            'budget_period' => $schema->string()
                ->description('When the budget cap resets: daily (UTC midnight) or monthly (UTC start of month). Pass empty string for a lifetime cap that never resets. Owner/admin only.')
                ->enum(['', 'daily', 'monthly']),
            'run_cap' => $schema->integer()
                ->description('Maximum runs per window, also stops agents whose runs cost 0 credits. Set to 0 to remove the cap. Owner/admin only.'),
            'run_cap_window_hours' => $schema->integer()
                ->description('Length of the run cap window in hours: 24 (default), 72 or 168. The window starts with the first counted run. Owner/admin only.')
                ->enum(Agent::RUN_CAP_WINDOWS),
            'budget_saver_provider' => $schema->string()
                ->description('Budget saver provider used once spend reaches budget_saver_threshold_pct of the cap (requires budget_saver_model). The hard cap still applies. Pass empty string to clear.'),
            'budget_saver_model' => $schema->string()
                ->description('Budget saver model (requires budget_saver_provider). Pass empty string to clear.'),
            'budget_saver_threshold_pct' => $schema->integer()
                ->description('Percent of the budget cap (1-100) at which the saver model takes over. Default 80.'),
            'data_classification' => $schema->string()
                ->description('Data classification level: public, internal, confidential, restricted. Confidential and restricted agents are routed to local-only providers.')
                ->enum(['public', 'internal', 'confidential', 'restricted']),
            'sandbox_profile' => $schema->string()
                ->description('JSON string defining Docker sandbox profile for per-execution process isolation (enterprise only). Pass "null" to remove. Example: {"image":"python:3.12-alpine","memory":"512m","cpus":"1.0","network":"none","timeout":300}'),
            'tool_profile' => $schema->string()
                ->description('Tool profile restricting tool access. Options: researcher, executor, communicator, analyst, admin, minimal. Pass empty string to remove.'),
            'environment' => $schema->string()
                ->description('Environment preset that auto-attaches a tool bundle. Options: minimal, coding, browsing, restricted. Pass empty string to remove.')
                ->enum(['', 'minimal', 'coding', 'browsing', 'restricted']),
            'execution_tier' => $schema->string()
                ->description('Execution tier: flash, standard, pro, ultra. Governs max tokens, max agentic steps and sub-agent permission. Pass empty string to reset to the default (standard).')
                ->enum(['', ...array_column(ExecutionTier::cases(), 'value')]),
            'reasoning_effort' => $schema->string()
                ->description('Extended thinking effort (Anthropic). Options: none, low, medium, high, auto. Pass "none" to disable.')
                ->enum(['none', 'low', 'medium', 'high', 'auto']),
            'use_tool_search' => $schema->boolean()
                ->description('Enable or disable semantic tool auto-discovery. When true, up to tool_search_top_k matching team tools are auto-attached per run.'),
            'tool_search_top_k' => $schema->integer()
                ->description('Maximum tools tool_search will surface per run (1–20). Only applies when use_tool_search=true.'),
            'thinking_budget' => $schema->integer()
                ->description('Anthropic extended thinking budget in tokens (e.g. 1024, 4096, 8192). Only applies when agent provider is "anthropic". Set to 0 to disable. Enables chain-of-thought reasoning visible in experiment steps.'),
            'knowledge_base_id' => $schema->string()
                ->description('UUID of a knowledge base to link. Pass empty string to unlink.'),
            'evaluation_enabled' => $schema->boolean()
                ->description('Enable or disable A/B evaluation for this agent'),
            'evaluation_sample_rate' => $schema->number()
                ->description('Fraction of requests to include in evaluation (0.0 to 1.0)'),
            'heartbeat_definition' => $schema->object()
                ->description('Agent health check config: {enabled: bool, cron: string, prompt: string}. Pass null to clear.'),
            'charter' => $schema->object()
                ->description('Charter-as-contract — the agent authority boundary: {owns: string[], refuses: string[], escalate_to: string, escalate_when: string[]}. Rendered into the system prompt when agent.charter.enabled is on. Pass null to clear.'),
            'eval_gate_dataset_id' => $schema->string()
                ->description('UUID of an EvaluationDataset to gate config changes against (eve eval-gate). When set and agent.eval_gate.enabled is on, a config change is replayed against this dataset and held if it scores below threshold. Pass empty string to clear.'),
            'command_rules' => $schema->array()
                ->items($schema->object([
                    'prefix' => $schema->string()->description('Command word prefix, e.g. "git push"')->required(),
                    'action' => $schema->string()->enum(['allow', 'ask', 'block'])->required(),
                ]))
                ->description('Shell command rules for coding agents (max 100). The longest matching word prefix wins; chained commands are checked part by part; Block beats Ask beats Allow. Pass null to reset to the defaults (git push=ask, rm -rf=ask, sudo=block); [] means no rules. Enforced only for Claude Code started directly on the FleetQ host, including the hosted VPS runner, not for bridge or Codex runs. Ask refuses the command now and an approval applies from the next run. Commands hidden in substitutions or "sh -c" are refused without an approval request.'),
            'egress_allowlist' => $schema->array()
                ->items($schema->string())
                ->description('Hostnames or "*.domain" wildcards this agent\'s HTTP MCP and browser tools may reach (max 100). [] blocks all; null clears it (no limit). Does not cover stdio MCP, bash or Claude Code runs.'),
            'tool_judge' => $schema->string()
                ->description('Second-model check before shell, file-write and SSH tools run by the platform (not Claude Code or other CLI runs). approval holds a call that is not explicitly allowed for a person, block refuses it, off removes the check. A call is also held or blocked when the judge cannot be reached or gives no usable answer. Adds a model call, with its cost and delay, per tool call.')
                ->enum(['off', 'approval', 'block']),
            'owner_user_id' => $schema->string()
                ->description('UUID of a team member responsible for this agent; empty string clears; team-scope agents only'),
        ];
    }

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'agent_id' => 'required|string',
            'name' => 'nullable|string|max:255',
            'role' => 'nullable|string',
            'goal' => 'nullable|string',
            'backstory' => 'nullable|string',
            'taste' => 'nullable|string',
            'personality' => 'nullable|array',
            'provider' => 'nullable|string',
            'model' => 'nullable|string',
            'budget_cap_credits' => 'nullable|integer|min:0',
            'budget_period' => 'nullable|string|in:,daily,monthly',
            'run_cap' => 'nullable|integer|min:0|max:1000000',
            'run_cap_window_hours' => ['nullable', 'integer', Rule::in(Agent::RUN_CAP_WINDOWS)],
            'budget_saver_provider' => 'nullable|string|max:50',
            'budget_saver_model' => 'nullable|string|max:100',
            'budget_saver_threshold_pct' => 'nullable|integer|min:1|max:100',
            'data_classification' => 'nullable|string|in:public,internal,confidential,restricted',
            'tool_profile' => 'nullable|string',
            'environment' => 'nullable|string|in:,minimal,coding,browsing,restricted',
            'execution_tier' => ['nullable', 'string', Rule::in(['', ...array_column(ExecutionTier::cases(), 'value')])],
            'reasoning_effort' => 'nullable|string|in:none,low,medium,high,auto',
            'use_tool_search' => 'nullable|boolean',
            'tool_search_top_k' => 'nullable|integer|min:1|max:20',
            'sandbox_profile' => 'nullable|string',
            'thinking_budget' => 'nullable|integer|min:0|max:100000',
            'knowledge_base_id' => 'nullable|string',
            'evaluation_enabled' => 'nullable|boolean',
            'evaluation_sample_rate' => 'nullable|numeric|min:0|max:1',
            'heartbeat_definition' => 'nullable|array',
            'charter' => 'nullable|array',
            'eval_gate_dataset_id' => 'nullable|string',
            'command_rules' => 'nullable|array|max:100',
            'command_rules.*.prefix' => 'required|string|max:200',
            'command_rules.*.action' => 'required|string|in:allow,ask,block',
            'egress_allowlist' => 'nullable|array|max:100',
            'egress_allowlist.*' => 'string|max:255',
            'owner_user_id' => 'nullable|string',
            'tool_judge' => 'nullable|string|in:off,approval,block',
        ]);

        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? auth()->user()?->current_team_id;
        if (! $teamId) {
            return $this->permissionDeniedError('No current team.');
        }
        $agent = Agent::withoutGlobalScopes()->where('team_id', $teamId)->find($validated['agent_id']);

        if (! $agent) {
            return $this->notFoundError('agent');
        }

        // IDOR guard: verify knowledge_base_id belongs to the team
        $kbId = $validated['knowledge_base_id'] ?? null;
        if ($kbId && $kbId !== '') {
            $kbExists = KnowledgeBase::withoutGlobalScopes()
                ->where('id', $kbId)
                ->where('team_id', $teamId)
                ->exists();
            if (! $kbExists) {
                return $this->notFoundError('knowledge base');
            }
        }

        $data = array_filter([
            'name' => $validated['name'] ?? null,
            'role' => $validated['role'] ?? null,
            'goal' => $validated['goal'] ?? null,
            'backstory' => $validated['backstory'] ?? null,
            'taste' => $validated['taste'] ?? null,
            'personality' => $validated['personality'] ?? null,
            'provider' => $validated['provider'] ?? null,
            'model' => $validated['model'] ?? null,
            'data_classification' => $validated['data_classification'] ?? null,
        ], fn ($v) => $v !== null);

        // tool_profile: allow empty string to clear, so handle separately from the array_filter above
        if (array_key_exists('tool_profile', $validated) && $validated['tool_profile'] !== null) {
            $data['tool_profile'] = $validated['tool_profile'] === '' ? null : $validated['tool_profile'];
        }

        // environment: allow empty string to clear the preset
        if (array_key_exists('environment', $validated) && $validated['environment'] !== null) {
            $data['environment'] = $validated['environment'] === '' ? null : $validated['environment'];
        }

        // budget_cap_credits: allow explicit 0 (removes cap) so we handle separately
        if (array_key_exists('budget_cap_credits', $validated) && $validated['budget_cap_credits'] !== null) {
            $data['budget_cap_credits'] = $validated['budget_cap_credits'] === 0 ? null : $validated['budget_cap_credits'];
        }

        // budget_period: empty string switches back to a lifetime cap
        if (array_key_exists('budget_period', $validated) && $validated['budget_period'] !== null) {
            $data['budget_period'] = $validated['budget_period'] === '' ? null : $validated['budget_period'];
        }

        // run_cap: explicit 0 removes the cap
        if (isset($validated['run_cap'])) {
            $data['run_cap'] = (int) $validated['run_cap'] === 0 ? null : (int) $validated['run_cap'];
        }
        if (isset($validated['run_cap_window_hours'])) {
            $data['run_cap_window_hours'] = (int) $validated['run_cap_window_hours'];
        }

        // budget saver: empty string clears provider/model; the resulting pair must be complete or empty
        foreach (['budget_saver_provider', 'budget_saver_model'] as $saverKey) {
            if (array_key_exists($saverKey, $validated) && $validated[$saverKey] !== null) {
                $data[$saverKey] = $validated[$saverKey] === '' ? null : $validated[$saverKey];
            }
        }
        if (array_key_exists('budget_saver_threshold_pct', $validated) && $validated['budget_saver_threshold_pct'] !== null) {
            $data['budget_saver_threshold_pct'] = (int) $validated['budget_saver_threshold_pct'];
        }
        if (array_key_exists('budget_saver_provider', $data) || array_key_exists('budget_saver_model', $data)) {
            $saverProvider = array_key_exists('budget_saver_provider', $data) ? $data['budget_saver_provider'] : $agent->budget_saver_provider;
            $saverModel = array_key_exists('budget_saver_model', $data) ? $data['budget_saver_model'] : $agent->budget_saver_model;
            if (empty($saverProvider) !== empty($saverModel)) {
                return $this->invalidArgumentError('budget_saver_provider and budget_saver_model must be set (or cleared) together.');
            }
        }

        // sandbox_profile: parse JSON string; "null" string clears the profile
        if (isset($validated['sandbox_profile'])) {
            if ($validated['sandbox_profile'] === 'null') {
                $data['sandbox_profile'] = null;
            } else {
                $sandboxProfile = json_decode($validated['sandbox_profile'], true);
                if (! is_array($sandboxProfile)) {
                    return $this->invalidArgumentError('sandbox_profile must be a valid JSON object or "null" to clear.');
                }
                $data['sandbox_profile'] = $sandboxProfile;
            }
        }

        // thinking_budget: stored in agent.config JSONB, not as a top-level column
        if (array_key_exists('thinking_budget', $validated) && $validated['thinking_budget'] !== null) {
            $currentConfig = $data['config'] ?? $agent->config ?? [];
            if ((int) $validated['thinking_budget'] === 0) {
                unset($currentConfig['thinking_budget']);
            } else {
                $currentConfig['thinking_budget'] = (int) $validated['thinking_budget'];
            }
            $data['config'] = $currentConfig;
        }

        // execution_tier: stored in agent.config JSONB; empty string unsets it
        if (array_key_exists('execution_tier', $validated) && $validated['execution_tier'] !== null) {
            $currentConfig = $data['config'] ?? $agent->config ?? [];
            if ($validated['execution_tier'] === '') {
                unset($currentConfig['execution_tier']);
            } else {
                $currentConfig['execution_tier'] = $validated['execution_tier'];
            }
            $data['config'] = $currentConfig;
        }

        // reasoning_effort: stored in agent.config JSONB; "none" unsets it
        if (array_key_exists('reasoning_effort', $validated) && $validated['reasoning_effort'] !== null) {
            $currentConfig = $data['config'] ?? $agent->config ?? [];
            if ($validated['reasoning_effort'] === 'none') {
                unset($currentConfig['reasoning_effort']);
            } else {
                $currentConfig['reasoning_effort'] = $validated['reasoning_effort'];
            }
            $data['config'] = $currentConfig;
        }

        // use_tool_search + tool_search_top_k: stored in agent.config JSONB; false clears both
        if (array_key_exists('use_tool_search', $validated) && $validated['use_tool_search'] !== null) {
            $currentConfig = $data['config'] ?? $agent->config ?? [];
            if ($validated['use_tool_search']) {
                $currentConfig['use_tool_search'] = true;
                $topK = (int) ($validated['tool_search_top_k'] ?? $currentConfig['tool_search_top_k'] ?? 5);
                $currentConfig['tool_search_top_k'] = max(1, min(20, $topK));
            } else {
                unset($currentConfig['use_tool_search'], $currentConfig['tool_search_top_k']);
            }
            $data['config'] = $currentConfig;
        } elseif (array_key_exists('tool_search_top_k', $validated) && $validated['tool_search_top_k'] !== null) {
            // top_k alone (without toggling flag): only honor if already enabled
            $currentConfig = $data['config'] ?? $agent->config ?? [];
            if (! empty($currentConfig['use_tool_search'])) {
                $currentConfig['tool_search_top_k'] = max(1, min(20, (int) $validated['tool_search_top_k']));
                $data['config'] = $currentConfig;
            }
        }

        // knowledge_base_id: allow empty string to unlink
        if (array_key_exists('knowledge_base_id', $validated) && $validated['knowledge_base_id'] !== null) {
            $data['knowledge_base_id'] = $validated['knowledge_base_id'] === '' ? null : $validated['knowledge_base_id'];
        }

        // evaluation fields
        if (array_key_exists('evaluation_enabled', $validated) && $validated['evaluation_enabled'] !== null) {
            $data['evaluation_enabled'] = $validated['evaluation_enabled'];
        }
        if (array_key_exists('evaluation_sample_rate', $validated) && $validated['evaluation_sample_rate'] !== null) {
            $data['evaluation_sample_rate'] = $validated['evaluation_sample_rate'];
        }

        // heartbeat_definition
        if (array_key_exists('heartbeat_definition', $validated)) {
            $data['heartbeat_definition'] = $validated['heartbeat_definition'];
        }

        // charter-as-contract: null clears it
        if (array_key_exists('charter', $validated)) {
            $data['charter'] = $validated['charter'];
        }

        // eval_gate_dataset_id: stored in agent.config JSONB; empty string clears.
        if (array_key_exists('eval_gate_dataset_id', $validated) && $validated['eval_gate_dataset_id'] !== null) {
            $datasetId = $validated['eval_gate_dataset_id'];
            $currentConfig = $data['config'] ?? $agent->config ?? [];
            if ($datasetId === '') {
                unset($currentConfig['eval_gate_dataset_id']);
            } else {
                $datasetExists = EvaluationDataset::withoutGlobalScopes()
                    ->where('id', $datasetId)
                    ->where('team_id', $teamId)
                    ->exists();
                if (! $datasetExists) {
                    return $this->notFoundError('evaluation dataset');
                }
                $currentConfig['eval_gate_dataset_id'] = $datasetId;
            }
            $data['config'] = $currentConfig;
        }

        // command_rules: stored in agent.config JSONB; null resets to the defaults, [] means no rules
        if (array_key_exists('command_rules', $validated)) {
            $currentConfig = $data['config'] ?? $agent->config ?? [];
            if ($validated['command_rules'] === null) {
                unset($currentConfig['command_rules']);
            } else {
                $rules = [];
                foreach (array_values($validated['command_rules']) as $index => $entry) {
                    try {
                        $rules[] = CommandRule::fromArray($entry)->toArray();
                    } catch (InvalidArgumentException $e) {
                        return $this->invalidArgumentError("command_rules.{$index}: ".$e->getMessage());
                    }
                }
                $currentConfig['command_rules'] = $rules;
            }
            $data['config'] = $currentConfig;
        }

        // egress_allowlist: stored in agent.config JSONB; null removes the key (no limit), [] denies all
        if (array_key_exists('egress_allowlist', $validated)) {
            $currentConfig = $data['config'] ?? $agent->config ?? [];
            if ($validated['egress_allowlist'] === null) {
                unset($currentConfig[AgentEgressPolicy::CONFIG_KEY]);
            } else {
                try {
                    $currentConfig[AgentEgressPolicy::CONFIG_KEY] = AgentEgressPolicy::normalize($validated['egress_allowlist']);
                } catch (InvalidArgumentException $e) {
                    return $this->invalidArgumentError('egress_allowlist: '.$e->getMessage());
                }
            }
            $data['config'] = $currentConfig;
        }

        // tool_judge: stored in agent.config JSONB; "off" removes the key
        if (isset($validated['tool_judge'])) {
            $currentConfig = $data['config'] ?? $agent->config ?? [];
            if ($validated['tool_judge'] === 'off') {
                unset($currentConfig[ToolJudgeMode::CONFIG_KEY]);
            } else {
                $currentConfig[ToolJudgeMode::CONFIG_KEY] = $validated['tool_judge'];
            }
            $data['config'] = $currentConfig;
        }

        // owner_user_id: team-scope agents only; must be a member of the agent's team; empty string clears.
        // Kept out of $data so an owner-only change does not trigger the eval gate.
        $ownerChange = [];
        if (array_key_exists('owner_user_id', $validated) && $validated['owner_user_id'] !== null) {
            if ($agent->getAttribute('scope') !== AgentScope::Team) {
                return $this->invalidArgumentError('owner_user_id can only be set on team-scope agents.');
            }
            $ownerId = $validated['owner_user_id'];
            if ($ownerId !== '') {
                $team = Team::find($teamId);
                $isMember = Str::isUuid($ownerId)
                    && $team !== null
                    && $team->users()->where('users.id', $ownerId)->exists();
                if (! $isMember) {
                    return $this->invalidArgumentError('owner_user_id must be a member of the agent team.');
                }
            }
            $ownerChange['owner_user_id'] = $ownerId === '' ? null : $ownerId;
        }

        // Spending limits: only the team owner or an admin may change them (resending the same value is fine).
        $newCap = $data['budget_cap_credits'] ?? null;
        $budgetChanges = (array_key_exists('budget_cap_credits', $data) && ($newCap === null ? null : (int) $newCap) !== $agent->budget_cap_credits)
            || (array_key_exists('budget_period', $data) && $data['budget_period'] !== $agent->budget_period)
            || (array_key_exists('run_cap', $data) && $data['run_cap'] !== $agent->run_cap)
            || (array_key_exists('run_cap_window_hours', $data) && $data['run_cap_window_hours'] !== $agent->runCapWindowHours());
        if ($budgetChanges && ! BudgetCapPermission::canChange(auth()->user(), $teamId)) {
            return $this->permissionDeniedError(BudgetCapPermission::DENIED_MESSAGE);
        }

        if (empty($data) && empty($ownerChange)) {
            return $this->invalidArgumentError('No fields to update. Provide at least one of: name, role, goal, backstory, personality, provider, model, budget_cap_credits, budget_period, run_cap, run_cap_window_hours, budget_saver_provider, budget_saver_model, budget_saver_threshold_pct, tool_profile, environment, execution_tier, reasoning_effort, use_tool_search, tool_search_top_k, sandbox_profile, thinking_budget, knowledge_base_id, evaluation_enabled, evaluation_sample_rate, heartbeat_definition, command_rules, egress_allowlist, owner_user_id, tool_judge.');
        }

        // Eval-gate (eve borrow): when enabled and an eval dataset is configured,
        // replay the candidate config against it and hold the change if it
        // regresses below threshold. No-op passthrough otherwise.
        $gate = empty($data)
            ? ['gated' => false, 'passed' => true, 'reason' => 'Owner-only change; eval gate not applicable.']
            : app(EvaluateAgentConfigGateAction::class)->execute($agent, $data);
        if ($gate['gated'] && ! $gate['passed']) {
            return Response::text(json_encode([
                'success' => false,
                'held' => true,
                'reason' => $gate['reason'],
                'eval_gate' => $gate,
                'agent_id' => $agent->id,
            ]));
        }

        if (! empty($data)) {
            app(RecordAgentConfigRevisionAction::class)->execute(
                agent: $agent,
                newData: $data,
                source: 'mcp',
            );
        }

        $updates = array_merge($data, $ownerChange);
        $agent->update($updates);

        return Response::text(json_encode([
            'success' => true,
            'agent_id' => $agent->id,
            'updated_fields' => array_keys($updates),
            'eval_gate' => $gate,
        ]));
    }
}
