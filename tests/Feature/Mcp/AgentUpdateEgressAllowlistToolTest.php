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

class AgentUpdateEgressAllowlistToolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Egress Team',
            'slug' => 'egress-team',
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
        app()->instance('mcp.team_id', $this->team->id);
    }

    private function makeAgent(): Agent
    {
        return Agent::factory()->create([
            'team_id' => $this->team->id,
            'config' => ['reasoning_effort' => 'high'],
        ]);
    }

    public function test_update_stores_normalised_list_without_touching_other_keys(): void
    {
        $agent = $this->makeAgent();

        $response = app(AgentUpdateTool::class)->handle(new Request([
            'agent_id' => $agent->id,
            'egress_allowlist' => [' API.Example.com ', '*.corp.io'],
        ]));

        $this->assertFalse($response->isError());
        $this->assertSame([
            'reasoning_effort' => 'high',
            'egress_allowlist' => ['api.example.com', '*.corp.io'],
        ], $agent->fresh()->config);
    }

    public function test_empty_list_is_stored_and_null_clears_it(): void
    {
        $agent = $this->makeAgent();

        app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'egress_allowlist' => []]));
        $this->assertSame(['reasoning_effort' => 'high', 'egress_allowlist' => []], $agent->fresh()->config);

        $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'egress_allowlist' => null]));
        $this->assertFalse($response->isError());
        $this->assertSame(['reasoning_effort' => 'high'], $agent->fresh()->config);
    }

    public function test_invalid_entry_is_rejected_and_nothing_is_stored(): void
    {
        $agent = $this->makeAgent();

        $response = app(AgentUpdateTool::class)->handle(new Request([
            'agent_id' => $agent->id,
            'egress_allowlist' => ['https://api.example.com/x'],
        ]));

        $this->assertTrue($response->isError());
        $this->assertSame(['reasoning_effort' => 'high'], $agent->fresh()->config);
    }

    public function test_more_than_100_entries_fail_validation(): void
    {
        $agent = $this->makeAgent();

        $this->expectException(ValidationException::class);
        app(AgentUpdateTool::class)->handle(new Request([
            'agent_id' => $agent->id,
            'egress_allowlist' => array_map(fn ($i) => "h{$i}.example.com", range(1, 101)),
        ]));
    }
}
