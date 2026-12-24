<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Actions\RestoreAgentAction;
use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Shared\Models\Team;
use App\Domain\Skill\Models\Skill;
use App\Domain\Tool\Models\Tool;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RestoreAgentActionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Restore Action Team',
            'slug' => 'restore-action-'.uniqid(),
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->user);

        $this->agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'role' => 'Support lead',
            'config' => ['temperature' => 0.2],
        ]);
    }

    private function deleteDaysAgo(int $days, int $extraSeconds = 0): void
    {
        $this->agent->delete();
        Agent::withTrashed()->whereKey($this->agent->id)
            ->update(['deleted_at' => now()->subDays($days)->subSeconds($extraSeconds)]);
    }

    public function test_restores_a_deleted_agent_disabled_with_its_data_intact(): void
    {
        $this->agent->skills()->attach(Skill::factory()->create(['team_id' => $this->team->id])->id);
        $this->agent->tools()->attach(Tool::factory()->create(['team_id' => $this->team->id])->id);
        AgentExecution::create(['agent_id' => $this->agent->id, 'team_id' => $this->team->id, 'status' => 'completed']);
        $this->deleteDaysAgo(29);

        $restored = app(RestoreAgentAction::class)->execute($this->agent, $this->user->id);

        $this->assertSame($this->agent->id, $restored->id);
        $fresh = Agent::findOrFail($this->agent->id);
        $this->assertNull($fresh->deleted_at);
        $this->assertSame(AgentStatus::Disabled, $fresh->status);
        $this->assertSame('Support lead', $fresh->role);
        $this->assertSame(['temperature' => 0.2], $fresh->config);
        $this->assertSame(1, DB::table('agent_skill')->where('agent_id', $fresh->id)->count());
        $this->assertSame(1, DB::table('agent_tool')->where('agent_id', $fresh->id)->count());
        $this->assertSame(1, $fresh->executions()->count());
    }

    public function test_writes_an_audit_entry(): void
    {
        $this->deleteDaysAgo(1);

        app(RestoreAgentAction::class)->execute($this->agent, $this->user->id);

        $entry = AuditEntry::where('event', 'agent.restored')->sole();
        $this->assertSame($this->team->id, $entry->getAttribute('team_id'));
        $this->assertSame($this->user->id, $entry->user_id);
        $this->assertSame(Agent::class, $entry->subject_type);
        $this->assertSame($this->agent->id, $entry->subject_id);
        $properties = (array) $entry->getAttribute('properties');
        $this->assertSame($this->agent->name, $properties['agent_name']);
        $this->assertSame('active', $properties['previous_status']);
    }

    public function test_refuses_an_agent_deleted_more_than_30_days_ago(): void
    {
        $this->deleteDaysAgo(30, 1);

        $this->assertRefused();
        $this->assertSoftDeleted('agents', ['id' => $this->agent->id]);
    }

    public function test_refuses_an_agent_that_is_not_deleted(): void
    {
        $this->assertRefused();
        $this->assertSame(AgentStatus::Active, $this->agent->fresh()->status);
    }

    private function assertRefused(): void
    {
        try {
            app(RestoreAgentAction::class)->execute($this->agent, $this->user->id);
            $this->fail('Expected a DomainException.');
        } catch (DomainException) {
            $this->assertSame(0, AuditEntry::where('event', 'agent.restored')->count());
        }
    }
}
