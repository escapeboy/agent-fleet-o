<?php

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Agent\AgentUpdateTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Tests\TestCase;

class AgentUpdateToolJudgeToolTest extends TestCase
{
    use RefreshDatabase;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'Judge Team',
            'slug' => 'judge-team',
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $team->id]);
        $this->actingAs($user);
        app()->instance('mcp.team_id', $team->id);
        $this->agent = Agent::factory()->create([
            'team_id' => $team->id,
            'config' => ['reasoning_effort' => 'high'],
        ]);
    }

    private function update(string $value): void
    {
        $response = app(AgentUpdateTool::class)->handle(new Request([
            'agent_id' => $this->agent->id,
            'tool_judge' => $value,
        ]));

        $this->assertFalse($response->isError());
    }

    public function test_approval_and_block_are_stored_and_off_removes_the_key(): void
    {
        foreach (['approval', 'block'] as $mode) {
            $this->update($mode);
            $this->assertSame(['reasoning_effort' => 'high', 'tool_judge' => $mode], $this->agent->fresh()->config);
        }

        $this->update('off');
        $this->assertSame(['reasoning_effort' => 'high'], $this->agent->fresh()->config);
    }

    public function test_invalid_value_is_rejected_and_nothing_is_stored(): void
    {
        try {
            $this->update('always');
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('tool_judge', $e->errors());
        }

        $this->assertSame(['reasoning_effort' => 'high'], $this->agent->fresh()->config);
    }
}
