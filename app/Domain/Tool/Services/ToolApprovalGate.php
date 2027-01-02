<?php

namespace App\Domain\Tool\Services;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Services\ArgumentPredicateEvaluator;
use App\Domain\Approval\Actions\CreateActionProposalAction;
use App\Domain\Approval\Enums\ActionProposalStatus;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Audit\Services\OcsfMapper;
use App\Domain\Tool\Enums\ApprovalTimeoutAction;
use App\Domain\Tool\Models\Tool;
use App\Infrastructure\AI\Exceptions\BridgeNotConnectedException;
use App\Infrastructure\Telemetry\AttributeRedactor;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Prism\Prism\Tool as PrismToolObject;
use ReflectionProperty;
use Throwable;

/**
 * Enforces agent_tool.approval_mode = ask.
 *
 * A gated tool never runs when the model calls it. The call is stored as an
 * `agent_tool_call` ActionProposal (tool name + named arguments) and the model
 * gets a short result naming the proposal. When a human approves it,
 * ExecuteActionProposalJob replays exactly that call: ActionProposalExecutor
 * re-resolves the agent's tools and calls the tool inside withBypass(), a
 * one-shot grant scoped to the tool name and the agent.
 *
 * FleetQ cannot suspend an LLM turn, so the run that asked does not wait; the
 * replay result is stored on the proposal.
 *
 * Timeout: expires_at = now + approval_timeout_minutes. ExpireStaleApprovalsAction
 * settles the proposal once that passes: deny and skip expire it, allow approves it.
 *
 * Conditions (agent_tool.approval_conditions, approval_mode = auto only): see
 * wrapConditional(). A call whose arguments match a rule is held the same way
 * (payload source = approval_condition), refused, or (require_justification)
 * run only when the model gives a written reason, which is stored on an
 * AuditEntry; other calls run directly. A justification given for a held call
 * is stored on the proposal payload, never in payload.arguments. A log_only
 * rule never changes the outcome: a match is recorded as an AuditEntry
 * (AUDIT_EVENT_OBSERVED) so a rule can be tried before it is enforced.
 */
final class ToolApprovalGate
{
    public const TARGET_TYPE = 'agent_tool_call';

    public const BYPASS_BINDING = 'agent_tool_approval.bypass';

    public const CONSUMER_ASK = 'ask';

    public const CONSUMER_PREDICATE = 'argument_predicate';

    public const CONSUMER_JUDGE = 'tool_judge';

    public const SOURCE_CONDITION = 'approval_condition';

    public const DEFAULT_TIMEOUT_MINUTES = 30;

    public const JUSTIFICATION_ARG = 'justification';

    public const AUDIT_EVENT_JUSTIFIED = 'agent.tool_call_justified';

    public const AUDIT_EVENT_OBSERVED = 'agent.tool_call_rule_observed';

    public function __construct(
        private readonly CreateActionProposalAction $createProposal,
    ) {}

    /**
     * @param  array<int, PrismToolObject>  $prismTools
     * @param  array<string, mixed>  $replayContext  project_id, allowed_tool_ids, execution_id, sidecar_session_id of the calling execution
     * @return array<int, PrismToolObject>
     */
    public function wrap(array $prismTools, Agent $agent, Tool $tool, ?int $timeoutMinutes = null, ApprovalTimeoutAction|string|null $timeoutAction = null, array $replayContext = []): array
    {
        $minutes = $timeoutMinutes !== null && $timeoutMinutes > 0 ? $timeoutMinutes : self::DEFAULT_TIMEOUT_MINUTES;
        $action = $timeoutAction instanceof ApprovalTimeoutAction
            ? $timeoutAction
            : (ApprovalTimeoutAction::tryFrom((string) $timeoutAction) ?? ApprovalTimeoutAction::Deny);

        return array_map(
            fn (PrismToolObject $prismTool): PrismToolObject => $this->wrapOne($prismTool, $agent, $tool, $minutes, $action, $replayContext),
            $prismTools,
        );
    }

