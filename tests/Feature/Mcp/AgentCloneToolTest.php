<?php

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Enums\AgentHookPosition;
use App\Domain\Agent\Enums\AgentHookType;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentHook;
use App\Domain\Shared\Models\Team;
use App\Domain\Skill\Models\Skill;
use App\Domain\Tool\Models\Tool;
use App\Mcp\Tools\Agent\AgentCloneTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Tests\TestCase;

class AgentCloneToolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Clone Tool Team',
            'slug' => 'clone-tool-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
        app()->instance('mcp.team_id', $this->team->id);
    }

    public function test_clones_a_slugged_agent_with_tools_skills_and_hooks(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id, 'slug' => 'source-bot']);
        $tool = Tool::factory()->create(['team_id' => $this->team->id]);
        $skill = Skill::factory()->create(['team_id' => $this->team->id]);
        $agent->tools()->attach($tool->id, ['approval_mode' => 'ask', 'approval_timeout_minutes' => 15]);
        $agent->skills()->attach($skill->id, ['priority' => 1]);
        AgentHook::create([
            'team_id' => $this->team->id,
            'agent_id' => $agent->id,
            'name' => 'Guard',
            'position' => AgentHookPosition::PreExecute,
            'type' => AgentHookType::Guardrail,
            'config' => ['rules' => []],
        ]);

        $response = app(AgentCloneTool::class)->handle(new Request(['agent_id' => $agent->id, 'name' => 'Second Bot']));

        $this->assertFalse($response->isError(), (string) $response->content());
        $payload = json_decode((string) $response->content(), true);
        $this->assertSame(['success', 'id', 'name', 'status', 'cloned_from'], array_keys($payload));
        $this->assertSame('Second Bot', $payload['name']);
        $this->assertSame('disabled', $payload['status']);
        $this->assertSame($agent->id, $payload['cloned_from']);
        $row = DB::table('agent_tool')->where('agent_id', $payload['id'])->sole();
        $this->assertSame('ask', $row->approval_mode);
        $this->assertSame(15, (int) $row->approval_timeout_minutes);
        $this->assertSame(1, DB::table('agent_skill')->where('agent_id', $payload['id'])->count());
        $this->assertSame(1, DB::table('agent_hooks')->where('agent_id', $payload['id'])->count());
    }

    public function test_rejects_blank_or_too_long_name(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id]);

        foreach (['', '   ', str_repeat('a', 256)] as $name) {
            try {
                $rejected = app(AgentCloneTool::class)
                    ->handle(new Request(['agent_id' => $agent->id, 'name' => $name]))
                    ->isError();
            } catch (ValidationException) {
                $rejected = true;
            }

            $this->assertTrue($rejected);
        }

        $this->assertSame(1, Agent::count());
    }

    public function test_agent_of_another_team_is_not_found(): void
    {
        $other = Agent::factory()->create();

        $response = app(AgentCloneTool::class)->handle(new Request(['agent_id' => $other->id, 'name' => 'Stolen']));

        $this->assertTrue($response->isError());
        $this->assertSame(0, Agent::withoutGlobalScopes()->where('name', 'Stolen')->count());
    }
}
