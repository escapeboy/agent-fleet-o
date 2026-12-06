<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Models\Crew;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Crew\CrewCreateTool;
use App\Mcp\Tools\Crew\CrewGetTool;
use App\Mcp\Tools\Crew\CrewUpdateTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Tests\TestCase;

class CrewRunBudgetToolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $coordinator;

    private Agent $qa;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
        app()->instance('mcp.team_id', $this->team->id);

        $this->coordinator = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->qa = Agent::factory()->create(['team_id' => $this->team->id]);
    }

    public function test_create_update_and_get_max_credits_per_run(): void
    {
        $created = $this->decode(app(CrewCreateTool::class)->handle(new Request([
            'name' => 'Budgeted crew',
            'coordinator_agent_id' => $this->coordinator->id,
            'qa_agent_id' => $this->qa->id,
            'max_credits_per_run' => 300,
        ])));

        $this->assertTrue($created['success']);
        $crewId = (string) $created['crew_id'];
        $this->assertSame(300, $this->capOf($crewId));

        $updated = $this->decode(app(CrewUpdateTool::class)->handle(new Request([
            'crew_id' => $crewId,
            'max_credits_per_run' => 500,
        ])));
        $this->assertTrue($updated['success']);
        $this->assertContains('max_credits_per_run', $updated['updated_fields']);
        $this->assertSame(500, $this->capOf($crewId));

        $got = $this->decode(app(CrewGetTool::class)->handle(new Request(['crew_id' => $crewId])));
        $this->assertSame(500, $got['max_credits_per_run']);

        // Without the field the cap stays as it is
        app(CrewUpdateTool::class)->handle(new Request([
            'crew_id' => $crewId,
            'name' => 'Renamed crew',
        ]));
        $this->assertSame(500, $this->capOf($crewId));

        // 0 clears the cap
        app(CrewUpdateTool::class)->handle(new Request([
            'crew_id' => $crewId,
            'max_credits_per_run' => 0,
        ]));
        $this->assertNull($this->capOf($crewId));

        $got = $this->decode(app(CrewGetTool::class)->handle(new Request(['crew_id' => $crewId])));
        $this->assertArrayHasKey('max_credits_per_run', $got);
        $this->assertNull($got['max_credits_per_run']);
    }

    public function test_create_without_cap_stores_null(): void
    {
        $created = $this->decode(app(CrewCreateTool::class)->handle(new Request([
            'name' => 'Uncapped crew',
            'coordinator_agent_id' => $this->coordinator->id,
            'qa_agent_id' => $this->qa->id,
        ])));

        $this->assertNull($this->capOf((string) $created['crew_id']));
    }

    public function test_negative_cap_is_rejected(): void
    {
        $crew = Crew::factory()->create([
            'team_id' => $this->team->id,
            'coordinator_agent_id' => $this->coordinator->id,
            'qa_agent_id' => $this->qa->id,
            'max_credits_per_run' => 200,
        ]);

        $rejected = false;
        try {
            $response = app(CrewUpdateTool::class)->handle(new Request([
                'crew_id' => $crew->id,
                'max_credits_per_run' => -5,
            ]));
            $rejected = $response->isError();
        } catch (ValidationException) {
            $rejected = true;
        }

        $this->assertTrue($rejected);
        $this->assertSame(200, $this->capOf($crew->id));

        $rejected = false;
        try {
            $response = app(CrewCreateTool::class)->handle(new Request([
                'name' => 'Bad crew',
                'coordinator_agent_id' => $this->coordinator->id,
                'qa_agent_id' => $this->qa->id,
                'max_credits_per_run' => -5,
            ]));
            $rejected = $response->isError();
        } catch (ValidationException) {
            $rejected = true;
        }

        $this->assertTrue($rejected);
        $this->assertSame(0, Crew::withoutGlobalScopes()->where('name', 'Bad crew')->count());
    }

    private function capOf(string $crewId): ?int
    {
        return Crew::withoutGlobalScopes()->whereKey($crewId)->firstOrFail()->max_credits_per_run;
    }

    private function decode(Response $response): array
    {
        return json_decode((string) $response->content(), true);
    }
}
