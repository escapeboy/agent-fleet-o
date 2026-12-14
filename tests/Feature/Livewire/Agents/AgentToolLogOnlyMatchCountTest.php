<?php

namespace Tests\Feature\Livewire\Agents;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Services\ArgumentPredicateEvaluator;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\ToolApprovalGate;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AgentToolLogOnlyMatchCountTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    private Tool $tool;

    /** @var array<string, mixed> */
    private array $rule = ['arg' => 'amount', 'op' => 'gt', 'value' => 1000, 'action' => 'log_only', 'reason' => 'Trial'];

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Log Only Team',
            'slug' => 'log-only-'.bin2hex(random_bytes(3)),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user->fresh());

        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->tool = Tool::factory()->create(['team_id' => $this->team->id, 'slug' => 'send-payment']);
        $this->agent->tools()->attach($this->tool->id, [
            'priority' => 0,
            'approval_mode' => 'auto',
            'approval_conditions' => [$this->rule],
        ]);
    }

    private function observation(string $teamId, string $agentId, mixed $createdAt): void
    {
        AuditEntry::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'event' => ToolApprovalGate::AUDIT_EVENT_OBSERVED,
            'subject_type' => Agent::class,
            'subject_id' => $agentId,
            'properties' => [
                'tool' => 'send_payment',
                'tool_id' => $this->tool->id,
                'rule_key' => ArgumentPredicateEvaluator::ruleKey($this->rule),
                'arg' => 'amount',
                'op' => 'gt',
            ],
            'created_at' => $createdAt,
        ]);
    }

    public function test_tools_tab_shows_log_only_rule_with_seven_day_match_count(): void
    {
        $other = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->observation($this->team->id, $this->agent->id, now()->subDay());
        $this->observation($this->team->id, $this->agent->id, now()->subDays(6));
        $this->observation($this->team->id, $this->agent->id, now()->subDays(8));
        $this->observation($this->team->id, $other->id, now()->subDay());

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->set('activeTab', 'tools')
            ->assertSee('Log only: amount gt 1000')
            ->assertSee('would have matched 2 times in the last 7 days')
            ->assertViewHas('logOnlyMatchCounts', [
                $this->tool->id => [ArgumentPredicateEvaluator::ruleKey($this->rule) => 2],
            ]);
    }

    public function test_count_ignores_other_teams_rows(): void
    {
        $user = User::factory()->create();
        $otherTeam = Team::create([
            'name' => 'Other Team',
            'slug' => 'other-'.bin2hex(random_bytes(3)),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $this->observation($otherTeam->id, $this->agent->id, now()->subDay());

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->set('activeTab', 'tools')
            ->assertSee('Log only: amount gt 1000')
            ->assertSee('would have matched 0 times in the last 7 days')
            ->assertViewHas('logOnlyMatchCounts', []);
    }
}
