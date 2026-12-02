<?php

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Agent\AgentCreateTool;
use App\Mcp\Tools\Agent\AgentListTool;
use App\Mcp\Tools\Agent\AgentUpdateTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Request;
use Tests\TestCase;

class AgentOwnerToolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $user;

    private User $member;

    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->member = User::factory()->create();
        $this->outsider = User::factory()->create();

        $this->team = Team::create([
            'name' => 'Owner Tool Team',
            'slug' => 'owner-tool-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->user->id, ['role' => 'owner']);
        $this->team->users()->attach($this->member->id, ['role' => 'member']);

        $otherTeam = Team::create([
            'name' => 'Other Tool Team',
            'slug' => 'other-tool-team',
            'owner_id' => $this->outsider->id,
            'settings' => [],
        ]);
        $otherTeam->users()->attach($this->outsider->id, ['role' => 'owner']);

        $this->user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->user);
        app()->instance('mcp.team_id', $this->team->id);
    }

    public function test_update_sets_and_clears_owner(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id]);

        $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'owner_user_id' => $this->member->id]));
        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertSame($this->member->id, $agent->fresh()->owner_user_id);
        $payload = json_decode((string) $response->content(), true);
        $this->assertContains('owner_user_id', $payload['updated_fields']);

        $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'owner_user_id' => '']));
        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertNull($agent->fresh()->owner_user_id);
    }

    public function test_update_rejects_non_member_owner(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id, 'owner_user_id' => $this->member->id]);

        $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'owner_user_id' => $this->outsider->id]));

        $this->assertTrue($response->isError());
        $this->assertSame($this->member->id, $agent->fresh()->owner_user_id);
    }

    public function test_update_rejects_owner_change_on_personal_agent(): void
    {
        $agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'scope' => 'personal',
            'owner_user_id' => $this->user->id,
        ]);

        $response = app(AgentUpdateTool::class)->handle(new Request(['agent_id' => $agent->id, 'owner_user_id' => $this->member->id]));

        $this->assertTrue($response->isError());
        $this->assertSame($this->user->id, $agent->fresh()->owner_user_id);
    }

    public function test_create_sets_owner_and_rejects_non_member(): void
    {
        $response = app(AgentCreateTool::class)->handle(new Request([
            'name' => 'Owned via MCP',
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'owner_user_id' => $this->member->id,
        ]));
        $this->assertFalse($response->isError(), (string) $response->content());
        $payload = json_decode((string) $response->content(), true);
        $agent = Agent::withoutGlobalScopes()->find($payload['agent_id']);
        $this->assertSame($this->member->id, $agent->owner_user_id);
        $this->assertSame($this->member->id, $payload['owner_user_id']);

        $countBefore = Agent::withoutGlobalScopes()->where('team_id', $this->team->id)->count();
        $response = app(AgentCreateTool::class)->handle(new Request([
            'name' => 'Outsider via MCP',
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'owner_user_id' => $this->outsider->id,
        ]));
        $this->assertTrue($response->isError());
        $this->assertSame($countBefore, Agent::withoutGlobalScopes()->where('team_id', $this->team->id)->count());
    }

    public function test_list_filters_by_owner_user_id(): void
    {
        $mine = Agent::factory()->create(['team_id' => $this->team->id, 'name' => 'A agent', 'owner_user_id' => $this->user->id]);
        Agent::factory()->create(['team_id' => $this->team->id, 'name' => 'B agent', 'owner_user_id' => $this->member->id]);
        Agent::factory()->create(['team_id' => $this->team->id, 'name' => 'C agent', 'owner_user_id' => null]);

        $response = app(AgentListTool::class)->handle(new Request(['owner_user_id' => $this->user->id]));
        $this->assertFalse($response->isError(), (string) $response->content());
        $payload = json_decode((string) $response->content(), true);

        $this->assertSame(1, $payload['count']);
        $this->assertSame([$mine->id], array_column($payload['agents'], 'id'));
    }

    public function test_list_rejects_non_uuid_owner_user_id(): void
    {
        Agent::factory()->create(['team_id' => $this->team->id, 'owner_user_id' => $this->user->id]);

        $response = app(AgentListTool::class)->handle(new Request(['owner_user_id' => 'abc']));

        $this->assertTrue($response->isError());
    }
}