    /**
     * @param  array<string, mixed>  $replayContext
     */
    private function wrapOne(PrismToolObject $prismTool, Agent $agent, Tool $tool, int $minutes, ApprovalTimeoutAction $action, array $replayContext): PrismToolObject
    {
        $original = (new ReflectionProperty(PrismToolObject::class, 'fn'))->getValue($prismTool);
        $name = $prismTool->name();
        $paramNames = array_map('strval', array_keys($prismTool->parameters()));
        $teamId = (string) $agent->team_id;
        $agentId = (string) $agent->id;
        $toolId = (string) $tool->id;
        $createProposal = $this->createProposal;
        $context = self::replayContext($replayContext);

        $gated = clone $prismTool;
        $gated->for(rtrim($prismTool->description()).' Requires human approval: a call records an approval request and returns its id; the tool runs only after a person approves it.');
        $gated->using(function (...$args) use ($original, $name, $paramNames, $teamId, $agentId, $toolId, $minutes, $action, $createProposal, $context) {
            if (self::consumeBypass($name, self::CONSUMER_ASK, $agentId)) {
                return $original(...$args);
            }

            $arguments = self::namedArguments($args, $paramNames);

            return self::holdForApproval($createProposal, $teamId, $agentId, $toolId, $name, $arguments, $minutes, $action, $context, [
                'source' => self::CONSUMER_ASK,
            ], '');
        });

        return $gated;
    }

    /**
     * Separates log_only rules from enforcing ones, keeping the original
     * indexes. log_only rules never change the outcome of a call; they are
     * evaluated on their own so they cannot shadow an enforcing rule listed
     * after them.
     *
     * @param  array<int, mixed>  $conditions
     * @return array{observe: array<int, mixed>, enforce: array<int, mixed>}
     */
    public static function splitConditions(array $conditions): array
    {
        $observe = [];
        $enforce = [];
        foreach ($conditions as $index => $condition) {
            if (is_array($condition) && ($condition['action'] ?? null) === 'log_only') {
                $observe[$index] = $condition;
            } else {
                $enforce[$index] = $condition;
            }
        }

        return ['observe' => $observe, 'enforce' => $enforce];
    }

    /**
     * Whether wrapped tools, and so these rules, run for this provider. Only
     * PrismAiGateway runs them: local CLI and bridge gateways do not use the
     * request's tools.
     */
    public static function enforcesForProvider(string $provider): bool
    {
        return $provider !== 'local'
            && ! config("llm_providers.{$provider}.local", false)
            && ! BridgeNotConnectedException::usesBridge($provider);
    }

    /**
     * Enforces agent_tool.approval_conditions for a tool in approval_mode=auto.
     * A call runs as usual unless its arguments match a rule; a matching rule
     * with action block refuses the call, one with require_approval holds it
     * as an approval request exactly like approval_mode=ask, and one with
     * require_justification runs it only when the reserved optional
     * 'justification' argument is not empty (recorded as an AuditEntry).
     * The justification is always removed before the original tool runs.
     * log_only rules are evaluated first and on their own: the first matching
     * one writes an audit row, then the other rules decide as usual (a call
     * blocked or held by them is still recorded as "would have matched").
     *
     * @param  array<int, PrismToolObject>  $prismTools
     * @param  array<int, mixed>  $conditions  ArgumentPredicateEvaluator rules
     * @param  array<string, mixed>  $replayContext
     * @return array<int, PrismToolObject>
     */
    public function wrapConditional(array $prismTools, Agent $agent, Tool $tool, array $conditions, ?int $timeoutMinutes, ApprovalTimeoutAction|string|null $timeoutAction, array $replayContext): array
    {
        $minutes = $timeoutMinutes !== null && $timeoutMinutes > 0 ? $timeoutMinutes : self::DEFAULT_TIMEOUT_MINUTES;
        $action = $timeoutAction instanceof ApprovalTimeoutAction
            ? $timeoutAction
            : (ApprovalTimeoutAction::tryFrom((string) $timeoutAction) ?? ApprovalTimeoutAction::Deny);

        return array_map(
            fn (PrismToolObject $prismTool): PrismToolObject => $this->wrapConditionalOne($prismTool, $agent, $tool, $conditions, $minutes, $action, $replayContext),
            $prismTools,
        );
    }

