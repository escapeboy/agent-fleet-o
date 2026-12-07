<?php

namespace Tests\Feature\Livewire\Agents;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AgentDetailMcpEndpointTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Endpoint Page Team',
            'slug' => 'endpoint-page-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    private function agent(array $attributes = []): Agent
    {
        return Agent::factory()->create(array_merge([
            'team_id' => $this->team->id,
            'name' => 'Sales Bot',
            'slug' => 'sales-bot',
        ], $attributes));
    }

    public function test_toggle_turns_the_endpoint_on_and_off(): void
    {
        $agent = $this->agent();
        $this->assertFalse((bool) $agent->fresh()->mcp_endpoint_enabled);

        $component = Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->call('toggleMcpEndpoint');
        $this->assertTrue($agent->fresh()->mcp_endpoint_enabled);

        $component->call('toggleMcpEndpoint');
        $this->assertFalse($agent->fresh()->mcp_endpoint_enabled);
    }

    public function test_enabled_endpoint_shows_url_and_tool_name_on_chat_protocol_tab(): void
    {
        $agent = $this->agent(['mcp_endpoint_enabled' => true]);

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->set('activeTab', 'chat_protocol')
            ->assertSee('MCP endpoint')
            ->assertSee('/mcp/agents/'.$agent->id)
            ->assertSee('run_sales_bot');
    }

    public function test_disabled_endpoint_hides_url(): void
    {
        $agent = $this->agent(['mcp_endpoint_enabled' => false]);

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->set('activeTab', 'chat_protocol')
            ->assertSee('MCP endpoint')
            ->assertDontSee('/mcp/agents/'.$agent->id);
    }

    public function test_user_from_another_team_cannot_open_the_agent_page(): void
    {
        $agent = $this->agent(['mcp_endpoint_enabled' => true]);

        $stranger = User::factory()->create(['email_verified_at' => now()]);
        $otherTeam = Team::create([
            'name' => 'Stranger Team',
            'slug' => 'stranger-'.uniqid(),
            'owner_id' => $stranger->id,
            'settings' => [],
        ]);
        $stranger->update(['current_team_id' => $otherTeam->id]);
        $otherTeam->users()->attach($stranger, ['role' => 'owner']);

        $this->actingAs($stranger->fresh())
            ->get(route('agents.show', $agent->id))
            ->assertNotFound();
    }
}
