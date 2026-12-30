<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CrewDetailPage;
use App\Livewire\Crews\CrewExecutionPanel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CrewRunWorkdirChangesTest extends TestCase
{
    use RefreshDatabase;

    private const SHA = 'abcdef1234567890abcdef1234567890abcdef12';

    private Team $team;

    private Crew $crew;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);

        $this->agent = Agent::factory()->for($this->team)->create();
        $this->crew = Crew::factory()->for($this->team)->create([
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);
    }

    public function test_panel_shows_the_changes_of_an_active_run(): void
    {
        $execution = $this->makeRun(CrewExecutionStatus::Executing);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->assertSee('2 files changed · 1 commit')
            ->assertSee('src/first.php')
            ->assertSee('src/second.php')
            ->assertSee('worktree')
            ->assertSee('abcdef1')
            ->assertDontSee(self::SHA)
            ->assertSee('(list truncated)')
            ->assertSeeHtml('wire:ignore.self')
            ->assertSeeInOrder(['Changing task', 'src/first.php', 'Quiet task']);
    }

    public function test_detail_page_shows_the_changes_of_finished_runs(): void
    {
        foreach ([CrewExecutionStatus::Completed, CrewExecutionStatus::Failed] as $status) {
            CrewExecution::query()->delete();
            $this->makeRun($status);

            Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
                ->set('activeTab', 'executions')
                ->assertSee('2 files changed · 1 commit')
                ->assertSee('src/first.php')
                ->assertSee('commit')
                ->assertSee('abcdef1')
                ->assertSee('(list truncated)')
                // No slash here: after set() the ordered check reads the JSON-escaped response.
                ->assertSeeInOrder(['Changing task', 'first.php', 'Quiet task']);
        }
    }

    public function test_paths_are_escaped_and_tasks_without_changes_show_nothing(): void
    {
        $execution = $this->makeRun(CrewExecutionStatus::Executing, [
            'changed_files' => [['path' => '<b>bold</b>.txt', 'source' => 'worktree']],
            'new_commits' => [],
        ]);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->assertSee('1 file changed')
            ->assertSee('<b>bold</b>.txt')
            ->assertDontSeeHtml('<b>bold</b>')
            ->assertDontSee('(list truncated)');

        $empty = $this->makeRun(CrewExecutionStatus::Executing, null);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $empty->id])
            ->assertDontSee('files changed')
            ->assertDontSeeHtml('<details');
    }

    /**
     * @param  array<string, mixed>|null|false  $changes
     */
    private function makeRun(CrewExecutionStatus $status, array|null|false $changes = false): CrewExecution
    {
        $execution = CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'goal' => 'Show the changes',
            'status' => $status,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);

        if ($changes === false) {
            $changes = [
                'changed_files' => [
                    ['path' => 'src/first.php', 'source' => 'commit'],
                    ['path' => 'src/second.php', 'source' => 'worktree'],
                ],
                'new_commits' => [self::SHA],
                'changed_files_truncated' => true,
            ];
        }

        foreach ([['Changing task', $changes], ['Quiet task', null]] as $order => [$title, $taskChanges]) {
            CrewTaskExecution::create([
                'crew_execution_id' => $execution->id,
                'agent_id' => $this->agent->id,
                'title' => $title,
                'description' => 'Work',
                'status' => CrewTaskStatus::Failed,
                'input_context' => [],
                'depends_on' => [],
                'attempt_number' => 1,
                'max_attempts' => 3,
                'sort_order' => $order,
                'workdir_changes' => $taskChanges,
            ]);
        }

        return $execution;
    }
}
