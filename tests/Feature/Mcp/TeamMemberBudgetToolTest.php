<?php

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Shared\TeamMemberBudgetTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Tests\TestCase;

class TeamMemberBudgetToolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    private User $member;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        $this->viewer = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Member Budget Tool Team',
            'slug' => 'member-budget-tool-'.uniqid(),
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
        $this->team->users()->attach($this->member->id, ['role' => 'member']);
        $this->team->users()->attach($this->viewer->id, ['role' => 'viewer']);
        foreach ([$this->owner, $this->member, $this->viewer] as $user) {
            $user->update(['current_team_id' => $this->team->id]);
        }
        app()->instance('mcp.team_id', $this->team->id);
    }

    public function test_owner_sets_reads_and_clears_member_cap(): void
    {
        $this->actingAs($this->owner);
        $agent = Agent::factory()->create(['team_id' => $this->team->id]);
        AgentExecution::withoutGlobalScopes()->create([
            'agent_id' => $agent->id,
            'team_id' => $this->team->id,
            'status' => 'completed',
            'input' => [],
            'cost_credits' => 30,
            'triggered_by_user_id' => $this->member->id,
        ]);

        $payload = $this->callBudgetTool(['user_id' => $this->member->id, 'monthly_budget_cap_credits' => 100]);
        $this->assertSame(100, $this->capColumn());
        $this->assertSame(100, $payload['monthly_budget_cap_credits']);
        $this->assertSame(30, $payload['spent_this_month']);
        $this->assertSame(70, $payload['remaining']);

        $payload = $this->callBudgetTool(['user_id' => $this->member->id]);
        $this->assertSame(100, $payload['monthly_budget_cap_credits']);
        $this->assertSame(30, $payload['spent_this_month']);

        $payload = $this->callBudgetTool(['user_id' => $this->member->id, 'monthly_budget_cap_credits' => 0]);
        $this->assertNull($this->capColumn());
        $this->assertNull($payload['monthly_budget_cap_credits']);
        $this->assertNull($payload['remaining']);

        $this->callBudgetTool(['user_id' => $this->member->id, 'monthly_budget_cap_credits' => 50]);
        $this->callBudgetTool(['user_id' => $this->member->id, 'monthly_budget_cap_credits' => null]);
        $this->assertNull($this->capColumn());
    }

    public function test_read_includes_pct_used_and_threshold(): void
    {
        $this->actingAs($this->owner);
        $agent = Agent::factory()->create(['team_id' => $this->team->id]);
        AgentExecution::withoutGlobalScopes()->create([
            'agent_id' => $agent->id,
            'team_id' => $this->team->id,
            'status' => 'completed',
            'input' => [],
            'cost_credits' => 50,
            'triggered_by_user_id' => $this->member->id,
        ]);

        $payload = $this->callBudgetTool(['user_id' => $this->member->id]);
        $this->assertNull($payload['pct_used']);
        $this->assertEquals(80, $payload['alert_threshold_pct']);

        $payload = $this->callBudgetTool(['user_id' => $this->member->id, 'monthly_budget_cap_credits' => 200]);
        $this->assertEquals(25.0, $payload['pct_used']);
        $this->assertEquals(80, $payload['alert_threshold_pct']);
    }

    public function test_member_and_viewer_cannot_set_cap_but_can_read(): void
    {
        foreach ([$this->member, $this->viewer] as $caller) {
            $this->actingAs($caller);
            $response = app(TeamMemberBudgetTool::class)->handle(new Request([
                'user_id' => $this->member->id,
                'monthly_budget_cap_credits' => 1000,
            ]));
            $this->assertTrue($response->isError());
            $this->assertNull($this->capColumn());

            $this->callBudgetTool(['user_id' => $this->member->id]);
        }
    }

    public function test_non_member_target_is_rejected(): void
    {
        $this->actingAs($this->owner);
        $stranger = User::factory()->create();

        $response = app(TeamMemberBudgetTool::class)->handle(new Request([
            'user_id' => $stranger->id,
            'monthly_budget_cap_credits' => 10,
        ]));

        $this->assertTrue($response->isError());
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function callBudgetTool(array $args): array
    {
        $response = app(TeamMemberBudgetTool::class)->handle(new Request($args));
        $this->assertFalse($response->isError(), (string) $response->content());

        return json_decode((string) $response->content(), true);
    }

    private function capColumn(): ?int
    {
        $value = DB::table('team_user')
            ->where('team_id', $this->team->id)
            ->where('user_id', $this->member->id)
            ->value('monthly_budget_cap_credits');

        return $value === null ? null : (int) $value;
    }
}
