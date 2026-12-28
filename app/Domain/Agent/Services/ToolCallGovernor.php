<?php

namespace App\Domain\Agent\Services;

use App\Domain\Agent\Enums\AgentHookPosition;
use App\Domain\Agent\Enums\AgentHookType;
use App\Domain\Agent\Enums\ToolJudgeMode;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentHook;
use App\Domain\Agent\Models\AgentToolLockout;
use App\Domain\Approval\Actions\CreateActionProposalAction;
use App\Domain\Approval\Enums\ActionProposalStatus;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Audit\Services\OcsfMapper;
use App\Domain\Tool\Services\ToolApprovalGate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Per-tool-call governance (Squad borrow). Before a mutating tool runs, this
 * decides whether to allow or block the call based on:
 *   1. Reviewer-lockouts — a rejection encoded into runtime state, so the same
 *      agent cannot re-touch a resource a human/reviewer locked.
 *   2. OnToolCall guardrail hooks — user-configured, deterministic boundaries
 *      ("blocked commands", PII, etc.) enforced at the tool boundary instead of
 *      being whispered into the prompt.
 *   3. Argument predicates (eve borrow) — input-conditioned rules that gate a
 *      call by the value of a specific argument (e.g. a query that would scan
 *      more than N GB). A match either blocks the call or raises an
 *      ActionProposal for human approval. Gated behind the
 *      tool_governance.argument_predicates sub-flag.
 *
 * The three checks above are skipped when agent.tool_governance.enabled is off.
 *
 * An agent with config.tool_judge set also gets a second-model check
 * (ToolCallJudge) after them, whatever that flag says. Only an explicit allow
 * passes; anything else is held for approval or blocked, per the setting.
 *
 * With the flag off and no judge the legacy tool path is unchanged. Returns a
 * deny reason, or null to allow.
 */
class ToolCallGovernor
{
    public function __construct(
        private readonly AgentHookExecutor $hookExecutor,
        private readonly ArgumentPredicateEvaluator $predicates,
    ) {}

