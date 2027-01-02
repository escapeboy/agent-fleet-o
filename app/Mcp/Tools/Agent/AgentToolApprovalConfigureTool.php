<?php

namespace App\Mcp\Tools\Agent;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Support\AgentToolApprovalRuleValidator;
use App\Domain\Tool\Models\Tool;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool as McpTool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
// @mcp-cross-tenant transitive-via-agent — agent_id team-verified upstream
class AgentToolApprovalConfigureTool extends McpTool
{
    use HasStructuredErrors;

    protected string $name = 'agent_tool_approval_configure';

    protected string $description = 'Configure tool-level execution approval settings on the agent-tool pivot. Controls whether a tool auto-executes, requires approval, or is denied. With ask, each call by the agent creates an approval request (action proposal) and the tool runs only after a person approves it; the timeout action decides what happens when nobody decides in time. With auto, approval_conditions can make only calls whose arguments match a rule (e.g. amount gt 1000) ask for approval, be refused, or run only with a written justification from the agent (require_justification, recorded in the audit log). A log_only rule lets the call run and only records a match in the audit log, so a rule can be tried before it is enforced.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'agent_id' => $schema->string()
                ->description('The agent UUID')
                ->required(),
            'tool_id' => $schema->string()
                ->description('The tool UUID')
                ->required(),
            'approval_mode' => $schema->string()
                ->description('Approval mode: auto (default), ask (require approval), deny (always deny)')
                ->enum(['auto', 'ask', 'deny']),
            'approval_timeout_minutes' => $schema->integer()
                ->description('Minutes to wait for approval before timeout action (default 30)'),
            'approval_timeout_action' => $schema->string()
                ->description('Action on timeout: deny (fail), skip (continue without tool), allow (proceed)')
                ->enum(['deny', 'skip', 'allow']),
            'approval_conditions' => $schema->array()
                ->description('Argument rules, used only when approval_mode is auto: a call asks for approval (or is refused) only when its arguments match a rule; other calls run directly. Each rule: {arg, op, value, transform?, action?, reason?}. arg is a top-level argument name. value (required) is the threshold: a number, a string, a regex for matches, or a domain or list of domains for domain_not_in. op: '.implode('|', AgentToolApprovalRuleValidator::OPS).' (domain_not_in takes a domain or list of domains and matches when any email address in the argument is outside them and their subdomains). transform: '.implode('|', AgentToolApprovalRuleValidator::TRANSFORMS).'. action: block|require_approval|require_justification|log_only (default require_approval); require_justification lets the call run only when the agent gives a written reason in a justification argument, which is recorded in the audit log. log_only lets the call run and only records a match in the audit log, so a rule can be tried before it is enforced. The first matching rule wins. Pass [] to clear. Max 20 rules.')
                ->items($schema->object([
                    'arg' => $schema->string()->required(),
                    'op' => $schema->string()->enum(AgentToolApprovalRuleValidator::OPS)->required(),
                    'transform' => $schema->string()->enum(AgentToolApprovalRuleValidator::TRANSFORMS),
                    'action' => $schema->string()->enum(AgentToolApprovalRuleValidator::ACTIONS),
                    'reason' => $schema->string(),
                ])),
        ];
    }

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'agent_id' => 'required|string',
            'tool_id' => 'required|string',
            'approval_mode' => 'nullable|string|in:auto,ask,deny',
            'approval_timeout_minutes' => 'nullable|integer|min:1|max:1440',
            'approval_timeout_action' => 'nullable|string|in:deny,skip,allow',
            'approval_conditions' => 'nullable|array|max:'.AgentToolApprovalRuleValidator::MAX_RULES,
            'approval_conditions.*' => 'array',
            ...AgentToolApprovalRuleValidator::rules('approval_conditions.*'),
        ]);

        $conditions = null;
        $setConditions = array_key_exists('approval_conditions', $validated);
        if ($setConditions && is_array($validated['approval_conditions']) && $validated['approval_conditions'] !== []) {
            foreach ($validated['approval_conditions'] as $rule) {
                if (AgentToolApprovalRuleValidator::hasInvalidRegex($rule)) {
                    return $this->invalidArgumentError("Condition on '{$rule['arg']}': value is not a valid regex.");
                }
            }
            $conditions = AgentToolApprovalRuleValidator::normalize($validated['approval_conditions']);
        }

        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? auth()->user()?->current_team_id;
        if (! $teamId) {
            return $this->permissionDeniedError('No current team.');
        }

        $agent = Agent::withoutGlobalScopes()->where('team_id', $teamId)->find($validated['agent_id']);
        if (! $agent) {
            return $this->notFoundError('agent');
        }

        $tool = Tool::withoutGlobalScopes()->where('team_id', $teamId)->find($validated['tool_id']);
        if (! $tool) {
            $tool = Tool::withoutGlobalScopes()->whereNull('team_id')->find($validated['tool_id']);
            if (! $tool) {
                return $this->notFoundError('tool');
            }
        }

        $pivotExists = DB::table('agent_tool')
            ->where('agent_id', $agent->id)
            ->where('tool_id', $tool->id)
            ->exists();

        if (! $pivotExists) {
            return $this->failedPreconditionError('Tool is not attached to this agent.');
        }

        $update = [];
        if (isset($validated['approval_mode'])) {
            $update['approval_mode'] = $validated['approval_mode'];
        }
        if (isset($validated['approval_timeout_minutes'])) {
            $update['approval_timeout_minutes'] = $validated['approval_timeout_minutes'];
        }
        if (isset($validated['approval_timeout_action'])) {
            $update['approval_timeout_action'] = $validated['approval_timeout_action'];
        }

        if ($setConditions) {
            $update['approval_conditions'] = $conditions === null ? null : json_encode($conditions);
        }

        if (empty($update)) {
            return $this->invalidArgumentError('No fields to update. Provide at least one of: approval_mode, approval_timeout_minutes, approval_timeout_action, approval_conditions.');
        }

        DB::table('agent_tool')
            ->where('agent_id', $agent->id)
            ->where('tool_id', $tool->id)
            ->update($update);

        $pivot = DB::table('agent_tool')
            ->where('agent_id', $agent->id)
            ->where('tool_id', $tool->id)
            ->first();

        return Response::text(json_encode([
            'success' => true,
            'agent_id' => $agent->id,
            'tool_id' => $tool->id,
            'approval_mode' => $pivot->approval_mode,
            'approval_timeout_minutes' => $pivot->approval_timeout_minutes,
            'approval_timeout_action' => $pivot->approval_timeout_action,
            'approval_conditions' => is_string($pivot->approval_conditions ?? null)
                ? json_decode($pivot->approval_conditions, true)
                : null,
        ]));
    }
}
