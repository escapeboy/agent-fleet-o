<?php

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Models\Crew;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CrewDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CrewDetailYamlExportTest extends TestCase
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
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
    }

    private function makeCrew(Team $team, string $name): Crew
    {
        $agent = Agent::factory()->for($team)->create();

        return Crew::factory()->for($team)->create([
            'name' => $name,
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);
    }

    public function test_page_shows_export_yaml_button(): void
    {
        $crew = $this->makeCrew($this->team, 'Export Me');

        Livewire::test(CrewDetailPage::class, ['crew' => $crew])
            ->assertSee('Export YAML')
            ->assertSeeHtml('wire:click="downloadYaml"');
    }

    public function test_download_yaml_streams_crew_document(): void
    {
        $crew = $this->makeCrew($this->team, 'Export Me');

        $component = Livewire::test(CrewDetailPage::class, ['crew' => $crew])
            ->call('downloadYaml')
            ->assertFileDownloaded('export-me.crew.yaml');

        $content = base64_decode($component->effects['download']['content']);
        $this->assertStringContainsString('kind: Crew', $content);
        $this->assertStringContainsString('Export Me', $content);
    }

    public function test_download_yaml_is_forbidden_for_other_team_crew(): void
    {
        $otherOwner = User::factory()->create();
        $otherTeam = Team::factory()->create(['owner_id' => $otherOwner->id]);
        $crew = $this->makeCrew($otherTeam, 'Not Mine');

        Livewire::test(CrewDetailPage::class, ['crew' => $crew])
            ->call('downloadYaml')
            ->assertForbidden();
    }
}
