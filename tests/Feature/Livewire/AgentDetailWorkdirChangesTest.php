<?php

namespace Tests\Feature\Livewire;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AgentDetailWorkdirChangesTest extends TestCase
{
    use RefreshDatabase;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'T',
            'slug' => 't-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $team->id]);
        $this->actingAs($user);
        $this->agent = Agent::factory()->create(['team_id' => $team->id]);
    }

    public function test_executions_tab_lists_changed_files_and_commits(): void
    {
        AgentExecution::create([
            'agent_id' => $this->agent->id,
            'team_id' => $this->agent->team_id,
            'status' => 'completed',
            'duration_ms' => 10,
            'cost_credits' => 0,
            'workdir_changes' => [
                'changed_files' => [
                    ['path' => 'src/app.php', 'source' => 'commit'],
                    ['path' => 'notes.md', 'source' => 'worktree'],
                ],
                'new_commits' => ['abcdef1234567890'],
                'changed_files_truncated' => true,
            ],
        ]);

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->set('activeTab', 'executions')
            ->assertSee('2 files changed')
            ->assertSee('src/app.php')
            ->assertSee('notes.md')
            ->assertSee('commit')
            ->assertSee('worktree')
            ->assertSee('abcdef1')
            ->assertDontSee('abcdef12')
            ->assertSee('(list truncated)');
    }

    public function test_execution_without_changes_shows_no_block(): void
    {
        AgentExecution::create([
            'agent_id' => $this->agent->id,
            'team_id' => $this->agent->team_id,
            'status' => 'completed',
            'duration_ms' => 10,
            'cost_credits' => 0,
        ]);

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->set('activeTab', 'executions')
            ->assertDontSee('changed');
    }
}
