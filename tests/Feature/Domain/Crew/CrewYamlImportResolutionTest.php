<?php

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Actions\ImportCrewYamlAction;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class CrewYamlImportResolutionTest extends TestCase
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
    }

    /**
     * @param  list<array<string, mixed>>  $members
     */
    private function yaml(string $coordinator, ?string $qa = null, array $members = []): string
    {
        return Yaml::dump([
            'apiVersion' => 'fleetq.io/v1',
            'kind' => 'Crew',
            'metadata' => ['name' => 'Imported crew', 'description' => null],
            'spec' => [
                'process_type' => 'hierarchical',
                'max_task_iterations' => 3,
                'quality_threshold' => 0.7,
                'settings' => [],
                'coordinator' => ['agent' => $coordinator],
                'qa' => $qa === null ? null : ['agent' => $qa],
                'members' => $members,
            ],
        ], 10, 2);
    }

    private function import(string $yaml): array
    {
        return app(ImportCrewYamlAction::class)->execute($yaml, $this->team->id, $this->user->id);
    }

    private function assertNothingCreated(): void
    {
        $this->assertSame(0, Crew::withoutGlobalScopes()->count());
        $this->assertSame(0, CrewMember::query()->count());
    }

    public function test_unresolved_agents_are_listed_and_nothing_is_created(): void
    {
        Agent::factory()->for($this->team)->create(['name' => 'Lead', 'slug' => 'lead']);

        $result = $this->import($this->yaml('lead', 'ghost-qa', [
            ['agent' => 'ghost-worker', 'role' => 'worker'],
            ['agent' => 'lead', 'role' => 'judge'],
        ]));

        $this->assertNull($result['crew']);
        $this->assertSame(['ghost-qa', 'ghost-worker'], $result['unresolved_agents']);
        $this->assertNothingCreated();
    }

    public function test_agents_resolve_by_slug_then_by_name(): void
    {
        $lead = Agent::factory()->for($this->team)->create(['name' => 'Lead', 'slug' => 'lead']);
        $byName = Agent::factory()->for($this->team)->create(['name' => 'Named Worker', 'slug' => 'something-else']);

        $result = $this->import($this->yaml('lead', null, [
            ['agent' => 'Named Worker', 'role' => 'worker'],
        ]));

        $crew = $result['crew'];
        $this->assertInstanceOf(Crew::class, $crew);
        $this->assertSame($lead->id, $crew->coordinator_agent_id);
        $this->assertSame($byName->id, CrewMember::query()->where('crew_id', $crew->id)->value('agent_id'));
    }

    public function test_inactive_agent_is_rejected(): void
    {
        Agent::factory()->for($this->team)->create(['name' => 'Lead', 'slug' => 'lead']);
        Agent::factory()->for($this->team)->create(['name' => 'Sleepy', 'slug' => 'sleepy', 'status' => AgentStatus::Disabled]);

        try {
            $this->import($this->yaml('lead', null, [['agent' => 'sleepy', 'role' => 'judge']]));
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('not active', $e->errors()['yamlImport'][0]);
        }

        $this->assertNothingCreated();
    }

    public function test_agents_of_another_team_are_never_matched(): void
    {
        $otherOwner = User::factory()->create();
        $otherTeam = Team::factory()->create(['owner_id' => $otherOwner->id]);
        Agent::factory()->for($otherTeam)->create(['name' => 'Lead', 'slug' => 'lead']);

        $result = $this->import($this->yaml('lead'));

        $this->assertNull($result['crew']);
        $this->assertSame(['lead'], $result['unresolved_agents']);
        $this->assertNothingCreated();
    }

    public function test_invalid_yaml_throws_and_creates_nothing(): void
    {
        try {
            $this->import("apiVersion: fleetq.io/v1\nkind: Crew\nspec: [oops\n");
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('yamlImport', $e->errors());
        }

        $this->assertNothingCreated();
    }

    public function test_repeated_agent_is_rejected_and_creates_nothing(): void
    {
        Agent::factory()->for($this->team)->create(['name' => 'Lead', 'slug' => 'lead']);
        Agent::factory()->for($this->team)->create(['name' => 'Writer', 'slug' => 'writer']);

        $cases = [
            'same ref with two roles' => [
                ['agent' => 'writer', 'role' => 'worker'],
                ['agent' => 'writer', 'role' => 'judge'],
            ],
            'same ref listed twice' => [
                ['agent' => 'writer', 'role' => 'worker'],
                ['agent' => 'writer', 'role' => 'worker'],
            ],
            'slug and name of the same agent' => [
                ['agent' => 'writer', 'role' => 'worker'],
                ['agent' => 'Writer', 'role' => 'output_reviewer'],
            ],
        ];

        foreach ($cases as $label => $members) {
            try {
                $this->import($this->yaml('lead', null, $members));
                $this->fail('Expected a ValidationException for: '.$label);
            } catch (ValidationException $e) {
                $this->assertStringContainsString('more than once', $e->errors()['yamlImport'][0], $label);
            }

            $this->assertNothingCreated();
        }
    }

    public function test_create_crew_errors_become_yaml_import_errors(): void
    {
        Agent::factory()->for($this->team)->create(['name' => 'Lead', 'slug' => 'lead']);
        $yaml = Yaml::parse($this->yaml('lead'));
        $yaml['spec']['settings'] = ['task_rubrics' => 'not-a-list'];

        try {
            $this->import(Yaml::dump($yaml, 10, 2));
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('task_rubrics', $e->errors()['yamlImport'][0]);
        }

        $this->assertNothingCreated();
    }
}
