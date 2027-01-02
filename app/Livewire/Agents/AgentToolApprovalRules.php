<?php

namespace App\Livewire\Agents;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Services\ArgumentPredicateEvaluator;
use App\Domain\Agent\Support\AgentToolApprovalRuleValidator;
use App\Domain\Shared\Scopes\TeamScope;
use App\Domain\Tool\Enums\ToolApprovalMode;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\ToolApprovalGate;
use App\Infrastructure\AI\Exceptions\DataClassificationException;
use App\Infrastructure\AI\Exceptions\ModelNotAllowedException;
use App\Infrastructure\AI\Services\ProviderResolver;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Argument rules (agent_tool.approval_conditions) of one agent's attached
 * tools: list, add, edit, reorder, remove and try them on sample arguments.
 */
class AgentToolApprovalRules extends Component
{
    private const MAX_TEST_INPUT = 10000;

    private const NUMERIC_OPS = ['gt', 'gte', 'lt', 'lte'];

    #[Locked]
    public string $agentId = '';

    public string $selectedToolId = '';

    /**
     * The selected tool's rules as shown to the user.
     *
     * @var list<mixed>
     */
    #[Locked]
    public array $savedRules = [];

    #[Locked]
    public string $loadedHash = '';

    #[Locked]
    public bool $formOpen = false;

    /** Null while a new rule is being added. */
    #[Locked]
    public ?int $editingIndex = null;

    public string $ruleArg = '';

    public string $ruleOp = 'eq';

    public string $ruleValue = '';

    public string $ruleTransform = '';

    public string $ruleAction = 'require_approval';

    public string $ruleReason = '';

    public string $testInput = '';

    /** @var array{logOnly: ?int, number: ?int, action: ?string, reason: ?string}|null */
    #[Locked]
    public ?array $testResult = null;

    public function mount(Agent $agent): void
    {
        $this->agentId = (string) $agent->id;
        $this->selectedToolId = (string) $this->agent()->tools()->first()?->id;
        $this->loadRules();
    }

    public function updatedSelectedToolId(): void
    {
        $this->closeForm();
        $this->testResult = null;
        $this->resetErrorBag();
        $this->loadRules();
    }

    public function updatedTestInput(): void
    {
        $this->testResult = null;
    }

    #[On('agent-tool-settings-changed')]
    public function reload(): void
    {
        $previous = $this->loadedHash;
        $this->loadRules();

        if ($this->loadedHash !== $previous) {
            $this->closeForm();
            $this->testResult = null;
        }
    }

    public function startAdd(): void
    {
        $this->authorize('edit-content');
        $this->ensureEditor();

        $this->closeForm();
        $this->resetErrorBag();
        if ($this->selectedTool() !== null) {
            $this->formOpen = true;
        }
    }

    public function startEdit(int $index): void
    {
        $this->authorize('edit-content');
        $this->ensureEditor();

        $this->closeForm();
        $this->resetErrorBag();
        $rule = $this->savedRules[$index] ?? null;
        if ($this->selectedTool() === null || ! is_array($rule)) {
            return;
        }

        $this->formOpen = true;
        $this->editingIndex = $index;
        $this->ruleArg = self::text($rule['arg'] ?? null);
        $this->ruleOp = self::text($rule['op'] ?? null);
        $this->ruleValue = self::displayValue($rule['value'] ?? null);
        $this->ruleTransform = self::text($rule['transform'] ?? null);
        // A stored rule without an action is enforced as block.
        $this->ruleAction = self::text($rule['action'] ?? 'block');
        $this->ruleReason = self::text($rule['reason'] ?? null);
    }

    public function cancel(): void
    {
        $this->authorize('edit-content');
        $this->ensureEditor();

        $this->closeForm();
        $this->resetErrorBag();
    }

    public function save(): void
    {
        $this->authorize('edit-content');
        $this->ensureEditor();

        $this->resetErrorBag();
        if ($this->selectedTool() === null || ! $this->formOpen) {
            return;
        }

        $this->write(function (array $rules): ?array {
            $index = $this->editingIndex;
            if ($index === null && count($rules) >= AgentToolApprovalRuleValidator::MAX_RULES) {
                $this->addError('ruleForm', 'A tool can have at most '.AgentToolApprovalRuleValidator::MAX_RULES.' rules.');

                return null;
            }

            $current = $index !== null && is_array($rules[$index] ?? null) ? $rules[$index] : null;
            $rule = $this->ruleFromForm($current);
            if ($rule === null) {
                return null;
            }

            if ($index === null) {
                $rules[] = $rule;
            } else {
                $rules[$index] = $rule;
            }

            return $rules;
        });
    }

    public function moveUp(int $index): void
    {
        $this->authorize('edit-content');
        $this->ensureEditor();

        $this->move($index, $index - 1);
    }

    public function moveDown(int $index): void
    {
        $this->authorize('edit-content');
        $this->ensureEditor();

        $this->move($index, $index + 1);
    }

