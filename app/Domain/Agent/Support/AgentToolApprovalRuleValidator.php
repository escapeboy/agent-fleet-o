<?php

namespace App\Domain\Agent\Support;

/**
 * The shape of an argument rule (agent_tool.approval_conditions), shared by the
 * MCP tool, the YAML import and the agent page form. It never throws: each
 * caller reports errors in its own format.
 */
final class AgentToolApprovalRuleValidator
{
    public const OPS = ['gt', 'gte', 'lt', 'lte', 'eq', 'neq', 'contains', 'matches', 'domain_not_in'];

    public const TRANSFORMS = ['length', 'lower', 'upper', 'abs', 'int', 'float'];

    public const ACTIONS = ['block', 'require_approval', 'require_justification', 'log_only'];

    public const MAX_RULES = 20;

    /**
     * @return array<string, list<string>>
     */
    public static function rules(string $prefix): array
    {
        return [
            $prefix.'.arg' => ['required', 'string', 'max:100'],
            $prefix.'.op' => ['required', 'string', 'in:'.implode(',', self::OPS)],
            $prefix.'.value' => ['present'],
            $prefix.'.transform' => ['nullable', 'string', 'in:'.implode(',', self::TRANSFORMS)],
            $prefix.'.action' => ['nullable', 'string', 'in:'.implode(',', self::ACTIONS)],
            $prefix.'.reason' => ['nullable', 'string', 'max:300'],
        ];
    }

    /**
     * @param  array<string, mixed>  $rule  a rule that passed rules()
     */
    public static function hasInvalidRegex(array $rule): bool
    {
        return ($rule['op'] ?? null) === 'matches'
            && (! is_string($rule['value'] ?? null) || @preg_match($rule['value'], '') === false);
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $rules  rules that passed rules()
     * @return list<array<string, mixed>>
     */
    public static function normalize(array $rules): array
    {
        $normalized = [];
        foreach ($rules as $rule) {
            $normalized[] = array_filter([
                'arg' => $rule['arg'],
                'op' => $rule['op'],
                'value' => $rule['value'],
                'transform' => $rule['transform'] ?? null,
                'action' => $rule['action'] ?? 'require_approval',
                'reason' => $rule['reason'] ?? null,
            ], fn ($v, $k) => $k === 'value' || $v !== null, ARRAY_FILTER_USE_BOTH);
        }

        return $normalized;
    }
}
