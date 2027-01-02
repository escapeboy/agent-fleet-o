<?php

namespace Tests\Feature\Livewire\Agents;

use App\Domain\Agent\Models\Agent;
use App\Domain\Bridge\Enums\BridgeConnectionStatus;
use App\Domain\Bridge\Models\BridgeConnection;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Models\Tool;
use App\Infrastructure\AI\Exceptions\DataClassificationException;
use App\Infrastructure\AI\Exceptions\ModelNotAllowedException;
use App\Infrastructure\AI\Services\LocalAgentDiscovery;
use App\Infrastructure\AI\Services\ProviderResolver;
use App\Livewire\Agents\AgentDetailPage;
use App\Livewire\Agents\AgentToolApprovalRules;
use App\Mcp\Tools\Agent\AgentToolApprovalConfigureTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class AgentToolApprovalRulesTest extends TestCase
{
    use RefreshDatabase;

    private const EXISTING = ['arg' => 'amount', 'op' => 'gt', 'value' => 1000, 'action' => 'require_approval'];

    private Team $team;

    private User $owner;

    private Agent $agent;

    private Tool $payTool;

    private Tool $readTool;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->owner, $this->team] = $this->makeTeamUser('owner');
        $this->actingAs($this->owner);

        $this->agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
        ]);
        $this->payTool = Tool::factory()->create(['team_id' => $this->team->id, 'name' => 'Send payment']);
        $this->readTool = Tool::factory()->create(['team_id' => $this->team->id, 'name' => 'Read file']);
        $this->agent->tools()->attach($this->payTool->id, [
            'priority' => 0,
            'approval_mode' => 'auto',
            'approval_timeout_minutes' => 45,
            'approval_timeout_action' => 'skip',
            'approval_conditions' => [self::EXISTING],
        ]);
        $this->agent->tools()->attach($this->readTool->id, ['priority' => 1]);
    }

    /**
     * @return array{0: User, 1: Team}
     */
    private function makeTeamUser(string $role, ?Team $team = null): array
    {
        $user = User::factory()->create();
        $team ??= Team::create([
            'name' => 'Rules Team',
            'slug' => 'rules-'.bin2hex(random_bytes(4)),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $team->id]);
        $team->users()->attach($user, ['role' => $role]);

        return [$user->fresh(), $team];
    }

    private function rulesComponent(): Testable
    {
        return Livewire::test(AgentToolApprovalRules::class, ['agent' => $this->agent])
            ->set('selectedToolId', $this->payTool->id);
    }

    private function row(Tool $tool): object
    {
        $row = DB::table('agent_tool')->where('agent_id', $this->agent->id)->where('tool_id', $tool->id)->first();
        $this->assertNotNull($row);

        return $row;
    }

    private function stored(?Tool $tool = null): mixed
    {
        $raw = $this->row($tool ?? $this->payTool)->approval_conditions;

        return $raw === null ? null : json_decode((string) $raw, true);
    }

    /**
     * @param  list<array<string, mixed>>  $rules
     */
    private function store(array $rules): void
    {
        DB::table('agent_tool')
            ->where('agent_id', $this->agent->id)
            ->where('tool_id', $this->payTool->id)
            ->update(['approval_conditions' => json_encode($rules)]);
    }

    private function addRule(Testable $component, string $op, string $value, string $arg = 'to'): Testable
    {
        return $component->call('startAdd')
            ->set('ruleArg', $arg)
            ->set('ruleOp', $op)
            ->set('ruleValue', $value)
            ->call('save');
    }

    public function test_adding_a_rule_stores_it_on_the_selected_row_only(): void
    {
        $this->addRule($this->rulesComponent(), 'gte', '50', 'total')
            ->assertHasNoErrors()
            ->assertDispatched('agent-tool-rules-saved');

        $this->assertEquals(
            [self::EXISTING, ['arg' => 'total', 'op' => 'gte', 'value' => 50, 'action' => 'require_approval']],
            $this->stored(),
        );
        $this->assertSame(50, $this->stored()[1]['value']);
        $row = $this->row($this->payTool);
        $this->assertSame('auto', $row->approval_mode);
        $this->assertSame(45, (int) $row->approval_timeout_minutes);
        $this->assertSame('skip', $row->approval_timeout_action);
        $this->assertSame(0, (int) $row->priority);
        $this->assertNull($this->stored($this->readTool));
    }

    public function test_decimal_and_domain_list_values_are_converted(): void
    {
        $component = $this->rulesComponent();
        $this->addRule($component, 'lt', '2.5')->assertHasNoErrors();
        $this->addRule($component, 'domain_not_in', "example.com, example.org\nexample.net")->assertHasNoErrors();

        $this->assertSame(2.5, $this->stored()[1]['value']);
        $this->assertSame(['example.com', 'example.org', 'example.net'], $this->stored()[2]['value']);
    }

    public function test_editing_keeps_the_raw_value_when_operator_and_value_are_unchanged(): void
    {
        $this->store([['arg' => 'amount', 'op' => 'gt', 'value' => '1000', 'action' => 'block']]);

        $this->rulesComponent()
            ->call('startEdit', 0)
            ->assertSet('ruleValue', '1000')
            ->assertSet('ruleAction', 'block')
            ->set('ruleReason', 'Too large')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('1000', $this->stored()[0]['value']);
        $this->assertSame('Too large', $this->stored()[0]['reason']);
    }

    public function test_rules_can_be_moved_and_removed(): void
    {
        $second = ['arg' => 'to', 'op' => 'eq', 'value' => 'x', 'action' => 'block'];
        $this->store([self::EXISTING, $second]);

        $component = $this->rulesComponent()->call('moveDown', 0);
        $this->assertSame(['to', 'amount'], array_column($this->stored(), 'arg'));

        $component->call('moveUp', 1);
        $this->assertSame(['amount', 'to'], array_column($this->stored(), 'arg'));

        $component->call('removeRule', 0);
        $this->assertSame(['to'], array_column($this->stored(), 'arg'));

        $component->call('removeRule', 0);
        $this->assertNull($this->stored());
    }

    public function test_invalid_input_gives_a_field_error_and_writes_nothing(): void
    {
        $cases = [
            ['op' => 'between', 'value' => '1', 'error' => 'ruleOp'],
            ['op' => 'eq', 'value' => '1', 'arg' => '', 'error' => 'ruleArg'],
            ['op' => 'matches', 'value' => '/(/', 'error' => 'ruleValue'],
            ['op' => 'gt', 'value' => 'many', 'error' => 'ruleValue'],
            ['op' => 'contains', 'value' => '', 'error' => 'ruleValue'],
            ['op' => 'domain_not_in', 'value' => " ,\n ", 'error' => 'ruleValue'],
        ];

        foreach ($cases as $case) {
            $this->addRule($this->rulesComponent(), $case['op'], $case['value'], $case['arg'] ?? 'to')
                ->assertHasErrors($case['error']);
        }

        $this->rulesComponent()->call('startAdd')
            ->set('ruleArg', 'to')
            ->set('ruleValue', 'x')
            ->set('ruleReason', str_repeat('a', 301))
            ->call('save')
            ->assertHasErrors('ruleReason');

        $this->assertEquals([self::EXISTING], $this->stored());
    }

    public function test_a_twenty_first_rule_is_refused(): void
    {
        $this->store(array_fill(0, 20, self::EXISTING));

        $this->addRule($this->rulesComponent(), 'eq', 'x')->assertHasErrors('ruleForm');

        $this->assertCount(20, $this->stored());
    }

    public function test_writes_are_refused_after_the_stored_rules_changed(): void
    {
        $changed = [['arg' => 'other', 'op' => 'eq', 'value' => 'y', 'action' => 'block']];

        foreach ([['save'], ['moveDown', 0], ['removeRule', 0]] as $action) {
            $this->store([self::EXISTING, self::EXISTING]);
            $component = $this->rulesComponent()->call('startAdd')->set('ruleArg', 'to')->set('ruleValue', 'x');
            $this->store($changed);

            $component->call(...$action)
                ->assertHasErrors('ruleConflict')
                ->assertSee('The rules changed since you opened them. Review them and try again.')
                ->assertSet('savedRules', $changed);

            $this->assertEquals($changed, $this->stored());
        }
    }

    public function test_viewer_sees_rules_without_controls_and_cannot_act(): void
    {
        [$viewer] = $this->makeTeamUser('viewer', $this->team);
        $this->actingAs($viewer);

        $this->rulesComponent()
            ->assertSee('amount')
            ->assertDontSee('Add rule')
            ->assertDontSee('Test arguments')
            ->assertDontSeeHtml('aria-label="Remove rule 1"');

        foreach ($this->actions() as $action) {
            $this->rulesComponent()->call(...$action)->assertForbidden();
        }

        $this->assertEquals([self::EXISTING], $this->stored());
    }

    public function test_user_of_another_team_is_forbidden(): void
    {
        [$other] = $this->makeTeamUser('owner');

        foreach ($this->actions() as $action) {
            $this->actingAs($this->owner);
            $component = $this->rulesComponent();
            $this->actingAs($other);

            $component->call(...$action)->assertForbidden();
        }

        $this->assertEquals([self::EXISTING], $this->stored());
    }

    /**
     * @return list<array<int, mixed>>
     */
    private function actions(): array
    {
        return [
            ['startAdd'], ['startEdit', 0], ['cancel'], ['save'], ['moveUp', 0],
            ['moveDown', 0], ['removeRule', 0], ['testRules'],
        ];
    }

    public function test_a_tool_that_is_not_attached_cannot_be_edited(): void
    {
        $unattached = Tool::factory()->create(['team_id' => $this->team->id]);

        foreach ([$unattached->id, 'not-a-uuid'] as $toolId) {
            Livewire::test(AgentToolApprovalRules::class, ['agent' => $this->agent])
                ->set('selectedToolId', $toolId)
                ->call('startAdd')
                ->set('ruleArg', 'to')
                ->set('ruleValue', 'x')
                ->call('save')
                ->assertHasErrors('selectedToolId');
        }

        $this->assertSame(2, DB::table('agent_tool')->where('agent_id', $this->agent->id)->count());
        $this->assertEquals([self::EXISTING], $this->stored());
    }

    public function test_test_box_shows_the_matching_rule_for_each_action(): void
    {
        $outcomes = [
            'block' => 'Rule 1 would block the call.',
            'require_approval' => 'Rule 1 would hold the call for approval.',
            'require_justification' => 'Rule 1 would let the call run only with a written justification.',
        ];

        foreach ($outcomes as $action => $text) {
            $this->store([['arg' => 'amount', 'op' => 'gt', 'value' => 10, 'action' => $action]]);

            $this->rulesComponent()
                ->set('testInput', '{"amount": 20}')
                ->call('testRules')
                ->assertHasNoErrors()
                ->assertSee($text);
        }
    }

    public function test_test_box_does_not_let_log_only_hide_an_enforcing_rule(): void
    {
        $this->store([
            ['arg' => 'amount', 'op' => 'gt', 'value' => 1, 'action' => 'log_only'],
            ['arg' => 'amount', 'op' => 'gt', 'value' => 10, 'action' => 'block'],
        ]);

        $this->rulesComponent()
            ->set('testInput', '{"amount": 20}')
            ->call('testRules')
            ->assertSee('Log only: rule 1 would record a match.')
            ->assertSee('Rule 2 would block the call.')
            ->set('testInput', '{"amount": 0}')
            ->call('testRules')
            ->assertSee('No rule would stop this call. It would run.');
    }

    public function test_test_box_refuses_input_that_is_not_a_small_json_object(): void
    {
        foreach (['{oops', '[1, 2]', '"text"', '{"a": "'.str_repeat('x', 10000).'"}'] as $input) {
            $this->rulesComponent()
                ->set('testInput', $input)
                ->call('testRules')
                ->assertHasErrors('testInput');
        }
    }

    public function test_test_box_says_the_mode_decides_for_ask_and_deny(): void
    {
        foreach (['ask', 'deny'] as $mode) {
            $this->agent->tools()->updateExistingPivot($this->payTool->id, ['approval_mode' => $mode]);

            $this->rulesComponent()
                ->set('testInput', '{"amount": 1}')
                ->call('testRules')
                ->assertSee("The tool's mode decides the outcome, not the rules.", false)
                ->assertDontSee('It would run.');
        }
    }

    public function test_notices_appear_only_when_rules_have_no_effect(): void
    {
        $provider = 'These rules are not enforced there.';
        $this->rulesComponent()->assertDontSee($provider)->assertDontSee('have no effect');

        foreach (['ask' => 'already needs approval', 'deny' => 'never gets this tool'] as $mode => $text) {
            $this->agent->tools()->updateExistingPivot($this->payTool->id, ['approval_mode' => $mode]);
            $this->rulesComponent()->assertSee($text);
        }

        foreach (['claude-code' => 'sonnet', 'bridge_agent' => 'some-model'] as $name => $model) {
            $this->agent->update(['provider' => $name, 'model' => $model]);
            $this->rulesComponent()->assertSee($provider);
        }
    }

    private function connectBridge(): void
    {
        BridgeConnection::create([
            'team_id' => $this->team->id,
            'session_id' => 'relay-rules',
            'priority' => 1,
            'status' => BridgeConnectionStatus::Connected,
            'endpoints' => ['agents' => [['key' => 'codex', 'name' => 'Codex', 'found' => true]], 'llm_endpoints' => []],
            'connected_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    private function assertRulesShownAsNotEnforced(): void
    {
        $this->rulesComponent()
            ->assertSee('These rules are not enforced there.')
            ->set('testInput', '{"amount": 2000}')
            ->call('testRules')
            ->assertSee('Rule 1 (require_approval) matches.')
            ->assertSee('The rules have no effect on this agent', false)
            ->assertDontSee('would hold the call')
            ->set('testInput', '{"amount": 1}')
            ->call('testRules')
            ->assertSee('No enforcing rule matched.')
            ->assertDontSee('It would run.');
    }

    public function test_notice_appears_when_data_classification_moves_the_run_to_a_bridge(): void
    {
        config(['services.platform_api_keys.anthropic' => 'test-key']);
        $this->connectBridge();
        $this->rulesComponent()->assertDontSee('These rules are not enforced there.');

        foreach (['confidential', 'restricted'] as $classification) {
            $this->agent->forceFill(['data_classification' => $classification])->save();
            $this->assertRulesShownAsNotEnforced();
        }
    }

    public function test_notice_appears_when_a_missing_cloud_key_moves_the_run_to_a_bridge(): void
    {
        $this->connectBridge();

        $this->assertRulesShownAsNotEnforced();
    }

    public function test_notice_appears_when_a_missing_cloud_key_moves_the_run_to_a_local_cli(): void
    {
        config(['local_agents.enabled' => true]);
        $this->partialMock(LocalAgentDiscovery::class)
            ->shouldReceive('detect')
            ->andReturn(['codex' => ['name' => 'Codex']]);

        $this->assertRulesShownAsNotEnforced();
    }

    public function test_notice_appears_when_the_run_would_be_refused(): void
    {
        $refusals = [
            new ModelNotAllowedException('anthropic', 'claude-sonnet-4-5', $this->team->id),
            new DataClassificationException($this->agent->id, 'restricted'),
        ];

        foreach ($refusals as $refusal) {
            $this->mock(ProviderResolver::class)->shouldReceive('resolve')->andThrow($refusal);

            $this->rulesComponent()
                ->assertSee('This agent cannot run with its current model or data classification settings')
                ->assertDontSee('These rules are not enforced there.');
        }
    }

    public function test_tools_tab_contains_the_component(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->set('activeTab', 'tools')
            ->assertSeeHtml('wire:name="agents.agent-tool-approval-rules"');
    }

    public function test_page_changes_tell_the_component_to_reload(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('updateToolApproval', $this->payTool->id, 'ask')
            ->assertDispatched('agent-tool-settings-changed')
            ->set('toolApprovalYamlImport', "apiVersion: fleetq.io/v1\nkind: AgentToolApprovals\ntools:\n  - tool: {$this->readTool->slug}\n    mode: ask\n")
            ->call('importToolApprovalsYaml')
            ->assertDispatched('agent-tool-settings-changed');
    }

    public function test_component_reloads_rules_written_by_the_mcp_tool(): void
    {
        $component = $this->rulesComponent()->call('startEdit', 0);

        app()->instance('mcp.team_id', $this->team->id);
        app(AgentToolApprovalConfigureTool::class)->handle(new Request([
            'agent_id' => $this->agent->id,
            'tool_id' => $this->payTool->id,
            'approval_conditions' => [['arg' => 'path', 'op' => 'contains', 'value' => 'secrets']],
        ]));

        $component->dispatch('agent-tool-settings-changed')
            ->assertSet('formOpen', false)
            ->assertSet('savedRules.0.arg', 'path');
    }
}
