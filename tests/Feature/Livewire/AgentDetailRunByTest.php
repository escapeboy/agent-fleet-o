<?php

namespace Tests\Feature\Livewire;

use App\Domain\Agent\Jobs\ExecuteAgentHeartbeatJob;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class AgentDetailRunByTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['name' => 'Rita Runner']);
        $team = Team::create([
            'name' => 'T',
            'slug' => 't-'.uniqid(),
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $team->id]);
        $this->actingAs($this->user);
        $this->agent = Agent::factory()->create([
            'team_id' => $team->id,
            'heartbeat_definition' => ['cron' => '0 * * * *', 'prompt' => 'Check in.', 'enabled' => true],
        ]);
    }

    public function test_run_heartbeat_now_dispatches_job_with_current_user(): void
    {
        Queue::fake();

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('runHeartbeatNow');

        $userId = $this->user->id;
        Queue::assertPushed(
            ExecuteAgentHeartbeatJob::class,
            fn (ExecuteAgentHeartbeatJob $job) => $job->triggeredByUserId === $userId
                && $job->agentId === $this->agent->id,
        );
    }

    public function test_executions_tab_shows_run_by_name_and_system(): void
    {
        AgentExecution::create([
            'agent_id' => $this->agent->id,
            'team_id' => $this->agent->team_id,
            'triggered_by_user_id' => $this->user->id,
            'status' => 'completed',
            'duration_ms' => 10,
            'cost_credits' => 0,
        ]);
        AgentExecution::create([
            'agent_id' => $this->agent->id,
            'team_id' => $this->agent->team_id,
            'status' => 'completed',
            'duration_ms' => 10,
            'cost_credits' => 0,
        ]);

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->set('activeTab', 'executions')
            ->assertSeeHtml('>Run by</th>')
            ->assertSeeHtml('<td class="px-6 py-4 text-sm text-gray-500">Rita Runner</td>')
            ->assertSeeHtml('<td class="px-6 py-4 text-sm text-gray-500">System</td>');
    }
}