    public function removeRule(int $index): void
    {
        $this->authorize('edit-content');
        $this->ensureEditor();

        $this->resetErrorBag();
        if ($this->selectedTool() === null) {
            return;
        }

        $this->write(function (array $rules) use ($index): ?array {
            if (! array_key_exists($index, $rules)) {
                return null;
            }
            unset($rules[$index]);

            return array_values($rules);
        });
    }

    /**
     * Evaluates the saved rules against sample arguments. No tool runs and
     * nothing is stored.
     */
    public function testRules(): void
    {
        $this->authorize('edit-content');
        $this->ensureEditor();

        $this->resetErrorBag();
        $this->testResult = null;
        if ($this->selectedTool() === null) {
            return;
        }

        if (mb_strlen($this->testInput) > self::MAX_TEST_INPUT) {
            $this->addError('testInput', 'Use at most '.self::MAX_TEST_INPUT.' characters.');

            return;
        }
        if (! json_decode($this->testInput) instanceof \stdClass) {
            $this->addError('testInput', 'Enter a JSON object of argument names and values, for example {"amount": 100}.');

            return;
        }
        /** @var array<string, mixed> $arguments */
        $arguments = json_decode($this->testInput, true);

        $this->reload();
        ['observe' => $observe, 'enforce' => $enforce] = ToolApprovalGate::splitConditions($this->savedRules);
        $observed = $this->firstMatch($observe, $arguments);
        $enforced = $this->firstMatch($enforce, $arguments);

        $this->testResult = [
            'logOnly' => $observed['number'] ?? null,
            'number' => $enforced['number'] ?? null,
            'action' => $enforced['action'] ?? null,
            'reason' => $enforced['reason'] ?? null,
        ];
    }

    public function render(): View
    {
        $agent = $this->agent();
        $tools = $agent->tools()->get();
        $selected = $tools->first(fn (Tool $tool): bool => (string) $tool->id === $this->selectedToolId);
        $mode = $selected?->getRelationValue('pivot')?->getAttribute('approval_mode');

        $provider = $this->runProvider($agent);

        return view('livewire.agents.agent-tool-approval-rules', [
            'tools' => $tools,
            'selected' => $selected,
            'mode' => $mode instanceof ToolApprovalMode ? $mode : ToolApprovalMode::Auto,
            'canRun' => $provider !== null,
            'enforced' => $provider !== null && ToolApprovalGate::enforcesForProvider($provider),
            'canEdit' => $this->canEdit(),
        ]);
    }

    /**
     * The provider a run would use, resolved as ExecuteAgentAction does:
     * availability and data classification can move an agent from its configured
     * cloud provider to a local or bridge one. Null when a run would be refused.
     */
    private function runProvider(Agent $agent): ?string
    {
        try {
            return app(ProviderResolver::class)->resolve(agent: $agent, team: auth()->user()?->currentTeam)['provider'];
        } catch (ModelNotAllowedException|DataClassificationException) {
            return null;
        }
    }

    private function agent(): Agent
    {
        $agent = Agent::withoutGlobalScope(TeamScope::class)->findOrFail($this->agentId);
        abort_unless($agent->team_id === auth()->user()?->current_team_id, 403);

        return $agent;
    }

    private function canEdit(): bool
    {
        $user = auth()->user();
        $team = $user?->currentTeam;

        return $team !== null && Gate::allows('edit-content') && (bool) $user->teamRole($team)?->canEdit();
    }

    private function ensureEditor(): void
    {
        $this->agent();
        abort_unless($this->canEdit(), 403);
    }

    /**
     * Looked up among the attached tools in PHP, so a malformed id never
     * reaches a uuid column.
     */
    private function selectedTool(): ?Tool
    {
        $tool = $this->agent()->tools()->get()
            ->first(fn (Tool $tool): bool => (string) $tool->id === $this->selectedToolId);

        if ($tool === null) {
            $this->addError('selectedToolId', 'This tool is not attached to this agent.');
        }

        return $tool;
    }

    private function loadRules(): void
    {
        $tool = $this->agent()->tools()->get()
            ->first(fn (Tool $tool): bool => (string) $tool->id === $this->selectedToolId);
        $raw = $tool === null ? null : $this->pivotQuery((string) $tool->id)->value('approval_conditions');

        $this->savedRules = self::decode($raw);
        $this->loadedHash = self::hash($this->savedRules);
    }

    private function pivotQuery(string $toolId): Builder
    {
        return DB::table('agent_tool')->where('agent_id', $this->agentId)->where('tool_id', $toolId);
    }

