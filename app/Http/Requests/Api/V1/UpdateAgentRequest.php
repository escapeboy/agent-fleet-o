<?php

namespace App\Http\Requests\Api\V1;

use App\Domain\Agent\Enums\AgentEnvironment;
use App\Domain\Agent\Enums\ExecutionTier;
use App\Domain\Agent\Enums\ToolJudgeMode;
use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Services\BudgetCapPermission;
use App\Infrastructure\AI\Enums\ReasoningEffort;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Spending limits: only the team owner or an admin may change an agent's caps.
        $agent = $this->route('agent');
        if (! $agent instanceof Agent) {
            return true;
        }

        // Field => [current value, value that an empty input stands for].
        $limits = [
            'budget_cap_credits' => [$agent->budget_cap_credits, null],
            'run_cap' => [$agent->run_cap, null],
            'run_cap_window_hours' => [$agent->runCapWindowHours(), 24],
        ];

        foreach ($limits as $field => [$current, $empty]) {
            if (! $this->has($field)) {
                continue;
            }

            $value = $this->input($field);
            $new = $value === null || $value === '' ? $empty : (int) $value;
            if ($new !== $current) {
                return BudgetCapPermission::canChange($this->user(), $agent->team_id);
            }
        }

        return true;
    }

    public function rules(): array
    {
        $teamId = $this->user()?->current_team_id;

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'role' => ['sometimes', 'nullable', 'string', 'max:255'],
            'goal' => ['sometimes', 'nullable', 'string'],
            'backstory' => ['sometimes', 'nullable', 'string'],
            'taste' => ['sometimes', 'nullable', 'string'],
            'provider' => ['sometimes', 'string', 'max:50'],
            'model' => ['sometimes', 'string', 'max:100'],
            'capabilities' => ['sometimes', 'array'],
            'config' => ['sometimes', 'array'],
            'config.callable_agent_ids' => ['sometimes', 'array', 'max:10'],
            'config.callable_agent_ids.*' => ['uuid', Rule::exists('agents', 'id')->where('team_id', $teamId)],
            'constraints' => ['sometimes', 'array'],
            'budget_cap_credits' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'run_cap' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'run_cap_window_hours' => ['sometimes', 'nullable', 'integer', Rule::in(Agent::RUN_CAP_WINDOWS)],
            // No 'sometimes' here: required_with must also fire when the other half of the pair is absent.
            'budget_saver_provider' => ['nullable', 'string', 'max:50', 'required_with:budget_saver_model'],
            'budget_saver_model' => ['nullable', 'string', 'max:100', 'required_with:budget_saver_provider'],
            'budget_saver_threshold_pct' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'skill_ids' => ['sometimes', 'array'],
            'skill_ids.*' => ['uuid', Rule::exists('skills', 'id')->where('team_id', $teamId)],
            'tool_ids' => ['sometimes', 'array'],
            'tool_ids.*' => ['uuid', Rule::exists('tools', 'id')->where('team_id', $teamId)],
            'tool_profile' => ['nullable', 'string', Rule::in(array_keys(config('tool_profiles.profiles', [])))],
            'environment' => ['sometimes', 'nullable', Rule::enum(AgentEnvironment::class)],
            'config.execution_tier' => ['sometimes', 'nullable', Rule::enum(ExecutionTier::class)],
            'config.reasoning_effort' => ['sometimes', 'nullable', Rule::enum(ReasoningEffort::class)],
            'config.tool_judge' => ['sometimes', 'nullable', Rule::enum(ToolJudgeMode::class)],
            'config.use_tool_search' => ['sometimes', 'nullable', 'boolean'],
            'config.tool_search_top_k' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20'],
            'knowledge_base_id' => ['nullable', 'uuid', Rule::exists('knowledge_bases', 'id')->where('team_id', $teamId)],
            'evaluation_enabled' => ['nullable', 'boolean'],
            'evaluation_sample_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'heartbeat_definition' => ['nullable', 'array'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $callableIds = $this->input('config.callable_agent_ids', []);
            if (empty($callableIds)) {
                return;
            }

            $agentId = $this->route('agent')?->id;

            // Self-reference check
            if (in_array($agentId, $callableIds, true)) {
                $validator->errors()->add('config.callable_agent_ids', 'An agent cannot call itself as a tool.');

                return;
            }

            // Shallow cycle detection: check if any referenced agent already calls this agent
            $referencedAgents = Agent::whereIn('id', $callableIds)->get(['id', 'config']);
            foreach ($referencedAgents as $referenced) {
                $theirCallables = $referenced->config['callable_agent_ids'] ?? [];
                if (in_array($agentId, $theirCallables, true)) {
                    $validator->errors()->add(
                        'config.callable_agent_ids',
                        "Circular agent reference detected: agent {$referenced->id} already calls this agent.",
                    );
                    break;
                }
            }
        });
    }
}
