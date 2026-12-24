<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Compact\CrewManageTool;
use App\Mcp\Tools\Crew\CrewExecutionTerminateTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Tests\TestCase;

class CrewExecutionTerminateToolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
        app()->instance('mcp.team_id', $this->team->id);
    }

    public function test_terminates_executing_run(): void
    {
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Executing);

        $result = $this->call_tool($execution);

        $this->assertTrue($result['success']);
        $this->assertSame('terminated', $result['status']);
        $this->assertSame(CrewExecutionStatus::Terminated, $execution->fresh()?->status);
        Bus::assertNothingDispatched();
    }

    public function test_completed_run_fails_precondition(): void
    {
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Completed);

        $result = $this->call_tool($execution);

        $this->assertSame('FAILED_PRECONDITION', $result['error']['code']);
        $this->assertSame(CrewExecutionStatus::Completed, $execution->fresh()?->status);
    }

    public function test_other_team_run_is_not_found(): void
    {
        $otherTeam = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        $execution = $this->makeExecution($otherTeam, CrewExecutionStatus::Executing);

        $result = $this->call_tool($execution);

        $this->assertSame('NOT_FOUND', $result['error']['code']);
        $this->assertSame(
            CrewExecutionStatus::Executing,
            CrewExecution::withoutGlobalScopes()->find($execution->id)?->status,
        );
    }

    public function test_viewer_gets_permission_error(): void
    {
        $viewer = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer);
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Executing);

        $result = $this->call_tool($execution);

        $this->assertSame('PERMISSION_DENIED', $result['error']['code']);
        $this->assertSame(CrewExecutionStatus::Executing, $execution->fresh()?->status);
    }

    public function test_crew_manage_maps_terminate_action(): void
    {
        $map = (new \ReflectionMethod(CrewManageTool::class, 'toolMap'))->invoke(new CrewManageTool);

        $this->assertSame(CrewExecutionTerminateTool::class, $map['execution_terminate'] ?? null);
    }

    /** @return array<string, mixed> */
    private function call_tool(CrewExecution $execution): array
    {
        return $this->decode((new CrewExecutionTerminateTool)->handle(new Request([
            'execution_id' => $execution->id,
        ])));
    }

    private function makeExecution(Team $team, CrewExecutionStatus $status): CrewExecution
    {
        $agent = Agent::factory()->for($team)->create();
        $crew = Crew::factory()->for($team)->create([
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);

        $execution = CrewExecution::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'crew_id' => $crew->id,
            'goal' => 'Terminate the work',
            'status' => $status,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);

        // Fake after the fixtures: agent creation queues an unrelated CredentialScanJob.
        Bus::fake();

        return $execution;
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->content(), true);
    }
}
