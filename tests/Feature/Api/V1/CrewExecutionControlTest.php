<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;

class CrewExecutionControlTest extends ApiTestCase
{
    /** @return array<string, array{string, CrewExecutionStatus, string}> */
    public static function transitions(): array
    {
        return [
            'pause' => ['pause', CrewExecutionStatus::Executing, 'paused'],
            'resume' => ['resume', CrewExecutionStatus::Paused, 'executing'],
            'terminate' => ['terminate', CrewExecutionStatus::Executing, 'terminated'],
            'terminate paused' => ['terminate', CrewExecutionStatus::Paused, 'terminated'],
        ];
    }

    #[DataProvider('transitions')]
    public function test_control_endpoint_changes_status(string $verb, CrewExecutionStatus $from, string $to): void
    {
        $execution = $this->makeExecution($this->team, $from);

        $this->actingAsApiUser()
            ->postJson($this->url($execution, $verb))
            ->assertOk()
            ->assertHeader('X-FleetQ-Invalidate', 'crews')
            ->assertJsonPath('data.status', $to);

        $this->assertSame($to, $execution->fresh()?->getRawOriginal('status'));

        if ($verb === 'resume') {
            Bus::assertDispatched(ExecuteCrewJob::class, fn (ExecuteCrewJob $job) => $job->resume === true);
        }
    }

    /** @return array<string, array{string, CrewExecutionStatus}> */
    public static function invalidStates(): array
    {
        return [
            'pause completed' => ['pause', CrewExecutionStatus::Completed],
            'resume executing' => ['resume', CrewExecutionStatus::Executing],
            'terminate completed' => ['terminate', CrewExecutionStatus::Completed],
        ];
    }

    #[DataProvider('invalidStates')]
    public function test_invalid_state_returns_conflict(string $verb, CrewExecutionStatus $status): void
    {
        $execution = $this->makeExecution($this->team, $status);

        $this->actingAsApiUser()
            ->postJson($this->url($execution, $verb))
            ->assertStatus(409)
            ->assertJsonStructure(['message']);

        $this->assertSame($status->value, $execution->fresh()?->getRawOriginal('status'));
        Bus::assertNothingDispatched();
    }

    public function test_viewer_is_forbidden(): void
    {
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Executing);
        Sanctum::actingAs($this->createTeamMember('viewer'), ['*']);

        foreach (['pause', 'resume', 'terminate'] as $verb) {
            $this->postJson($this->url($execution, $verb))->assertForbidden();
        }

        $this->assertSame('executing', $execution->fresh()?->getRawOriginal('status'));
    }

    public function test_execution_of_another_crew_is_not_found(): void
    {
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Executing);
        $other = $this->makeExecution($this->team, CrewExecutionStatus::Executing);

        $this->actingAsApiUser()
            ->postJson("/api/v1/crews/{$other->crew_id}/executions/{$execution->id}/terminate")
            ->assertNotFound();

        $this->assertSame('executing', $execution->fresh()?->getRawOriginal('status'));
    }

    public function test_other_team_execution_is_not_found(): void
    {
        $otherTeam = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        $execution = $this->makeExecution($otherTeam, CrewExecutionStatus::Executing);

        $this->actingAsApiUser()
            ->postJson($this->url($execution, 'terminate'))
            ->assertNotFound();

        $this->assertSame(
            'executing',
            CrewExecution::withoutGlobalScopes()->find($execution->id)?->getRawOriginal('status'),
        );
    }

    private function url(CrewExecution $execution, string $verb): string
    {
        return "/api/v1/crews/{$execution->crew_id}/executions/{$execution->id}/{$verb}";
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
            'goal' => 'Control over REST',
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
}