    /**
     * @param  array<int, mixed>  $conditions
     * @param  array<string, mixed>  $replayContext
     */
    private function wrapConditionalOne(PrismToolObject $prismTool, Agent $agent, Tool $tool, array $conditions, int $minutes, ApprovalTimeoutAction $action, array $replayContext): PrismToolObject
    {
        $original = (new ReflectionProperty(PrismToolObject::class, 'fn'))->getValue($prismTool);
        $name = $prismTool->name();
        $paramNames = array_map('strval', array_keys($prismTool->parameters()));
        $teamId = (string) $agent->team_id;
        $agentId = (string) $agent->id;
        $toolId = (string) $tool->id;
        $createProposal = $this->createProposal;
        $context = self::replayContext($replayContext);

        $gated = clone $prismTool;
        $gated->for(rtrim($prismTool->description()).' Some calls need human approval depending on their arguments; such a call records an approval request and runs only after a person approves it. Some calls also need a written justification.');

        // The reserved optional 'justification' argument is added only when the
        // tool does not declare one itself; it never reaches the original tool.
        $reserved = ! in_array(self::JUSTIFICATION_ARG, $paramNames, true);
        if ($reserved) {
            $gated->withStringParameter(
                self::JUSTIFICATION_ARG,
                'Why this call is needed. Some argument values require a written reason; it is recorded for auditors and shown to approvers.',
                required: false,
            );
        }
        $positionalIndex = count($paramNames);

        ['observe' => $observeRules, 'enforce' => $enforceRules] = self::splitConditions($conditions);

        $gated->using(function (...$args) use ($original, $name, $paramNames, $teamId, $agentId, $toolId, $observeRules, $enforceRules, $minutes, $action, $createProposal, $context, $reserved, $positionalIndex) {
            $justification = null;
            if ($reserved) {
                $raw = null;
                if (array_key_exists(self::JUSTIFICATION_ARG, $args)) {
                    $raw = $args[self::JUSTIFICATION_ARG];
                    unset($args[self::JUSTIFICATION_ARG]);
                } elseif (array_key_exists($positionalIndex, $args)) {
                    $raw = $args[$positionalIndex];
                    unset($args[$positionalIndex]);
                }
                $justification = is_scalar($raw) ? trim((string) $raw) : null;
                $justification = $justification === '' ? null : $justification;
            }

            if (self::consumeBypass($name, self::CONSUMER_ASK, $agentId)) {
                return $original(...$args);
            }

            $arguments = self::namedArguments($args, $paramNames);
            $evaluator = app(ArgumentPredicateEvaluator::class);

            if ($observeRules !== []) {
                $observed = $evaluator->evaluate($observeRules, $arguments);
                if ($observed !== null) {
                    self::recordObservation($teamId, $agentId, $toolId, $name, $observed, $arguments);
                }
            }

            $match = $evaluator->evaluate($enforceRules, $arguments);

            if ($match === null) {
                return $original(...$args);
            }

            if ($match['action'] === 'require_justification') {
                if ($justification === null) {
                    Log::info('ToolApprovalGate: call refused for a missing justification', [
                        'agent_id' => $agentId,
                        'tool' => $name,
                        'arg' => $match['arg'],
                        'op' => $match['op'],
                    ]);

                    return "Tool {$name} requires a written justification for this call: {$match['reason']}. Call it again with a 'justification' argument explaining why. The tool did not run.";
                }

                try {
                    $ocsf = OcsfMapper::classify(self::AUDIT_EVENT_JUSTIFIED);
                    AuditEntry::create([
                        'team_id' => $teamId,
                        'event' => self::AUDIT_EVENT_JUSTIFIED,
                        'ocsf_class_uid' => $ocsf['class_uid'],
                        'ocsf_severity_id' => $ocsf['severity_id'],
                        'subject_type' => Agent::class,
                        'subject_id' => $agentId,
                        'properties' => [
                            'tool' => $name,
                            'tool_id' => $toolId,
                            'arg' => $match['arg'],
                            'op' => $match['op'],
                            'rule_reason' => $match['reason'],
                            'justification' => Str::limit($justification, 2000),
                        ],
                        'created_at' => now(),
                    ]);
                } catch (Throwable $e) {
                    Log::warning('ToolApprovalGate: could not record a justification; call refused', [
                        'agent_id' => $agentId,
                        'tool' => $name,
                        'exception' => $e::class,
                    ]);

                    return "Tool {$name} requires a written justification, but it could not be recorded. The tool did not run.";
                }

                return $original(...$args);
            }

            if ($match['action'] === 'block') {
                Log::warning('ToolApprovalGate: call refused by an approval condition', [
                    'agent_id' => $agentId,
                    'tool' => $name,
                    'arg' => $match['arg'],
                    'op' => $match['op'],
                ]);

                return "Tool {$name} was refused by an approval rule: {$match['reason']}. The tool did not run.";
            }

            $extraPayload = [
                'source' => self::SOURCE_CONDITION,
                'condition' => ['arg' => $match['arg'], 'op' => $match['op']],
            ];
            if ($justification !== null) {
                $extraPayload['justification'] = Str::limit($justification, 2000);
            }

            return self::holdForApproval($createProposal, $teamId, $agentId, $toolId, $name, $arguments, $minutes, $action, $context, $extraPayload, ' — '.$match['reason']);
        });

        return $gated;
    }

