<?php

namespace Tests\Unit\Domain\Agent;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Support\AgentToolApprovalYamlSerializer;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class AgentToolApprovalYamlSerializerTest extends TestCase
{
    use RefreshDatabase;

    private function serializer(): AgentToolApprovalYamlSerializer
    {
        return new AgentToolApprovalYamlSerializer;
    }

    private function makeAgent(): Agent
    {
        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'Serializer Team',
            'slug' => 'serializer-'.bin2hex(random_bytes(3)),
            'owner_id' => $user->id,
            'settings' => [],
        ]);

        return Agent::factory()->create(['team_id' => $team->id, 'name' => 'Payments Bot']);
    }

    private function assertParseFails(string $yaml, string $fragment): void
    {
        $this->assertParseFailsMatching($yaml, '/'.preg_quote($fragment, '/').'/');
    }

    private function assertParseFailsMatching(string $yaml, string $pattern): void
    {
        try {
            $this->serializer()->parse($yaml);
            $this->fail('Expected a ValidationException for: '.$yaml);
        } catch (ValidationException $e) {
            $message = (string) ($e->errors()['toolApprovalYamlImport'][0] ?? '');
            $this->assertMatchesRegularExpression($pattern, $message);
        }
    }

    private function doc(string $tools): string
    {
        return "apiVersion: fleetq.io/v1\nkind: AgentToolApprovals\nmetadata:\n  agent: X\ntools:\n".$tools;
    }

    public function test_serialize_emits_one_entry_per_attached_tool_sorted_by_slug_with_defaults(): void
    {
        $agent = $this->makeAgent();
        $pay = Tool::factory()->create(['team_id' => $agent->team_id, 'slug' => 'send-payment']);
        $read = Tool::factory()->create(['team_id' => $agent->team_id, 'slug' => 'read-file']);
        $rules = [['arg' => 'amount', 'op' => 'gt', 'value' => 1000, 'action' => 'require_approval', 'reason' => 'Large payment']];
        $agent->tools()->attach($pay->id, [
            'priority' => 0,
            'approval_mode' => 'ask',
            'approval_timeout_minutes' => 15,
            'approval_timeout_action' => 'skip',
            'approval_conditions' => $rules,
        ]);
        $agent->tools()->attach($read->id, ['priority' => 1]);

        $doc = Yaml::parse($this->serializer()->serialize($agent->fresh()));

        $this->assertSame('fleetq.io/v1', $doc['apiVersion']);
        $this->assertSame('AgentToolApprovals', $doc['kind']);
        $this->assertSame('Payments Bot', $doc['metadata']['agent']);
        $this->assertSame([
            ['tool' => 'read-file', 'mode' => 'auto', 'timeout_minutes' => 30, 'timeout_action' => 'deny', 'conditions' => []],
            ['tool' => 'send-payment', 'mode' => 'ask', 'timeout_minutes' => 15, 'timeout_action' => 'skip', 'conditions' => $rules],
        ], $doc['tools']);
        $this->assertStringNotContainsString((string) $pay->id, $this->serializer()->serialize($agent->fresh()));
    }

    public function test_parse_normalizes_rules_and_maps_empty_conditions_to_null(): void
    {
        $parsed = $this->serializer()->parse($this->doc(
            "  - tool: send-payment\n    mode: ask\n    timeout_minutes: 15\n    timeout_action: skip\n    conditions:\n      - { arg: amount, op: gt, value: 1000, reason: Big }\n"
            ."  - tool: read-file\n    conditions: []\n",
        ));

        $this->assertSame([
            [
                'slug' => 'send-payment',
                'approval_mode' => 'ask',
                'approval_timeout_minutes' => 15,
                'approval_timeout_action' => 'skip',
                'approval_conditions' => [['arg' => 'amount', 'op' => 'gt', 'value' => 1000, 'action' => 'require_approval', 'reason' => 'Big']],
            ],
            [
                'slug' => 'read-file',
                'approval_mode' => 'auto',
                'approval_timeout_minutes' => 30,
                'approval_timeout_action' => 'deny',
                'approval_conditions' => null,
            ],
        ], $parsed);
    }

    public function test_round_trip_of_serialized_document_parses(): void
    {
        $agent = $this->makeAgent();
        $tool = Tool::factory()->create(['team_id' => $agent->team_id, 'slug' => 'mailer']);
        $rules = [['arg' => 'to', 'op' => 'domain_not_in', 'value' => ['example.com'], 'action' => 'block']];
        $agent->tools()->attach($tool->id, ['priority' => 0, 'approval_conditions' => $rules]);

        $parsed = $this->serializer()->parse($this->serializer()->serialize($agent->fresh()));

        $this->assertCount(1, $parsed);
        $this->assertSame('mailer', $parsed[0]['slug']);
        $this->assertSame($rules, $parsed[0]['approval_conditions']);
    }

    public function test_round_trip_works_for_agent_with_255_character_name(): void
    {
        $agent = $this->makeAgent();
        $agent->update(['name' => str_repeat('n', 255)]);
        $tool = Tool::factory()->create(['team_id' => $agent->team_id, 'slug' => 'mailer']);
        $agent->tools()->attach($tool->id, ['priority' => 0, 'approval_mode' => 'ask']);

        $parsed = $this->serializer()->parse($this->serializer()->serialize($agent->fresh()));

        $this->assertCount(1, $parsed);
        $this->assertSame('ask', $parsed[0]['approval_mode']);
        $this->assertParseFails(
            "apiVersion: fleetq.io/v1\nkind: AgentToolApprovals\nmetadata:\n  agent: ".str_repeat('n', 256)."\ntools: []\n",
            'metadata.agent',
        );
    }

    public function test_parse_rejects_wrong_kind_unknown_keys_and_bad_values(): void
    {
        $this->assertParseFails("apiVersion: fleetq.io/v1\nkind: AgentPolicy\ntools: []\n", 'kind must be');
        $this->assertParseFails("apiVersion: fleetq.io/v1\nkind: AgentToolApprovals\ntools: []\nextra: 1\n", 'Unknown key extra');
        $this->assertParseFails($this->doc("  - tool: a\n    tool_id: 5\n"), 'Unknown key tools[0].tool_id');
        $this->assertParseFails($this->doc("  - tool: a\n    conditions:\n      - { arg: x, op: gt, value: 1, bypass: true }\n"), 'Unknown key tools[0].conditions[0].bypass');
        $this->assertParseFails($this->doc("  - tool: a\n    mode: yolo\n"), 'tools[0].mode');
        $this->assertParseFails($this->doc("  - tool: a\n    timeout_minutes: '20'\n"), 'tools[0].timeout_minutes');
        $this->assertParseFails($this->doc("  - tool: a\n    timeout_minutes: 5000\n"), 'tools[0].timeout_minutes');
        $this->assertParseFails($this->doc("  - tool: a\n    conditions:\n      - { arg: x, op: approx, value: 1 }\n"), 'tools[0].conditions[0].op');
        $this->assertParseFails($this->doc("  - tool: a\n    conditions:\n      - { arg: x, op: gt }\n"), 'tools[0].conditions[0].value');
        $this->assertParseFails($this->doc("  - tool: a\n    conditions:\n      - { arg: x, op: matches, value: '/[unclosed/' }\n"), 'not a valid regex');
        $this->assertParseFails($this->doc("  - tool: a\n  - tool: a\n"), 'more than once');
        $this->assertParseFails("tools: [\n", 'Invalid YAML');
        $this->assertParseFails(str_repeat('#', AgentToolApprovalYamlSerializer::MAX_BYTES + 1), 'too large');
    }

    public function test_parse_accepts_log_only_action_and_round_trips(): void
    {
        $parsed = $this->serializer()->parse($this->doc(
            "  - tool: mailer\n    conditions:\n      - { arg: to, op: domain_not_in, value: [example.com], action: log_only, reason: Trial }\n",
        ));

        $this->assertSame('log_only', $parsed[0]['approval_conditions'][0]['action']);

        $agent = $this->makeAgent();
        $tool = Tool::factory()->create(['team_id' => $agent->team_id, 'slug' => 'mailer']);
        $agent->tools()->attach($tool->id, ['priority' => 0, 'approval_conditions' => $parsed[0]['approval_conditions']]);

        $again = $this->serializer()->parse($this->serializer()->serialize($agent->fresh()));

        $this->assertSame($parsed[0]['approval_conditions'], $again[0]['approval_conditions']);
        $this->assertParseFails($this->doc("  - tool: a\n    conditions:\n      - { arg: x, op: gt, value: 1, action: allow }\n"), 'tools[0].conditions[0].action');
    }

    public function test_parse_rejects_more_than_twenty_rules(): void
    {
        $rules = str_repeat("      - { arg: x, op: gt, value: 1 }\n", 21);

        $this->assertParseFails($this->doc("  - tool: a\n    conditions:\n".$rules), 'tools[0].conditions');
    }

    public function test_parse_rejects_alias_expansion_bomb_before_validating(): void
    {
        // Nine levels of ten aliases each: a few hundred bytes that expand to 10^9 values.
        $levels = "          l0: &l0 [x, x, x, x, x, x, x, x, x, x]\n";
        foreach (range(1, 8) as $level) {
            $ref = '*l'.($level - 1);
            $levels .= "          l{$level}: &l{$level} [".implode(', ', array_fill(0, 10, $ref))."]\n";
        }

        $this->assertParseFailsMatching(
            $this->doc("  - tool: a\n    conditions:\n      - arg: x\n        op: eq\n        value:\n".$levels),
            // Newer symfony/yaml refuses the document itself, before our own node budget.
            '/too many values|nodes expanded by collection aliases/',
        );
    }
}
