<?php

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Jobs\ExecuteAgentHeartbeatJob;
use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Agent\AgentHeartbeatRunNowTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Request;
use Tests\TestCase;

class AgentHeartbeatRunNowToolTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Run Now Team',
            'slug' => 'run-now-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->user);
        app()->instance('mcp.team_id', $this->team->id);
    }

    public function test_run_now_dispatches_job_with_caller_as_triggered_by(): void
    {
        $agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'heartbeat_definition' => ['cron' => '0 * * * *', 'prompt' => 'Check in.', 'enabled' => true],
        ]);

        Queue::fake();

        $response = (new AgentHeartbeatRunNowTool)->handle(new Request(['agent_id' => $agent->id]));

        $this->assertFalse($response->isError());

        $userId = $this->user->id;
        Queue::assertPushed(
            ExecuteAgentHeartbeatJob::class,
            fn (ExecuteAgentHeartbeatJob $job) => $job->triggeredByUserId === $userId
                && $job->agentId === $agent->id,
        );
    }
}
