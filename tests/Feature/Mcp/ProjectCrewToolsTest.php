<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Project\Models\Project;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Project\ProjectTriggerRunTool;
use App\Mcp\Tools\Project\ProjectUpdateTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Tests\TestCase;

class ProjectCrewToolsTest extends TestCase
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
        Notification::fake();
    }

    public function test_update_refuses_a_crew_of_another_team(): void
    {
        $project = $this->makeProject();
        $other = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        $foreign = $this->makeCrew($other);

        $result = $this->decode((new ProjectUpdateTool)->handle(new Request([
            'project_id' => $project->id,
            'crew_id' => $foreign->id,
        ])));

        $this->assertArrayHasKey('error', $result);
        $this->assertNull($project->fresh()?->crew_id);
    }

    public function test_update_accepts_a_crew_of_the_same_team(): void
    {
        $project = $this->makeProject();
        $crew = $this->makeCrew($this->team);

        $result = $this->decode((new ProjectUpdateTool)->handle(new Request([
            'project_id' => $project->id,
            'crew_id' => $crew->id,
        ])));

        $this->assertTrue($result['success']);
        $this->assertSame($crew->id, $project->fresh()?->crew_id);
    }

    public function test_trigger_returns_the_crew_execution(): void
    {
        $crew = $this->makeCrew($this->team);
        $project = $this->makeProject(['crew_id' => $crew->id]);
        Bus::fake();

        $result = $this->decode((new ProjectTriggerRunTool)->handle(new Request(['project_id' => $project->id])));

        $this->assertTrue($result['success']);
        $this->assertNotEmpty($result['crew_execution_id']);
    }

    public function test_trigger_reports_a_crew_that_cannot_start(): void
    {
        $crew = $this->makeCrew($this->team);
        $crew->update(['status' => CrewStatus::Draft]);
        $project = $this->makeProject(['crew_id' => $crew->id]);
        Bus::fake();

        $result = $this->decode((new ProjectTriggerRunTool)->handle(new Request(['project_id' => $project->id])));

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('active', $result['error_message']);
    }

    /** @param  array<string, mixed>  $attributes */
    private function makeProject(array $attributes = []): Project
    {
        return Project::factory()->active()->create($attributes + [
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
        ]);
    }

    private function makeCrew(Team $team): Crew
    {
        $agent = Agent::factory()->create(['team_id' => $team->id]);

        return Crew::factory()->create([
            'team_id' => $team->id,
            'user_id' => $this->user->id,
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->content(), true);
    }
}
