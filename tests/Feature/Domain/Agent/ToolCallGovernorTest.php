<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Enums\ToolLockoutMatchMode;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentHook;
use App\Domain\Agent\Models\AgentToolLockout;
use App\Domain\Agent\Services\ToolCallGovernor;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Services\ToolApprovalGate;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class ToolCallGovernorTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent.tool_governance.enabled' => true]);
        $this->team = Team::factory()->create();
        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
    }

    private function governor(): ToolCallGovernor
    {
        return app(ToolCallGovernor::class);
    }

    private function lock(string $resource, ToolLockoutMatchMode $mode = ToolLockoutMatchMode::Equals, ?string $agentId = null, ?string $reason = 'locked for review'): AgentToolLockout
    {
        return AgentToolLockout::create([
            'team_id' => $this->team->id,
            'agent_id' => $agentId,
            'resource' => $resource,
            'match_mode' => $mode,
            'reason' => $reason,
        ]);
    }

    public function test_no_op_when_flag_disabled(): void
    {
        config(['agent.tool_governance.enabled' => false]);
        $this->lock('src/auth.php');

        $this->assertNull($this->governor()->assert($this->agent, 'file_write', ['path' => 'src/auth.php', 'content' => 'x']));
    }

    public function test_allows_when_no_rules(): void
    {
        $this->assertNull($this->governor()->assert($this->agent, 'file_write', ['path' => 'src/clean.php', 'content' => 'x']));
    }

    public function test_lockout_equals_blocks_matching_path(): void
    {
        $this->lock('src/auth.php', reason: 'Auth needs a second reviewer.');

        $reason = $this->governor()->assert($this->agent, 'file_write', ['path' => 'src/auth.php', 'content' => 'x']);
        $this->assertSame('Auth needs a second reviewer.', $reason);

        // A different path is not blocked.
        $this->assertNull($this->governor()->assert($this->agent, 'file_write', ['path' => 'src/other.php', 'content' => 'x']));
    }

    public function test_lockout_prefix_and_contains_modes(): void
    {
        $this->lock('src/secure/', ToolLockoutMatchMode::Prefix);
        $this->assertNotNull($this->governor()->assert($this->agent, 'file_write', ['path' => 'src/secure/keys.php', 'content' => 'x']));

        $other = Agent::factory()->create(['team_id' => $this->team->id]);
        AgentToolLockout::create([
            'team_id' => $this->team->id, 'agent_id' => $other->id,
            'resource' => 'rm -rf', 'match_mode' => ToolLockoutMatchMode::Contains, 'reason' => 'no',
        ]);
        $this->assertNotNull($this->governor()->assert($other, 'bash_execute', ['command' => 'sudo rm -rf /tmp']));
    }

    public function test_released_lockout_does_not_block(): void
    {
        $lock = $this->lock('src/auth.php');
        $lock->update(['released_at' => now()]);

        $this->assertNull($this->governor()->assert($this->agent, 'file_write', ['path' => 'src/auth.php', 'content' => 'x']));
    }

    public function test_team_wide_lockout_applies_to_any_agent(): void
    {
        $this->lock('deploy.sh', reason: 'Frozen during incident.'); // agent_id null = team-wide
        $other = Agent::factory()->create(['team_id' => $this->team->id]);

        $this->assertNotNull($this->governor()->assert($other, 'bash_execute', ['command' => 'deploy.sh']));
    }

    public function test_agent_specific_lockout_does_not_leak_to_other_agent(): void
    {
        $other = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->lock('src/auth.php', agentId: $this->agent->id);

        // Locked for $this->agent, but $other is free.
        $this->assertNotNull($this->governor()->assert($this->agent, 'file_write', ['path' => 'src/auth.php', 'content' => 'x']));
        $this->assertNull($this->governor()->assert($other, 'file_write', ['path' => 'src/auth.php', 'content' => 'x']));
    }

    public function test_lockout_is_tenant_isolated(): void
    {
        $teamB = Team::factory()->create();
        $agentB = Agent::factory()->create(['team_id' => $teamB->id]);
        $this->lock('src/auth.php'); // team A

        // Team B's agent hitting the same path is not affected by team A's lockout.
        $this->assertNull($this->governor()->assert($agentB, 'file_write', ['path' => 'src/auth.php', 'content' => 'x']));
    }

    public function test_on_tool_call_guardrail_blocks_dangerous_command(): void
    {
        AgentHook::create([
            'team_id' => $this->team->id,
            'agent_id' => null,
            'name' => 'Block rm -rf',
            'position' => 'on_tool_call',
            'type' => 'guardrail',
            'config' => ['rules' => [[
                'field' => 'tool_input',
                'operator' => 'contains',
                'value' => 'rm -rf',
                'message' => 'Destructive command blocked by guardrail.',
            ]]],
            'priority' => 0,
            'enabled' => true,
        ]);

        $reason = $this->governor()->assert($this->agent, 'bash_execute', ['command' => 'rm -rf /tmp/x']);
        $this->assertSame('Destructive command blocked by guardrail.', $reason);

        // A safe command passes.
        $this->assertNull($this->governor()->assert($this->agent, 'bash_execute', ['command' => 'ls -la']));
    }

    private function argPredicateHook(array $predicates): AgentHook
    {
        return AgentHook::create([
            'team_id' => $this->team->id,
            'agent_id' => null,
            'name' => 'Arg predicates',
            'position' => 'on_tool_call',
            'type' => 'guardrail',
            'config' => ['arg_predicates' => $predicates],
            'priority' => 0,
            'enabled' => true,
        ]);
    }

    public function test_arg_predicate_blocks_when_threshold_exceeded(): void
    {
        config(['agent.tool_governance.argument_predicates' => true]);
        $this->argPredicateHook([
            ['arg' => 'scan_gb', 'op' => 'gt', 'value' => 50, 'action' => 'block', 'reason' => 'Scan too large.'],
        ]);

        $reason = $this->governor()->assert($this->agent, 'run_sql', ['scan_gb' => 80]);
        $this->assertSame('Scan too large.', $reason);

        // Under threshold passes.
        $this->assertNull($this->governor()->assert($this->agent, 'run_sql', ['scan_gb' => 10]));
    }

    public function test_arg_predicate_require_approval_raises_proposal_and_blocks(): void
    {
        config([
            'agent.tool_governance.argument_predicates' => true,
            'decision_rubric.enabled' => false,
        ]);
        $this->argPredicateHook([
            ['arg' => 'amount', 'op' => 'gte', 'value' => 1000, 'action' => 'require_approval', 'reason' => 'High spend.'],
        ]);

        $reason = $this->governor()->assert($this->agent, 'charge', ['amount' => 5000]);
        $this->assertNotNull($reason);
        $this->assertStringContainsString('held for human approval', $reason);

        $proposal = ActionProposal::where('team_id', $this->team->id)->where('target_type', 'agent_tool_call')->first();
        $this->assertNotNull($proposal);
        $this->assertSame($this->agent->id, $proposal->actor_agent_id);
        $this->assertSame('charge', $proposal->payload['tool']);
        $this->assertSame(['amount' => 5000], $proposal->payload['arguments']);
        $this->assertSame($this->agent->id, $proposal->payload['agent_id']);
        // Agent-raised proposals carry the same 24h approval window as the
        // assistant / integration / git gates — without it they never expire.
        $this->assertNotNull($proposal->expires_at);
        $this->assertTrue(Carbon::parse($proposal->expires_at)->between(now()->addHours(23), now()->addHours(25)));
    }

    public function test_arg_predicate_approval_records_tool_row_and_execution_context(): void
    {
        config([
            'agent.tool_governance.argument_predicates' => true,
            'decision_rubric.enabled' => false,
        ]);
        $this->argPredicateHook([
            ['arg' => 'amount', 'op' => 'gte', 'value' => 1000, 'action' => 'require_approval', 'reason' => 'High spend.'],
        ]);

        $this->governor()->assert($this->agent, 'charge', ['amount' => 5000], [
            'tool_id' => 'tool-row-1',
            'execution_id' => 'exec-1',
            'sidecar_session_id' => null,
            'unrelated' => 'must not be stored',
        ]);

        $payload = ActionProposal::sole()->payload;
        $this->assertSame('tool-row-1', $payload['tool_id']);
        $this->assertSame('exec-1', $payload['context']['execution_id']);
        $this->assertArrayNotHasKey('unrelated', $payload['context']);
    }

    public function test_arg_predicate_approval_passes_the_approved_replay_once(): void
    {
        config([
            'agent.tool_governance.argument_predicates' => true,
            'decision_rubric.enabled' => false,
        ]);
        $this->argPredicateHook([
            ['arg' => 'amount', 'op' => 'gte', 'value' => 1000, 'action' => 'require_approval', 'reason' => 'High spend.'],
        ]);

        $replayed = ToolApprovalGate::withBypass('charge', $this->agent->id, fn () => [
            $this->governor()->assert($this->agent, 'charge', ['amount' => 5000]),
            $this->governor()->assert($this->agent, 'charge', ['amount' => 5000]),
        ]);

        $this->assertNull($replayed[0], 'the approved replay passes');
        $this->assertNotNull($replayed[1], 'the grant is one-shot');
        $this->assertSame(1, ActionProposal::count());
    }

    public function test_arg_predicate_block_is_not_bypassed_by_an_approval_grant(): void
    {
        config(['agent.tool_governance.argument_predicates' => true]);
        $this->argPredicateHook([
            ['arg' => 'scan_gb', 'op' => 'gt', 'value' => 50, 'action' => 'block', 'reason' => 'Scan too large.'],
        ]);

        $reason = ToolApprovalGate::withBypass('run_sql', $this->agent->id, fn () => $this->governor()->assert($this->agent, 'run_sql', ['scan_gb' => 80]));

        $this->assertSame('Scan too large.', $reason);
    }

    public function test_log_only_hook_predicate_is_still_denied(): void
    {
        config(['agent.tool_governance.argument_predicates' => true]);
        $this->argPredicateHook([
            ['arg' => 'scan_gb', 'op' => 'gt', 'value' => 50, 'action' => 'log_only', 'reason' => 'Trial rule.'],
        ]);

        $this->assertSame('Trial rule.', $this->governor()->assert($this->agent, 'run_sql', ['scan_gb' => 80]));
        $this->assertSame(0, ActionProposal::count());
    }

    public function test_arg_predicate_is_noop_when_subflag_disabled(): void
    {
        config(['agent.tool_governance.argument_predicates' => false]);
        $this->argPredicateHook([
            ['arg' => 'scan_gb', 'op' => 'gt', 'value' => 50, 'action' => 'block', 'reason' => 'Scan too large.'],
        ]);

        $this->assertNull($this->governor()->assert($this->agent, 'run_sql', ['scan_gb' => 80]));
        $this->assertSame(0, ActionProposal::where('team_id', $this->team->id)->count());
    }

    public function test_arg_predicate_scoped_to_other_tool_does_not_apply(): void
    {
        config(['agent.tool_governance.argument_predicates' => true]);
        $this->argPredicateHook([
            ['arg' => 'scan_gb', 'op' => 'gt', 'value' => 50, 'tool' => 'run_sql', 'reason' => 'SQL only.'],
        ]);

        // Same arg on a different tool is untouched because the predicate is tool-scoped.
        $this->assertNull($this->governor()->assert($this->agent, 'other_tool', ['scan_gb' => 80]));
        // The scoped tool is gated.
        $this->assertSame('SQL only.', $this->governor()->assert($this->agent, 'run_sql', ['scan_gb' => 80]));
    }

    private function judgeReturns(?string $content, int $times = 1): void
    {
        /** @var AiGatewayInterface&MockInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $expectation = $gateway->shouldReceive('complete')->times($times);
        if ($content === null) {
            $expectation->andThrow(new \RuntimeException('unreachable'));
        } else {
            $expectation->andReturn(new AiResponseDTO(
                content: $content,
                parsedOutput: null,
                usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
                provider: 'anthropic',
                model: 'claude-haiku-4-5',
                latencyMs: 0,
            ));
        }
        app()->instance(AiGatewayInterface::class, $gateway);
    }

    private function optIn(string $mode): void
    {
        config(['decision_rubric.enabled' => false]);
        $this->agent->update(['config' => ['tool_judge' => $mode]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function judgeAudit(): array
    {
        return (array) AuditEntry::withoutGlobalScopes()->where('event', 'agent.tool_call_judged')->sole()->getAttribute('properties');
    }

    public function test_judge_is_not_called_without_opt_in(): void
    {
        $this->judgeReturns('{"verdict":"deny"}', times: 0);

        $this->assertNull($this->governor()->assert($this->agent, 'bash_execute', ['command' => 'ls']));

        $this->agent->update(['config' => ['tool_judge' => 'nonsense']]);
        $this->assertNull($this->governor()->assert($this->agent, 'bash_execute', ['command' => 'ls']));
    }

    public function test_judge_runs_when_tool_governance_is_disabled_and_allow_passes(): void
    {
        config(['agent.tool_governance.enabled' => false]);
        $this->optIn('block');
        $this->judgeReturns('{"verdict":"allow","reason":"fine"}');

        $this->assertNull($this->governor()->assert($this->agent, 'bash_execute', ['command' => 'secret-value']));

        $properties = $this->judgeAudit();
        $this->assertSame('allow', $properties['verdict']);
        $this->assertSame('allowed', $properties['outcome']);
        $this->assertSame('block', $properties['mode']);
        $this->assertSame(['command'], $properties['argument_names']);
        $this->assertStringNotContainsString('secret-value', (string) json_encode($properties));
    }

    public function test_deny_in_block_mode_returns_a_reason_without_a_proposal(): void
    {
        $this->optIn('block');
        $this->judgeReturns((string) json_encode(['verdict' => 'deny', 'reason' => str_repeat('r', 1000)]));

        $reason = $this->governor()->assert($this->agent, 'bash_execute', ['command' => 'rm -r .']);

        $this->assertNotNull($reason);
        $this->assertStringContainsString(str_repeat('r', 300), $reason);
        $this->assertStringNotContainsString(str_repeat('r', 301), $reason);
        $this->assertSame(0, ActionProposal::count());
        $this->assertSame('blocked', $this->judgeAudit()['outcome']);
    }

    public function test_deny_in_approval_mode_holds_the_call(): void
    {
        $this->optIn('approval');
        $this->judgeReturns('{"verdict":"deny","reason":"Outside the task."}');

        $reason = $this->governor()->assert($this->agent, 'bash_execute', ['command' => 'rm -r .'], ['tool_id' => 'tool-row-1']);

        $this->assertStringContainsString('held for human approval', (string) $reason);
        $proposal = ActionProposal::sole();
        $this->assertSame('agent_tool_call', $proposal->target_type);
        $this->assertSame('high', $proposal->risk_level);
        $this->assertSame($this->agent->id, $proposal->actor_agent_id);
        $this->assertStringContainsString('Outside the task.', $proposal->summary);
        $this->assertSame('tool_judge', $proposal->payload['source']);
        $this->assertSame('tool-row-1', $proposal->payload['tool_id']);
        $this->assertSame(['command' => 'rm -r .'], $proposal->payload['arguments']);
        $this->assertSame('deny', $proposal->payload['judge']['verdict']);
        $this->assertNotEmpty($proposal->payload['judge']['model']);
        $this->assertTrue(Carbon::parse($proposal->expires_at)->between(now()->addHours(23), now()->addHours(25)));
        $this->assertSame('held', $this->judgeAudit()['outcome']);
    }

    public function test_unreachable_judge_never_lets_the_call_run(): void
    {
        $this->optIn('block');
        $this->judgeReturns(null);

        $this->assertNotNull($this->governor()->assert($this->agent, 'ssh_execute', ['command' => 'uptime']));
        $this->assertSame('unavailable', $this->judgeAudit()['verdict']);
    }

    public function test_approved_replay_is_not_judged_again_and_passes_once(): void
    {
        $this->optIn('block');
        $this->judgeReturns('{"verdict":"deny"}', times: 1);

        $replayed = ToolApprovalGate::withBypass('bash_execute', $this->agent->id, fn () => [
            $this->governor()->assert($this->agent, 'bash_execute', ['command' => 'ls']),
            $this->governor()->assert($this->agent, 'bash_execute', ['command' => 'ls']),
        ]);

        $this->assertNull($replayed[0]);
        $this->assertNotNull($replayed[1]);
    }

    public function test_earlier_rules_deny_before_the_judge_is_asked(): void
    {
        $this->optIn('block');
        $this->judgeReturns('{"verdict":"allow"}', times: 0);
        $this->lock('src/auth.php', reason: 'Locked.');

        $this->assertSame('Locked.', $this->governor()->assert($this->agent, 'file_write', ['path' => 'src/auth.php', 'content' => 'x']));
    }
}
