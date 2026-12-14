<?php

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Models\Tool;
use App\Mcp\Tools\Agent\AgentToolApprovalConfigureTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Tests\TestCase;

class AgentToolApprovalConfigureToolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    private Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Approval Rules Team',
            'slug' => 'approval-rules-team',
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
        app()->instance('mcp.team_id', $this->team->id);

        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->tool = Tool::factory()->create(['team_id' => $this->team->id]);
        $this->agent->tools()->attach($this->tool->id, ['priority' => 0, 'approval_mode' => 'auto']);
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function configure(array $args): Response
    {
        return app(AgentToolApprovalConfigureTool::class)->handle(new Request(array_merge([
            'agent_id' => $this->agent->id,
            'tool_id' => $this->tool->id,
        ], $args)));
    }

    private function storedConditions(): mixed
    {
        $raw = DB::table('agent_tool')
            ->where('agent_id', $this->agent->id)
            ->where('tool_id', $this->tool->id)
            ->value('approval_conditions');

        return $raw === null ? null : json_decode((string) $raw, true);
    }

    public function test_sets_conditions_on_the_pivot_and_returns_them(): void
    {
        $rules = [
            ['arg' => 'amount', 'op' => 'gt', 'value' => 1000, 'reason' => 'Large payment'],
            ['arg' => 'to', 'op' => 'domain_not_in', 'value' => ['example.com'], 'action' => 'block'],
        ];

        $response = $this->configure(['approval_conditions' => $rules]);

        $this->assertFalse($response->isError(), (string) $response->content());
        $stored = $this->storedConditions();
        $this->assertIsArray($stored);
        $this->assertCount(2, $stored);
        $this->assertSame('require_approval', $stored[0]['action'], 'the default action is stored explicitly');
        $this->assertSame('block', $stored[1]['action']);
        $this->assertSame(['example.com'], $stored[1]['value']);

        $payload = json_decode((string) $response->content(), true);
        $this->assertSame($stored, $payload['approval_conditions']);

        $pivot = $this->agent->fresh()->tools()->first()?->getRelation('pivot');
        $this->assertNotNull($pivot);
        $this->assertSame($stored, $pivot->getAttribute('approval_conditions'));
    }

    public function test_empty_array_clears_conditions(): void
    {
        $this->configure(['approval_conditions' => [['arg' => 'amount', 'op' => 'gt', 'value' => 1]]]);
        $this->assertNotNull($this->storedConditions());

        $response = $this->configure(['approval_conditions' => []]);

        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertNull($this->storedConditions());
        $this->assertNull(json_decode((string) $response->content(), true)['approval_conditions']);
    }

    public function test_invalid_rules_are_rejected_and_nothing_is_stored(): void
    {
        $invalid = [
            [['arg' => 'amount', 'op' => 'between', 'value' => 1]],
            [['op' => 'gt', 'value' => 1]],
            [['arg' => 'amount', 'op' => 'gt', 'value' => 1, 'action' => 'allow']],
            [['arg' => 'cmd', 'op' => 'matches', 'value' => '/[unterminated']],
        ];

        foreach ($invalid as $rules) {
            $rejected = false;
            try {
                $rejected = $this->configure(['approval_conditions' => $rules])->isError();
            } catch (ValidationException) {
                $rejected = true;
            }

            $this->assertTrue($rejected, 'rejected: '.json_encode($rules));
            $this->assertNull($this->storedConditions());
        }
    }

    public function test_accepts_require_justification_action(): void
    {
        $rules = [
            ['arg' => 'amount', 'op' => 'gt', 'value' => 500, 'action' => 'require_justification', 'reason' => 'Explain large refunds'],
        ];

        $response = $this->configure(['approval_conditions' => $rules]);

        $this->assertFalse($response->isError(), (string) $response->content());
        $stored = $this->storedConditions();
        $this->assertIsArray($stored);
        $this->assertSame('require_justification', $stored[0]['action']);
        $this->assertSame($stored, json_decode((string) $response->content(), true)['approval_conditions']);

        $rejected = false;
        try {
            $rejected = $this->configure(['approval_conditions' => [
                ['arg' => 'amount', 'op' => 'gt', 'value' => 1, 'action' => 'allow'],
            ]])->isError();
        } catch (ValidationException) {
            $rejected = true;
        }
        $this->assertTrue($rejected, 'an unknown action is still rejected');
        $this->assertSame('require_justification', $this->storedConditions()[0]['action']);
    }

    public function test_accepts_log_only_action(): void
    {
        $rules = [
            ['arg' => 'amount', 'op' => 'gt', 'value' => 500, 'action' => 'log_only', 'reason' => 'Trial rule'],
        ];

        $response = $this->configure(['approval_conditions' => $rules]);

        $this->assertFalse($response->isError(), (string) $response->content());
        $stored = $this->storedConditions();
        $this->assertIsArray($stored);
        $this->assertSame('log_only', $stored[0]['action']);
        $this->assertSame($stored, json_decode((string) $response->content(), true)['approval_conditions']);

        $rejected = false;
        try {
            $rejected = $this->configure(['approval_conditions' => [
                ['arg' => 'amount', 'op' => 'gt', 'value' => 1, 'action' => 'allow'],
            ]])->isError();
        } catch (ValidationException) {
            $rejected = true;
        }
        $this->assertTrue($rejected, 'allow is still rejected');
        $this->assertSame('log_only', $this->storedConditions()[0]['action']);
    }
}
