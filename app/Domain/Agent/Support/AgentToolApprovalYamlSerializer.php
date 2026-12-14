<?php

namespace App\Domain\Agent\Support;

use App\Domain\Agent\Models\Agent;
use App\Domain\Tool\Enums\ApprovalTimeoutAction;
use App\Domain\Tool\Enums\ToolApprovalMode;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Approval-rules-as-code: turns one agent's per-tool approval settings
 * (agent_tool pivot) into a portable YAML document and strictly parses such a
 * document back.
 *
 * Tools are identified by slug only. Tool ids, team ids and pivot
 * priority/overrides are never part of the document — they are not portable
 * between teams or environments.
 */
final class AgentToolApprovalYamlSerializer
{
    public const API_VERSION = 'fleetq.io/v1';

    public const KIND = 'AgentToolApprovals';

    public const MAX_BYTES = 65536;

    public const ERROR_KEY = 'toolApprovalYamlImport';

    /**
     * Upper bound on the number of values in a parsed document. YAML aliases
     * (*ref) reuse an anchored node without copying it, so a 64 KB document can
     * expand to billions of values once anything walks it (the validator
     * rebuilds every nested array). Counting stops at the budget, so the check
     * itself stays cheap.
     */
    public const MAX_NODES = 20000;

    private const OPS = ['gt', 'gte', 'lt', 'lte', 'eq', 'neq', 'contains', 'matches', 'domain_not_in'];

    private const TRANSFORMS = ['length', 'lower', 'upper', 'abs', 'int', 'float'];

    private const ACTIONS = ['block', 'require_approval', 'require_justification', 'log_only'];

    private const TOP_LEVEL_KEYS = ['apiVersion', 'kind', 'metadata', 'tools'];

    private const METADATA_KEYS = ['agent'];

    private const TOOL_KEYS = ['tool', 'mode', 'timeout_minutes', 'timeout_action', 'conditions'];

    private const CONDITION_KEYS = ['arg', 'op', 'value', 'transform', 'action', 'reason'];

