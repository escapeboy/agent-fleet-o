<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Crew\CrewExecutionPauseTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Tests\TestCase;

class CrewExecutionPauseToolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
        app()->instance('mcp.team_id', $this->team->id);
    }

    public function test_pause_sets_paused_status(): void
    {
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Executing);

        $result = $this->decode((new CrewExecutionPauseTool)->handle(new Request([
            'execution_id' => $execution->id,
        ])));

        $this->assertTrue($result['success']);
        $this->assertSame('paused', $result['status']);
        $this->assertSame(CrewExecutionStatus::Paused, $execution->fresh()?->status);
        Bus::assertNothingDispatched();
    }

    public function test_pause_rejects_completed_execution(): void
    {
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Completed);

        $result = $this->decode((new CrewExecutionPauseTool)->handle(new Request([
            'execution_id' => $execution->id,
        ])));

        $this->assertSame('FAILED_PRECONDITION', $result['error']['code']);
        $this->assertStringContainsString("Cannot pause execution in status 'completed'", $result['error']['message']);
        $this->assertSame(CrewExecutionStatus::Completed, $execution->fresh()?->status);
    }

    public function test_pause_returns_not_found_for_other_team_execution(): void
    {
        $otherOwner = User::factory()->create();
        $otherTeam = Team::factory()->create(['owner_id' => $otherOwner->id]);
        $execution = $this->makeExecution($otherTeam, CrewExecutionStatus::Executing);

        $result = $this->decode((new CrewExecutionPauseTool)->handle(new Request([
            'execution_id' => $execution->id,
        ])));

        $this->assertSame('NOT_FOUND', $result['error']['code']);
        $this->assertSame(
            CrewExecutionStatus::Executing,
            CrewExecution::withoutGlobalScopes()->find($execution->id)?->status,
        );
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
            'goal' => 'Pause the work',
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

    private function decode(Response $response): array
    {
        return json_decode((string) $response->content(), true);
    }
}
