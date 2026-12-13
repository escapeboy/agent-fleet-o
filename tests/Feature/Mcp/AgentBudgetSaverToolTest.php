<?php

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Agent\AgentGetTool;
use App\Mcp\Tools\Agent\AgentUpdateTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Tests\TestCase;

class AgentBudgetSaverToolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Budget Saver Tool Team',
            'slug' => 'budget-saver-tool-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
        app()->instance('mcp.team_id', $this->team->id);
    }

    public function test_update_sets_and_clears_saver_fields(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id]);

        $response = app(AgentUpdateTool::class)->handle(new Request([
            'agent_id' => $agent->id,
            'budget_saver_provider' => 'anthropic',
            'budget_saver_model' => 'claude-haiku-4-5',
            'budget_saver_threshold_pct' => 60,
        ]));
        $this->assertFalse($response->isError(), (string) $response->content());
        $fresh = $agent->fresh();
        $this->assertSame('anthropic', $fresh->budget_saver_provider);
        $this->assertSame('claude-haiku-4-5', $fresh->budget_saver_model);
        $this->assertSame(60, $fresh->budget_saver_threshold_pct);

        $response = app(AgentUpdateTool::class)->handle(new Request([
            'agent_id' => $agent->id,
            'budget_saver_provider' => '',
            'budget_saver_model' => '',
        ]));
        $this->assertFalse($response->isError(), (string) $response->content());
        $fresh = $agent->fresh();
        $this->assertNull($fresh->budget_saver_provider);
        $this->assertNull($fresh->budget_saver_model);
    }

    public function test_update_rejects_threshold_out_of_range(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id]);

        foreach ([0, 101] as $pct) {
            $this->assertTrue($this->isRejected([
                'agent_id' => $agent->id,
                'budget_saver_threshold_pct' => $pct,
            ]), "threshold {$pct} should be rejected");
        }

        $this->assertNull($agent->fresh()->budget_saver_threshold_pct);
    }

    public function test_update_rejects_provider_without_model(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id]);

        $this->assertTrue($this->isRejected([
            'agent_id' => $agent->id,
            'budget_saver_provider' => 'anthropic',
        ]));

        $this->assertNull($agent->fresh()->budget_saver_provider);
    }

    public function test_get_returns_saver_fields_and_active_flag(): void
    {
        $agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'budget_cap_credits' => 100,
            'budget_spent_credits' => 90,
            'budget_period' => null,
            'budget_saver_provider' => 'anthropic',
            'budget_saver_model' => 'claude-haiku-4-5',
        ]);

        $payload = $this->getAgent($agent);
        $this->assertSame('anthropic', $payload['budget_saver_provider']);
        $this->assertSame('claude-haiku-4-5', $payload['budget_saver_model']);
        $this->assertSame(80, $payload['budget_saver_threshold_pct']);
        $this->assertTrue($payload['budget_saver_active']);

        $agent->update(['budget_saver_threshold_pct' => 95]);
        $payload = $this->getAgent($agent);
        $this->assertSame(95, $payload['budget_saver_threshold_pct']);
        $this->assertFalse($payload['budget_saver_active']);
    }

    private function isRejected(array $arguments): bool
    {
        try {
            return app(AgentUpdateTool::class)->handle(new Request($arguments))->isError();
        } catch (ValidationException) {
            return true;
        }
    }

    private function getAgent(Agent $agent): array
    {
        $response = app(AgentGetTool::class)->handle(new Request(['agent_id' => $agent->id]));
        $this->assertFalse($response->isError(), (string) $response->content());

        return json_decode((string) $response->content(), true);
    }
}
