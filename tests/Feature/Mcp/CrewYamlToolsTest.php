<?php

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewMemberRole;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Shared\Models\Team;
use App\Mcp\Servers\AgentFleetServer;
use App\Mcp\Tools\Crew\CrewExportYamlTool;
use App\Mcp\Tools\Crew\CrewImportYamlTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use ReflectionClass;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class CrewYamlToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->user);
        app()->instance('mcp.team_id', $this->team->id);
    }

    private function makeCrew(Team $team): Crew
    {
        $coordinator = Agent::factory()->for($team)->create(['name' => 'Lead', 'slug' => 'lead']);
        $worker = Agent::factory()->for($team)->create(['name' => 'Worker', 'slug' => 'worker']);

        $crew = Crew::factory()->for($team)->create([
            'name' => 'Tool crew',
            'coordinator_agent_id' => $coordinator->id,
            'qa_agent_id' => $coordinator->id,
        ]);
        CrewMember::create([
            'crew_id' => $crew->id,
            'agent_id' => $worker->id,
            'role' => CrewMemberRole::Worker,
            'sort_order' => 0,
            'config' => ['max_steps' => 4],
        ]);

        return $crew;
    }

    private function decode(Response $response): array
    {
        return json_decode((string) $response->content(), true);
    }

    public function test_export_returns_yaml_for_own_crew(): void
    {
        $crew = $this->makeCrew($this->team);

        $result = $this->decode((new CrewExportYamlTool)->handle(new Request(['crew_id' => $crew->id])));

        $this->assertSame(0, $result['skipped_external_members']);
        $doc = Yaml::parse($result['yaml']);
        $this->assertSame('Crew', $doc['kind']);
        $this->assertSame('Tool crew', $doc['metadata']['name']);
        $this->assertSame('worker', $doc['spec']['members'][0]['agent']);
        $this->assertSame(4, $doc['spec']['members'][0]['max_steps']);
    }

    public function test_export_returns_not_found_for_other_team_crew(): void
    {
        $otherOwner = User::factory()->create();
        $otherTeam = Team::factory()->create(['owner_id' => $otherOwner->id]);
        $crew = $this->makeCrew($otherTeam);

        $result = $this->decode((new CrewExportYamlTool)->handle(new Request(['crew_id' => $crew->id])));

        $this->assertSame('NOT_FOUND', $result['error']['code']);
    }

    public function test_import_returns_new_crew_id(): void
    {
        $crew = $this->makeCrew($this->team);
        $yaml = $this->decode((new CrewExportYamlTool)->handle(new Request(['crew_id' => $crew->id])))['yaml'];

        $result = $this->decode((new CrewImportYamlTool)->handle(new Request([
            'yaml_content' => $yaml,
            'name_override' => 'Tool crew copy',
        ])));

        $this->assertSame('Tool crew copy', $result['name']);
        $this->assertSame('draft', $result['status']);
        $copy = Crew::withoutGlobalScopes()->find($result['crew_id']);
        $this->assertNotNull($copy);
        $this->assertSame($this->team->id, $copy->team_id);
        $this->assertNotSame($crew->id, $copy->id);
    }

    public function test_import_returns_parse_error(): void
    {
        $result = $this->decode((new CrewImportYamlTool)->handle(new Request([
            'yaml_content' => "apiVersion: fleetq.io/v1\nkind: Workflow\n",
        ])));

        $this->assertSame('INVALID_ARGUMENT', $result['error']['code']);
        $this->assertStringContainsString('kind must be "Crew"', $result['error']['message']);
        $this->assertSame(0, Crew::withoutGlobalScopes()->count());
    }

    public function test_import_returns_unresolved_agents(): void
    {
        $yaml = Yaml::dump([
            'apiVersion' => 'fleetq.io/v1',
            'kind' => 'Crew',
            'metadata' => ['name' => 'Missing'],
            'spec' => [
                'process_type' => 'sequential',
                'max_task_iterations' => 3,
                'quality_threshold' => 0.7,
                'settings' => [],
                'coordinator' => ['agent' => 'nobody'],
                'qa' => null,
                'members' => [],
            ],
        ], 10, 2);

        $result = $this->decode((new CrewImportYamlTool)->handle(new Request(['yaml_content' => $yaml])));

        $this->assertSame('unresolved_agents', $result['error']);
        $this->assertSame(['nobody'], $result['unresolved_agents']);
        $this->assertSame(0, Crew::withoutGlobalScopes()->count());
    }

    public function test_import_returns_structured_error_for_repeated_agent_and_empty_model_override(): void
    {
        $crew = $this->makeCrew($this->team);
        $yaml = $this->decode((new CrewExportYamlTool)->handle(new Request(['crew_id' => $crew->id])))['yaml'];

        $repeated = Yaml::parse($yaml);
        $repeated['spec']['members'][] = ['agent' => 'worker', 'role' => 'judge'];
        $result = $this->decode((new CrewImportYamlTool)->handle(new Request(['yaml_content' => Yaml::dump($repeated, 10, 2)])));
        $this->assertSame('INVALID_ARGUMENT', $result['error']['code']);
        $this->assertStringContainsString('more than once', $result['error']['message']);

        $emptyOverride = Yaml::parse($yaml);
        $emptyOverride['spec']['members'][0]['model_override'] = [];
        $result = $this->decode((new CrewImportYamlTool)->handle(new Request(['yaml_content' => Yaml::dump($emptyOverride, 10, 2)])));
        $this->assertSame('INVALID_ARGUMENT', $result['error']['code']);
        $this->assertStringContainsString('model_override', $result['error']['message']);

        $this->assertSame(1, Crew::withoutGlobalScopes()->count());
    }

    public function test_tools_are_registered_and_annotated(): void
    {
        $tools = (new ReflectionClass(AgentFleetServer::class))->getDefaultProperties()['tools'];

        $this->assertContains(CrewExportYamlTool::class, $tools);
        $this->assertContains(CrewImportYamlTool::class, $tools);
        $this->assertNotEmpty((new ReflectionClass(CrewExportYamlTool::class))->getAttributes(IsReadOnly::class));
        $this->assertNotEmpty((new ReflectionClass(CrewImportYamlTool::class))->getAttributes(IsDestructive::class));
    }
}