    /**
     * @param  array<string, mixed>  $args  The named tool-call arguments.
     * @param  array<string, mixed>  $replayContext  tool_id and execution context, stored on an approval request
     * @param  string|null  $task  What the agent was asked to do, shown to the judge
     * @return string|null Deny reason when blocked, or null to allow.
     */
    public function assert(Agent $agent, string $toolName, array $args, array $replayContext = [], ?string $task = null): ?string
    {
        if (config('agent.tool_governance.enabled')) {
            $candidates = $this->candidates($toolName, $args);

            $lockReason = $this->lockoutReason($agent, $candidates);
            if ($lockReason !== null) {
                return $this->deny($agent, $toolName, 'reviewer_lockout', $lockReason);
            }

            $guardReason = $this->guardrailReason($agent, $toolName, $args);
            if ($guardReason !== null) {
                return $this->deny($agent, $toolName, 'guardrail', $guardReason);
            }

            $predicateReason = $this->argumentPredicateReason($agent, $toolName, $args, $replayContext);
            if ($predicateReason !== null) {
                return $predicateReason;
            }
        }

        return $this->judgeReason($agent, $toolName, $args, $replayContext, $task);
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $replayContext
     */
    private function judgeReason(Agent $agent, string $toolName, array $args, array $replayContext, ?string $task): ?string
    {
        $mode = ToolJudgeMode::fromAgent($agent);
        if ($mode === null) {
            return null;
        }

        // The approved replay of a held call passes once, without a new verdict.
        if (ToolApprovalGate::consumeBypass($toolName, ToolApprovalGate::CONSUMER_JUDGE, (string) $agent->id)) {
            return null;
        }

        $judgement = app(ToolCallJudge::class)->judge($agent, $toolName, $args, $task);

        if ($judgement['verdict'] === ToolCallJudge::ALLOW) {
            $this->auditJudgement($agent, $toolName, $args, $replayContext, $mode, $judgement, 'allowed');

            return null;
        }

        $why = Str::limit($judgement['reason'], 300, '');
        $outcome = 'blocked';
        $reason = "the tool judge did not allow this call: {$why}";

        if ($mode === ToolJudgeMode::Approval) {
            try {
                $proposal = app(CreateActionProposalAction::class)->execute(
                    teamId: (string) $agent->team_id,
                    targetType: ToolApprovalGate::TARGET_TYPE,
                    targetId: null,
                    summary: "Tool '{$toolName}' needs approval: judge verdict {$judgement['verdict']}. {$why}",
                    payload: [
                        'tool' => $toolName,
                        'arguments' => $args,
                        'agent_id' => (string) $agent->id,
                        'tool_id' => is_string($replayContext['tool_id'] ?? null) ? $replayContext['tool_id'] : null,
                        'context' => ToolApprovalGate::replayContext($replayContext),
                        'source' => ToolApprovalGate::CONSUMER_JUDGE,
                        'judge' => $judgement,
                    ],
                    agentId: $agent->id,
                    riskLevel: 'high',
                    expiresAt: now()->addHours(24),
                );

                $outcome = 'held';
                $state = match ($proposal->getAttribute('status')) {
                    ActionProposalStatus::Approved => 'approved automatically by policy and queued to run',
                    ActionProposalStatus::Rejected => 'rejected by policy',
                    default => 'held for human approval',
                };
                $reason .= " — {$state} (proposal_id={$proposal->id}).";
            } catch (\Throwable $e) {
                Log::warning('ToolCallGovernor: failed to raise approval proposal', [
                    'agent_id' => $agent->id,
                    'tool' => $toolName,
                    'error' => $e->getMessage(),
                ]);
                $reason .= ' — the approval request could not be created, so the call did not run.';
            }
        }

        $this->auditJudgement($agent, $toolName, $args, $replayContext, $mode, $judgement, $outcome);

        return $this->deny($agent, $toolName, 'tool_judge', $reason);
    }

    /**
     * Argument names only, never values. A failure is logged and does not change
     * the outcome.
     *
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $replayContext
     * @param  array{verdict: string, reason: string, provider: string, model: string}  $judgement
     */
    private function auditJudgement(Agent $agent, string $toolName, array $args, array $replayContext, ToolJudgeMode $mode, array $judgement, string $outcome): void
    {
        try {
            $event = 'agent.tool_call_judged';
            $ocsf = OcsfMapper::classify($event);
            AuditEntry::create([
                'team_id' => $agent->team_id,
                'event' => $event,
                'ocsf_class_uid' => $ocsf['class_uid'],
                'ocsf_severity_id' => $ocsf['severity_id'],
                'subject_type' => Agent::class,
                'subject_id' => $agent->id,
                'properties' => [
                    'tool' => $toolName,
                    'tool_id' => $replayContext['tool_id'] ?? null,
                    'execution_id' => $replayContext['execution_id'] ?? null,
                    'mode' => $mode->value,
                    'verdict' => $judgement['verdict'],
                    'outcome' => $outcome,
                    'reason' => Str::limit($judgement['reason'], 2000),
                    'provider' => $judgement['provider'],
                    'model' => $judgement['model'],
                    'argument_names' => array_keys($args),
                ],
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('ToolCallGovernor: could not record a judge verdict', [
                'agent_id' => $agent->id,
                'tool' => $toolName,
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * Evaluate input-conditioned argument predicates declared on the agent's
     * OnToolCall guardrail hooks (config.arg_predicates). A `block` match denies
     * the call; a `require_approval` match denies the autonomous call AND raises
     * an ActionProposal so a human can approve it from the inbox (FleetQ has no
     * tool-call-level suspend/resume, so the call cannot be paused mid-flight —
     * it is held and re-driven after approval).
     *
     * @param  array<string, mixed>  $args
     */
    private function argumentPredicateReason(Agent $agent, string $toolName, array $args, array $replayContext = []): ?string
    {
        if (! config('agent.tool_governance.argument_predicates')) {
            return null;
        }

        $predicates = $this->collectPredicates($agent, $toolName);
        if ($predicates === []) {
            return null;
        }

        $match = $this->predicates->evaluate($predicates, $args);
        if ($match === null) {
            return null;
        }

        if ($match['action'] === 'require_approval') {
            // The approved replay of this exact call passes once.
            if (ToolApprovalGate::consumeBypass($toolName, ToolApprovalGate::CONSUMER_PREDICATE, (string) $agent->id)) {
                return null;
            }

            $this->raiseApprovalProposal($agent, $toolName, $args, $match, $replayContext);

            return $this->deny(
                $agent,
                $toolName,
                'arg_predicate_approval',
                $match['reason'].' — held for human approval.',
            );
        }

        return $this->deny($agent, $toolName, 'arg_predicate_block', $match['reason']);
    }

    /**
     * Gather predicate definitions from the agent's enabled OnToolCall guardrail
     * hooks (class-level + instance-level). A predicate may scope itself to a
     * single tool via a `tool` key; absent that, it applies to every tool.
     *
     * @return array<int, array<string, mixed>>
     */
    private function collectPredicates(Agent $agent, string $toolName): array
    {
        $hooks = AgentHook::where('team_id', $agent->team_id)
            ->where('position', AgentHookPosition::OnToolCall)
            ->where('type', AgentHookType::Guardrail)
            ->where('enabled', true)
            ->where(function ($q) use ($agent) {
                $q->whereNull('agent_id')->orWhere('agent_id', $agent->id);
            })
            ->get();

        $out = [];
        foreach ($hooks as $hook) {
            $defs = $hook->config['arg_predicates'] ?? null;
            if (! is_array($defs)) {
                continue;
            }

            foreach ($defs as $def) {
                if (! is_array($def)) {
                    continue;
                }

                $scopedTool = $def['tool'] ?? null;
                if (is_string($scopedTool) && $scopedTool !== '' && $scopedTool !== $toolName) {
                    continue;
                }

                $out[] = $def;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array{action: string, reason: string, arg: string, op: string}  $match
     */
    private function raiseApprovalProposal(Agent $agent, string $toolName, array $args, array $match, array $replayContext = []): void
    {
        try {
            app(CreateActionProposalAction::class)->execute(
                teamId: (string) $agent->team_id,
                // Same shape as ToolApprovalGate so ActionProposalExecutor can replay
                // it through the agent's own tools. The old `tool_call` type was
                // replayed through the assistant registry and always failed.
                targetType: ToolApprovalGate::TARGET_TYPE,
                targetId: null,
                summary: "Tool '{$toolName}' needs approval: {$match['reason']}",
                payload: [
                    'tool' => $toolName,
                    'arguments' => $args,
                    'agent_id' => (string) $agent->id,
                    'tool_id' => is_string($replayContext['tool_id'] ?? null) ? $replayContext['tool_id'] : null,
                    'context' => ToolApprovalGate::replayContext($replayContext),
                    'source' => ToolApprovalGate::CONSUMER_PREDICATE,
                    'predicate' => ['arg' => $match['arg'], 'op' => $match['op']],
                ],
                agentId: $agent->id,
                riskLevel: 'high',
                expiresAt: now()->addHours(24),
            );
        } catch (\Throwable $e) {
            Log::warning('ToolCallGovernor: failed to raise approval proposal', [
                'agent_id' => $agent->id,
                'tool' => $toolName,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The strings a lockout's `resource` can match against: the tool name plus
     * every string argument (file path, command, …).
     *
     * @param  array<string, mixed>  $args
     * @return array<int, string>
     */
    private function candidates(string $toolName, array $args): array
    {
        $candidates = [$toolName];

        foreach ($args as $value) {
            if (is_string($value) && $value !== '') {
                $candidates[] = $value;
            }
        }

        return $candidates;
    }

    /**
     * @param  array<int, string>  $candidates
     */
    private function lockoutReason(Agent $agent, array $candidates): ?string
    {
        $lockouts = AgentToolLockout::withoutGlobalScopes()
            ->where('team_id', $agent->team_id)
            ->whereNull('released_at')
            ->where(function ($q) use ($agent) {
                $q->whereNull('agent_id')->orWhere('agent_id', $agent->id);
            })
            ->get();

        foreach ($lockouts as $lockout) {
            if ($lockout->blocks($candidates)) {
                return $lockout->reason !== null && $lockout->reason !== ''
                    ? $lockout->reason
                    : "resource '{$lockout->resource}' is locked for review";
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function guardrailReason(Agent $agent, string $toolName, array $args): ?string
    {
        $context = $this->hookExecutor->run(AgentHookPosition::OnToolCall, $agent, [
            'tool_name' => $toolName,
            'tool_input' => json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '',
            'input' => $args,
        ]);

        if (! empty($context['cancel'])) {
            return is_string($context['cancel_reason'] ?? null) && $context['cancel_reason'] !== ''
                ? $context['cancel_reason']
                : 'blocked by OnToolCall guardrail';
        }

        return null;
    }

    private function deny(Agent $agent, string $toolName, string $kind, string $reason): string
    {
        Log::warning('ToolCallGovernor: blocked tool call', [
            'agent_id' => $agent->id,
            'team_id' => $agent->team_id,
            'tool' => $toolName,
            'kind' => $kind,
            'reason' => $reason,
        ]);

        return $reason;
    }
}
