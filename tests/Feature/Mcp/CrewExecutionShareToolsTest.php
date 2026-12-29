<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Compact\CrewManageTool;
use App\Mcp\Tools\Crew\CrewExecutionShareEnableTool;
use App\Mcp\Tools\Crew\CrewExecutionShareRevokeTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Tests\TestCase;

class CrewExecutionShareToolsTest extends TestCase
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

    public function test_enable_returns_the_link_and_revoke_disables_it(): void
    {
        $execution = $this->makeExecution($this->team);

        $result = $this->enable($execution, ['expires_in_days' => 7, 'show_costs' => true]);

        $run = CrewExecution::withoutGlobalScopes()->findOrFail($execution->id);
        $this->assertTrue($result['success']);
        $this->assertSame(route('crews.share', $run->getAttribute('share_token')), $result['url']);
        $this->assertSame(Carbon::parse($run->getAttribute('share_expires_at'))->toIso8601String(), $result['expires_at']);
        $this->assertSame(['show_costs' => true], $run->getAttribute('share_config'));

        $revoked = $this->revoke($execution);

        $this->assertTrue($revoked['success']);
        $this->assertNull($execution->fresh()?->getAttribute('share_token'));
    }

    public function test_bad_expiry_is_an_invalid_argument(): void
    {
        $result = $this->enable($this->makeExecution($this->team), ['expires_in_days' => 91]);

        $this->assertSame('INVALID_ARGUMENT', $result['error']['code']);
    }

    public function test_another_teams_run_is_not_found(): void
    {
        $otherTeam = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        $execution = $this->makeExecution($otherTeam);

        $this->assertSame('NOT_FOUND', $this->enable($execution)['error']['code']);
        $this->assertSame('NOT_FOUND', $this->revoke($execution)['error']['code']);
    }

    public function test_a_viewer_is_denied(): void
    {
        $execution = $this->makeExecution($this->team);
        $viewer = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer);

        $this->assertSame('PERMISSION_DENIED', $this->enable($execution)['error']['code']);
        $this->assertSame('PERMISSION_DENIED', $this->revoke($execution)['error']['code']);
    }

    public function test_an_unfinished_run_fails_the_precondition(): void
    {
        $execution = $this->makeExecution($this->team, CrewExecutionStatus::Executing);

        $this->assertSame('FAILED_PRECONDITION', $this->enable($execution)['error']['code']);
    }

    public function test_crew_manage_maps_both_actions(): void
    {
        $map = (new \ReflectionMethod(CrewManageTool::class, 'toolMap'))->invoke(new CrewManageTool);

        $this->assertSame(CrewExecutionShareEnableTool::class, $map['execution_share_enable'] ?? null);
        $this->assertSame(CrewExecutionShareRevokeTool::class, $map['execution_share_revoke'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function enable(CrewExecution $execution, array $arguments = []): array
    {
        return $this->decode(app()->call([new CrewExecutionShareEnableTool, 'handle'], [
            'request' => new Request(['execution_id' => $execution->id, ...$arguments]),
        ]));
    }

    /** @return array<string, mixed> */
    private function revoke(CrewExecution $execution): array
    {
        return $this->decode(app()->call([new CrewExecutionShareRevokeTool, 'handle'], [
            'request' => new Request(['execution_id' => $execution->id]),
        ]));
    }

    private function makeExecution(Team $team, CrewExecutionStatus $status = CrewExecutionStatus::Completed): CrewExecution
    {
        $agent = Agent::factory()->for($team)->create();
        $crew = Crew::factory()->for($team)->create([
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);

        return CrewExecution::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'crew_id' => $crew->id,
            'goal' => 'Share the work',
            'status' => $status,
            'config_snapshot' => [],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->content(), true);
    }
}