    /**
     * Applies a change to the stored rules, unless they differ from the ones
     * the user was shown. Only approval_conditions is written.
     *
     * @param  Closure(list<mixed>): ?array<int, mixed>  $change  returns null to write nothing
     */
    private function write(Closure $change): void
    {
        $toolId = $this->selectedToolId;

        $outcome = DB::transaction(function () use ($toolId, $change): string {
            $row = $this->pivotQuery($toolId)->lockForUpdate()->first(['approval_conditions']);
            if ($row === null) {
                return 'conflict';
            }

            $stored = self::decode($row->approval_conditions);
            if (self::hash($stored) !== $this->loadedHash) {
                return 'conflict';
            }

            $rules = $change($stored);
            if ($rules === null) {
                return 'unchanged';
            }

            $this->agent()->tools()->updateExistingPivot($toolId, [
                'approval_conditions' => $rules === [] ? null : array_values($rules),
            ]);

            return 'written';
        });

        if ($outcome === 'unchanged') {
            return;
        }

        $this->loadRules();
        $this->closeForm();
        $this->testResult = null;

        if ($outcome === 'conflict') {
            $this->addError('ruleConflict', 'The rules changed since you opened them. Review them and try again.');

            return;
        }

        $this->dispatch('agent-tool-rules-saved');
        $this->dispatch('notify', message: 'Argument rules saved', type: 'success');
    }

    private function move(int $from, int $to): void
    {
        $this->resetErrorBag();
        if ($this->selectedTool() === null) {
            return;
        }

        $this->write(function (array $rules) use ($from, $to): ?array {
            if (! array_key_exists($from, $rules) || ! array_key_exists($to, $rules)) {
                return null;
            }
            [$rules[$from], $rules[$to]] = [$rules[$to], $rules[$from]];

            return $rules;
        });
    }

    /**
     * The normalized rule from the form, or null with field errors set. An
     * unchanged operator and value keep the stored raw value, so its type and
     * the rule's log-only match count are preserved.
     *
     * @param  array<mixed>|null  $current  the rule being edited
     * @return array<string, mixed>|null
     */
    private function ruleFromForm(?array $current): ?array
    {
        $value = $this->ruleValue;

        if ($current !== null
            && $this->ruleOp === ($current['op'] ?? null)
            && $this->ruleValue === self::displayValue($current['value'] ?? null)) {
            $value = $current['value'] ?? null;
        } elseif (in_array($this->ruleOp, self::NUMERIC_OPS, true)) {
            $number = trim($this->ruleValue);
            if (! is_numeric($number) || ! is_finite((float) $number)) {
                $this->addError('ruleValue', 'Enter a number.');

                return null;
            }
            $value = $number + 0;
        } elseif ($this->ruleOp === 'domain_not_in') {
            $value = array_values(array_filter(
                array_map('trim', preg_split('/[,\r\n]+/', $this->ruleValue) ?: []),
                fn (string $domain): bool => $domain !== '',
            ));
            if ($value === []) {
                $this->addError('ruleValue', 'Enter at least one domain.');

                return null;
            }
        } elseif (in_array($this->ruleOp, ['contains', 'matches'], true) && $value === '') {
            $this->addError('ruleValue', 'Enter a value.');

            return null;
        }

        $rule = [
            'arg' => $this->ruleArg,
            'op' => $this->ruleOp,
            'value' => $value,
            'transform' => $this->ruleTransform === '' ? null : $this->ruleTransform,
            'action' => $this->ruleAction,
            'reason' => $this->ruleReason === '' ? null : $this->ruleReason,
        ];

        $validator = Validator::make(
            ['rule' => $rule],
            AgentToolApprovalRuleValidator::rules('rule'),
            [],
            [
                'rule.arg' => 'argument',
                'rule.op' => 'operator',
                'rule.value' => 'value',
                'rule.transform' => 'transform',
                'rule.action' => 'action',
                'rule.reason' => 'reason',
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->messages() as $key => $messages) {
                $this->addError('rule'.ucfirst(substr($key, 5)), $messages[0]);
            }

            return null;
        }

        if (AgentToolApprovalRuleValidator::hasInvalidRegex($rule)) {
            $this->addError('ruleValue', 'Enter a valid regular expression with delimiters, for example /secret/i.');

            return null;
        }

        return AgentToolApprovalRuleValidator::normalize([$rule])[0];
    }

    /**
     * @param  array<int, mixed>  $rules  keyed by their position in the saved list
     * @param  array<string, mixed>  $arguments
     * @return array{number: int, action: string, reason: string}|null
     */
    private function firstMatch(array $rules, array $arguments): ?array
    {
        $evaluator = app(ArgumentPredicateEvaluator::class);

        foreach ($rules as $index => $rule) {
            $match = $evaluator->evaluate([$rule], $arguments);
            if ($match !== null) {
                return ['number' => $index + 1, 'action' => $match['action'], 'reason' => $match['reason']];
            }
        }

        return null;
    }

    private function closeForm(): void
    {
        $this->reset('formOpen', 'editingIndex', 'ruleArg', 'ruleOp', 'ruleValue', 'ruleTransform', 'ruleAction', 'ruleReason');
    }

    /**
     * @return list<mixed>
     */
    private static function decode(mixed $raw): array
    {
        $rules = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($rules) ? array_values($rules) : [];
    }

    /**
     * @param  array<int, mixed>  $rules
     */
    private static function hash(array $rules): string
    {
        return sha1((string) json_encode($rules));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function displayValue(mixed $value): string
    {
        if (is_array($value) && array_is_list($value) && array_filter($value, 'is_string') === $value) {
            return implode(', ', $value);
        }
        if (is_array($value) || is_bool($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return $value === null ? '' : (string) $value;
    }
}