    public function serialize(Agent $agent): string
    {
        $entries = [];
        foreach ($agent->tools()->get() as $tool) {
            $pivot = $tool->getRelationValue('pivot');

            $mode = $pivot?->getAttribute('approval_mode');
            $timeout = $pivot?->getAttribute('approval_timeout_minutes');
            $timeoutAction = $pivot?->getAttribute('approval_timeout_action');
            $conditions = $pivot?->getAttribute('approval_conditions');

            $entries[] = [
                'tool' => (string) $tool->slug,
                'mode' => $mode instanceof ToolApprovalMode ? $mode->value : ToolApprovalMode::Auto->value,
                'timeout_minutes' => is_int($timeout) ? $timeout : 30,
                'timeout_action' => $timeoutAction instanceof ApprovalTimeoutAction ? $timeoutAction->value : ApprovalTimeoutAction::Deny->value,
                'conditions' => is_array($conditions) ? array_values($conditions) : [],
            ];
        }

        usort($entries, fn (array $a, array $b): int => strcmp($a['tool'], $b['tool']));

        $doc = [
            'apiVersion' => self::API_VERSION,
            'kind' => self::KIND,
            'metadata' => ['agent' => $agent->name],
            'tools' => $entries,
        ];

        return Yaml::dump($doc, 6, 2, Yaml::DUMP_NULL_AS_TILDE | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
    }

    /**
     * @return list<array{slug: string, approval_mode: string, approval_timeout_minutes: int, approval_timeout_action: string, approval_conditions: ?list<array<string, mixed>>}>
     *
     * @throws ValidationException
     */
    public function parse(string $yaml): array
    {
        if (strlen($yaml) > self::MAX_BYTES) {
            $this->fail('The YAML document is too large (max 64 KB).');
        }

        try {
            $doc = Yaml::parse($yaml);
        } catch (ParseException $e) {
            $this->fail('Invalid YAML: '.$e->getMessage());
        }

        $this->assertWithinNodeBudget($doc);

        if (! is_array($doc) || ($doc !== [] && array_is_list($doc))) {
            $this->fail('The YAML document must be a mapping with apiVersion, kind, metadata and tools.');
        }

        $this->rejectUnknownKeys($doc, self::TOP_LEVEL_KEYS, '');

        if (($doc['apiVersion'] ?? null) !== self::API_VERSION) {
            $this->fail('apiVersion must be "'.self::API_VERSION.'".');
        }
        if (($doc['kind'] ?? null) !== self::KIND) {
            $this->fail('kind must be "'.self::KIND.'".');
        }

        if (array_key_exists('metadata', $doc) && $doc['metadata'] !== null) {
            $metadata = $doc['metadata'];
            if (! is_array($metadata) || ($metadata !== [] && array_is_list($metadata))) {
                $this->fail('metadata must be a mapping.');
            }
            $this->rejectUnknownKeys($metadata, self::METADATA_KEYS, 'metadata.');

            $agentName = $metadata['agent'] ?? null;
            // Agent names may be up to 255 characters; the field is informational only.
            if ($agentName !== null && (! is_string($agentName) || mb_strlen($agentName) > 255)) {
                $this->fail('metadata.agent must be a string of at most 255 characters.');
            }
        }

        $rawTools = $doc['tools'] ?? null;
        if (! is_array($rawTools) || ! array_is_list($rawTools)) {
            $this->fail('tools must be a list.');
        }

        $result = [];
        $seen = [];
        foreach ($rawTools as $index => $entry) {
            $prefix = 'tools['.$index.']';
            if (! is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                $this->fail($prefix.' must be a mapping.');
            }
            $this->rejectUnknownKeys($entry, self::TOOL_KEYS, $prefix.'.');

            $conditions = $entry['conditions'] ?? [];
            if (! is_array($conditions) || ! array_is_list($conditions)) {
                $this->fail($prefix.'.conditions must be a list.');
            }
            foreach ($conditions as $ruleIndex => $rule) {
                if (! is_array($rule) || ($rule !== [] && array_is_list($rule))) {
                    $this->fail($prefix.'.conditions['.$ruleIndex.'] must be a mapping.');
                }
                $this->rejectUnknownKeys($rule, self::CONDITION_KEYS, $prefix.'.conditions['.$ruleIndex.'].');
            }

            $data = [
                'tool' => $entry['tool'] ?? null,
                'mode' => $entry['mode'] ?? ToolApprovalMode::Auto->value,
                'timeout_minutes' => $entry['timeout_minutes'] ?? 30,
                'timeout_action' => $entry['timeout_action'] ?? ApprovalTimeoutAction::Deny->value,
                'conditions' => $conditions,
            ];

            $validator = Validator::make($data, [
                'tool' => ['required', 'string', 'max:255'],
                'mode' => ['required', 'string', 'in:auto,ask,deny'],
                'timeout_minutes' => ['required', 'integer:strict', 'min:1', 'max:1440'],
                'timeout_action' => ['required', 'string', 'in:deny,skip,allow'],
                'conditions' => ['present', 'array', 'list', 'max:20'],
                'conditions.*' => ['array'],
                'conditions.*.arg' => ['required', 'string', 'max:100'],
                'conditions.*.op' => ['required', 'string', 'in:'.implode(',', self::OPS)],
                'conditions.*.value' => ['present'],
                'conditions.*.transform' => ['nullable', 'string', 'in:'.implode(',', self::TRANSFORMS)],
                'conditions.*.action' => ['nullable', 'string', 'in:'.implode(',', self::ACTIONS)],
                'conditions.*.reason' => ['nullable', 'string', 'max:300'],
            ]);

            if ($validator->fails()) {
                $errors = $validator->errors();
                $key = (string) ($errors->keys()[0] ?? 'tool');
                // conditions.0.op -> conditions[0].op, matching the other error paths.
                $path = (string) preg_replace('/\.(\d+)(?=\.|$)/', '[$1]', $key);
                $this->fail('Invalid value for '.$prefix.'.'.$path.': '.$errors->first($key));
            }

            /** @var string $slug */
            $slug = $data['tool'];
            if (isset($seen[$slug])) {
                $this->fail('Tool "'.$slug.'" is listed more than once.');
            }
            $seen[$slug] = true;

            $normalized = [];
            /** @var array<string, mixed> $rule */
            foreach ($conditions as $rule) {
                if ($rule['op'] === 'matches' && (! is_string($rule['value']) || @preg_match($rule['value'], '') === false)) {
                    $this->fail('Condition on "'.$rule['arg'].'" for tool "'.$slug.'": value is not a valid regex.');
                }

                $normalized[] = array_filter([
                    'arg' => $rule['arg'],
                    'op' => $rule['op'],
                    'value' => $rule['value'],
                    'transform' => $rule['transform'] ?? null,
                    'action' => $rule['action'] ?? 'require_approval',
                    'reason' => $rule['reason'] ?? null,
                ], fn ($v, $k) => $k === 'value' || $v !== null, ARRAY_FILTER_USE_BOTH);
            }

            $result[] = [
                'slug' => $slug,
                'approval_mode' => (string) $data['mode'],
                'approval_timeout_minutes' => (int) $data['timeout_minutes'],
                'approval_timeout_action' => (string) $data['timeout_action'],
                'approval_conditions' => $normalized === [] ? null : $normalized,
            ];
        }

        return $result;
    }

    /**
     * Rejects documents whose values (counting each alias use again) exceed
     * MAX_NODES. Walks iteratively and stops at the budget.
     */
    private function assertWithinNodeBudget(mixed $doc): void
    {
        $budget = self::MAX_NODES;
        $stack = [$doc];
        while ($stack !== []) {
            $node = array_pop($stack);
            if (! is_array($node)) {
                continue;
            }
            foreach ($node as $child) {
                if (--$budget < 0) {
                    $this->fail('The YAML document has too many values (max '.self::MAX_NODES.'; each use of an alias counts again).');
                }
                if (is_array($child)) {
                    $stack[] = $child;
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $allowed
     */
    private function rejectUnknownKeys(array $data, array $allowed, string $prefix): void
    {
        $unknown = array_diff(array_map('strval', array_keys($data)), $allowed);
        if ($unknown !== []) {
            $this->fail('Unknown key '.$prefix.implode(', '.$prefix, $unknown).'. Allowed: '.implode(', ', $allowed).'.');
        }
    }

    /**
     * @throws ValidationException
     */
    private function fail(string $message): never
    {
        throw ValidationException::withMessages([self::ERROR_KEY => $message]);
    }
}
