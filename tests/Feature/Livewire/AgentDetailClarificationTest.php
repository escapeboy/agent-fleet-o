<?php

namespace Tests\Feature\Livewire;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AgentDetailClarificationTest extends TestCase
{
    use RefreshDatabase;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $team->id]);
        $this->actingAs($user);
        $this->agent = Agent::factory()->create([
            'team_id' => $team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'config' => ['clarification_threshold' => 0.6],
        ]);
    }

    public function test_form_shows_the_stored_switch(): void
    {
        $this->agent->update(['config' => ['clarification_detection_enabled' => true]]);

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent->fresh()])
            ->call('startEdit')
            ->assertSet('editAskQuestions', true)
            ->assertSee('Ask clarifying questions')
            ->assertSee('only in playbook and workflow steps');
    }

    public function test_save_adds_and_removes_the_key_keeping_other_config(): void
    {
        $page = Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->assertSet('editAskQuestions', false)
            ->set('editAskQuestions', true)
            ->call('save')
            ->assertHasNoErrors();

        $config = $this->agent->fresh()->config;
        $this->assertTrue($config['clarification_detection_enabled']);
        $this->assertSame(0.6, $config['clarification_threshold']);

        $page->call('startEdit')
            ->set('editAskQuestions', false)
            ->call('save')
            ->assertHasNoErrors();

        $config = $this->agent->fresh()->config;
        $this->assertArrayNotHasKey('clarification_detection_enabled', $config);
        $this->assertSame(0.6, $config['clarification_threshold']);
    }
}
