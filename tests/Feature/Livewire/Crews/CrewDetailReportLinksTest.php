<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CrewDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CrewDetailReportLinksTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_run_has_markdown_and_json_report_links(): void
    {
        $user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $team->id]);
        $team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);

        $agent = Agent::factory()->for($team)->create();
        $crew = Crew::factory()->for($team)->create([
            'user_id' => $user->id,
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);

        $runs = [];
        foreach ([CrewExecutionStatus::Completed, CrewExecutionStatus::Executing] as $status) {
            $runs[] = CrewExecution::create([
                'team_id' => $team->id,
                'crew_id' => $crew->id,
                'goal' => 'A run',
                'status' => $status,
                'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            ]);
        }

        $viewer = User::factory()->create(['current_team_id' => $team->id]);
        $team->users()->attach($viewer, ['role' => 'viewer']);

        foreach ([$user, $viewer] as $actor) {
            $this->actingAs($actor);
            $page = Livewire::test(CrewDetailPage::class, ['crew' => $crew])->set('activeTab', 'executions');

            foreach ($runs as $run) {
                $page->assertSeeHtml('href="'.route('crews.report', ['execution' => $run->id, 'format' => 'md']).'"')
                    ->assertSeeHtml('href="'.route('crews.report', ['execution' => $run->id, 'format' => 'json']).'"');
            }
            $page->assertSeeHtml('aria-label="Download run report as Markdown"')
                ->assertSeeHtml('aria-label="Download run report as JSON"');
        }
    }
}
