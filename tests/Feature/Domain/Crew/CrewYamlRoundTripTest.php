<?php

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Actions\ExportCrewYamlAction;
use App\Domain\Crew\Actions\ImportCrewYamlAction;
use App\Domain\Crew\Enums\CrewMemberRole;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class CrewYamlRoundTripTest extends TestCase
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

    private function agent(string $name, string $slug): Agent
    {
        return Agent::factory()->for($this->team)->create(['name' => $name, 'slug' => $slug]);
    }

    private function sourceCrew(bool $solo = false): Crew
    {
        $coordinator = $this->agent('Lead', 'lead');
        $qa = $solo ? $coordinator : $this->agent('Checker', 'checker');
        $writer = $this->agent('Writer', 'writer');
        $editor = $this->agent('Editor', 'editor');
        $judge = $this->agent('Judge', 'judge');

        $crew = Crew::factory()->for($this->team)->create([
            'user_id' => $this->user->id,
            'name' => 'Content crew',
            'description' => 'Writes and edits',
            'coordinator_agent_id' => $coordinator->id,
            'qa_agent_id' => $qa->id,
            'process_type' => CrewProcessType::Sequential,
            'max_task_iterations' => 6,
            'quality_threshold' => 0.9,
            'settings' => ['convergence_mode' => 'strict', 'min_validated_ratio' => 0.5],
            'status' => CrewStatus::Active,
        ]);

        CrewMember::create([
            'crew_id' => $crew->id,
            'agent_id' => $writer->id,
            'role' => CrewMemberRole::Worker,
            'sort_order' => 0,
            'config' => [
                'tool_allowlist' => ['web_search'],
                'max_steps' => 8,
                'max_credits' => 400,
                'model_override' => ['provider' => 'openai', 'model' => 'gpt-4o'],
            ],
        ]);
        CrewMember::create([
            'crew_id' => $crew->id,
            'agent_id' => $editor->id,
            'role' => CrewMemberRole::Worker,
            'sort_order' => 1,
            'config' => [],
        ]);
        CrewMember::create([
            'crew_id' => $crew->id,
            'agent_id' => $judge->id,
            'role' => CrewMemberRole::Judge,
            'sort_order' => 2,
            'config' => [
                'max_credits' => 50,
                'model_override' => ['provider' => 'anthropic', 'model' => 'claude-haiku-4-5'],
            ],
        ]);

        return $crew->fresh();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function memberSnapshot(Crew $crew): array
    {
        $rows = [];
        foreach (CrewMember::query()->where('crew_id', $crew->id)->orderBy('sort_order')->get() as $m) {
            $role = $m->getAttribute('role');
            $rows[] = [
                'agent_id' => (string) $m->agent_id,
                'role' => $role instanceof CrewMemberRole ? $role->value : (string) $role,
                'sort_order' => (int) $m->sort_order,
                'config' => $m->getAttribute('config'),
            ];
        }

        return $rows;
    }

    public function test_export_then_import_creates_equivalent_draft_crew(): void
    {
        $source = $this->sourceCrew();

        $export = app(ExportCrewYamlAction::class)->execute($source);
        $this->assertSame(0, $export['skipped_external_members']);

        $result = app(ImportCrewYamlAction::class)->execute($export['yaml'], $this->team->id, $this->user->id);

        $this->assertSame([], $result['unresolved_agents']);
        $copy = $result['crew'];
        $this->assertInstanceOf(Crew::class, $copy);
        $this->assertNotSame($source->id, $copy->id);
        $this->assertSame($this->team->id, $copy->team_id);
        $this->assertSame(CrewStatus::Draft, $copy->status);
        $this->assertSame('Content crew', $copy->name);
        $this->assertSame('Writes and edits', $copy->description);
        $this->assertSame(CrewProcessType::Sequential, $copy->process_type);
        $this->assertSame(6, $copy->max_task_iterations);
        $this->assertEqualsWithDelta(0.9, $copy->quality_threshold, 0.0001);
        $this->assertEquals($source->settings, $copy->settings);
        $this->assertSame($source->coordinator_agent_id, $copy->coordinator_agent_id);
        $this->assertSame($source->qa_agent_id, $copy->qa_agent_id);
        $this->assertSame($this->memberSnapshot($source), $this->memberSnapshot($copy));

        $this->assertDatabaseHas('activity_log', [
            'subject_id' => $copy->id,
            'description' => 'crew.imported',
        ]);
    }

    public function test_round_trip_keeps_solo_mode(): void
    {
        $source = $this->sourceCrew(solo: true);

        $yaml = app(ExportCrewYamlAction::class)->execute($source)['yaml'];
        $this->assertNull(Yaml::parse($yaml)['spec']['qa']);

        $copy = app(ImportCrewYamlAction::class)->execute($yaml, $this->team->id, $this->user->id)['crew'];

        $this->assertInstanceOf(Crew::class, $copy);
        $this->assertSame($copy->coordinator_agent_id, $copy->qa_agent_id);
    }

    public function test_name_override_replaces_metadata_name(): void
    {
        $yaml = app(ExportCrewYamlAction::class)->execute($this->sourceCrew())['yaml'];

        $copy = app(ImportCrewYamlAction::class)->execute($yaml, $this->team->id, $this->user->id, 'Copied crew')['crew'];

        $this->assertInstanceOf(Crew::class, $copy);
        $this->assertSame('Copied crew', $copy->name);
    }

    public function test_export_skips_external_members_and_counts_them(): void
    {
        $source = $this->sourceCrew();
        CrewMember::create([
            'crew_id' => $source->id,
            'agent_id' => null,
            'member_kind' => 'external',
            'role' => CrewMemberRole::Worker,
            'sort_order' => 3,
            'config' => [],
        ]);

        $export = app(ExportCrewYamlAction::class)->execute($source->fresh());

        $this->assertSame(1, $export['skipped_external_members']);
        $this->assertCount(3, Yaml::parse($export['yaml'])['spec']['members']);
    }
}
