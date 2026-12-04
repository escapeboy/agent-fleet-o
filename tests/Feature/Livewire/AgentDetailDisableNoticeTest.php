<?php

namespace Tests\Feature\Livewire;

use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AgentDetailDisableNoticeTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Disable Notice Team',
            'slug' => 'disable-notice-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    private function makeAgent(AgentStatus $status): Agent
    {
        return Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'status' => $status,
        ]);
    }

    public function test_active_agent_shows_disable_explanation_without_notice(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->makeAgent(AgentStatus::Active)])
            ->assertSee('Disabling refuses new runs of this agent started from the API, MCP, workflow steps, schedules and crew tasks.')
            ->assertSee('It does not stop the agent acting as a crew coordinator or QA reviewer, or answering streamed chatbot replies.')
            ->assertDontSee('refuses every new run')
            ->assertDontSee('This agent is disabled: new runs are refused.');
    }

    public function test_disabled_agent_shows_refusal_notice(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->makeAgent(AgentStatus::Disabled)])
            ->assertSee('Disabling refuses new runs of this agent')
            ->assertSee('This agent is disabled: new runs are refused.');
    }
}