    /**
     * Record that a log_only rule matched a call. Only the argument names and
     * the matched argument (stringified, truncated, redacted for secret-like
     * names) are stored. A failure is logged and never stops the call.
     *
     * @param  array{action: string, reason: string, arg: string, op: string, rule_key: string}  $match
     * @param  array<string, mixed>  $arguments
     */
    private static function recordObservation(string $teamId, string $agentId, string $toolId, string $name, array $match, array $arguments): void
    {
        try {
            $raw = $arguments[$match['arg']] ?? null;
            $value = match (true) {
                is_array($raw), is_object($raw) => (string) json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                is_bool($raw) => $raw ? 'true' : 'false',
                is_scalar($raw) => (string) $raw,
                default => '',
            };
            $value = (new AttributeRedactor)->shouldRedact($match['arg']) ? '[REDACTED]' : Str::limit($value, 200);

            $ocsf = OcsfMapper::classify(self::AUDIT_EVENT_OBSERVED);
            AuditEntry::create([
                'team_id' => $teamId,
                'event' => self::AUDIT_EVENT_OBSERVED,
                'ocsf_class_uid' => $ocsf['class_uid'],
                'ocsf_severity_id' => $ocsf['severity_id'],
                'subject_type' => Agent::class,
                'subject_id' => $agentId,
                'properties' => [
                    'tool' => $name,
                    'tool_id' => $toolId,
                    'rule_key' => $match['rule_key'],
                    'arg' => $match['arg'],
                    'op' => $match['op'],
                    'rule_reason' => $match['reason'],
                    'argument_names' => array_keys($arguments),
                    'matched_value' => $value,
                ],
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('ToolApprovalGate: could not record a log_only rule match', [
                'agent_id' => $agentId,
                'tool' => $name,
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * Store the call as an approval request and tell the model what happened.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $extraPayload  source (and the matched condition)
     */
    private static function holdForApproval(CreateActionProposalAction $createProposal, string $teamId, string $agentId, string $toolId, string $name, array $arguments, int $minutes, ApprovalTimeoutAction $action, array $context, array $extraPayload, string $summarySuffix): string
    {
        try {
            $proposal = $createProposal->execute(
                teamId: $teamId,
                targetType: self::TARGET_TYPE,
                targetId: $toolId,
                summary: "Agent tool call needs approval: {$name}".self::summaryHint($arguments).$summarySuffix,
                payload: array_merge([
                    'tool' => $name,
                    'arguments' => $arguments,
                    'agent_id' => $agentId,
                    'tool_id' => $toolId,
                ], $extraPayload, [
                    'timeout_action' => $action->value,
                    'context' => $context,
                ]),
                agentId: $agentId,
                riskLevel: 'high',
                expiresAt: now()->addMinutes($minutes),
            );
        } catch (Throwable $e) {
            Log::warning('ToolApprovalGate: could not create approval request; call refused', [
                'agent_id' => $agentId,
                'tool' => $name,
                'exception' => $e::class,
            ]);

            return "Tool {$name} requires human approval, but the approval request could not be created. The tool did not run.";
        }

        $status = $proposal->getAttribute('status');
        $statusValue = $status instanceof ActionProposalStatus ? $status->value : (string) $status;

        return match ($statusValue) {
            ActionProposalStatus::Approved->value => "Tool {$name} was approved automatically by policy (proposal_id={$proposal->id}) and is queued to run. Its result is recorded on the proposal, not returned here.",
            ActionProposalStatus::Rejected->value => "Tool {$name} was rejected by policy (proposal_id={$proposal->id}): ".Str::limit((string) $proposal->decision_reason, 300).' The tool did not run.',
            default => "Tool {$name} is waiting for human approval (proposal_id={$proposal->id}, window {$minutes} min). It has not run. Continue without its result, or report that approval is pending.",
        };
    }

    /**
     * Run $fn with a one-shot approval bypass for one tool of one agent. Each
     * gate (ask, argument predicate) can consume the grant once; the grant is
     * removed when $fn returns or throws.
     *
     * @template T
     *
     * @param  Closure(): T  $fn
     * @return T
     */
    public static function withBypass(string $toolName, string $agentId, Closure $fn): mixed
    {
        app()->instance(self::BYPASS_BINDING, [
            'tool' => $toolName,
            'agent_id' => $agentId,
            'consumers' => [self::CONSUMER_ASK => true, self::CONSUMER_PREDICATE => true, self::CONSUMER_JUDGE => true],
        ]);

        try {
            return $fn();
        } finally {
            app()->forgetInstance(self::BYPASS_BINDING);
        }
    }

    public static function consumeBypass(string $toolName, string $consumer, string $agentId): bool
    {
        if (! app()->bound(self::BYPASS_BINDING)) {
            return false;
        }

        $grant = app(self::BYPASS_BINDING);

        if (! is_array($grant)
            || ($grant['tool'] ?? null) !== $toolName
            || ($grant['agent_id'] ?? null) !== $agentId
            || empty($grant['consumers'][$consumer])) {
            return false;
        }

        unset($grant['consumers'][$consumer]);
        app()->instance(self::BYPASS_BINDING, $grant);

        return true;
    }

    /**
     * The execution context an approved call is replayed in. Only known keys are
     * kept so nothing else from the resolver ends up in the proposal payload.
     *
     * @param  array<string, mixed>  $context
     * @return array{project_id: ?string, allowed_tool_ids: ?array<int, string>, execution_id: ?string, sidecar_session_id: ?string}
     */
    public static function replayContext(array $context): array
    {
        $string = fn (string $key): ?string => is_string($context[$key] ?? null) && $context[$key] !== '' ? $context[$key] : null;

        return [
            'project_id' => $string('project_id'),
            'allowed_tool_ids' => is_array($context['allowed_tool_ids'] ?? null)
                ? array_values(array_map('strval', $context['allowed_tool_ids']))
                : null,
            'execution_id' => $string('execution_id'),
            'sidecar_session_id' => $string('sidecar_session_id'),
        ];
    }

    /**
     * Prism passes the model's arguments by name. A positional call (a direct
     * handle('x') from code) is mapped onto the declared parameter order so the
     * stored call can be replayed by name.
     *
     * @param  array<int|string, mixed>  $args
     * @param  array<int, string>  $paramNames
     * @return array<string, mixed>
     */
    private static function namedArguments(array $args, array $paramNames): array
    {
        $named = [];
        foreach ($args as $key => $value) {
            if (is_string($key)) {
                $named[$key] = $value;
            } elseif (isset($paramNames[$key])) {
                $named[$paramNames[$key]] = $value;
            }
        }

        return $named;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private static function summaryHint(array $arguments): string
    {
        foreach ($arguments as $value) {
            if (is_scalar($value) && (string) $value !== '') {
                return ' ('.Str::limit((string) $value, 80).')';
            }
        }

        return '';
    }
}
