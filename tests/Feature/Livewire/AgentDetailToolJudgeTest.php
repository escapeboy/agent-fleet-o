<?php

namespace Tests\Feature\Livewire;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AgentDetailToolJudgeTest extends TestCase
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
        $this->agent = Agent::factory()->create([
            'team_id' => $team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'config' => ['reasoning_effort' => 'high'],
        ]);
    }

    public function test_form_shows_the_stored_mode_and_the_hint(): void
    {
        $this->agent->update(['config' => ['tool_judge' => 'block']]);

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent->fresh()])
            ->call('startEdit')
            ->assertSet('editToolJudge', 'block')
            ->assertSee('Ask a person')
            ->assertSee('not Claude Code or other CLI runs')
            ->assertSee('adds a model call')
            ->assertSee('held or blocked when the judge cannot be reached');
    }

    public function test_save_stores_and_removes_the_key_keeping_other_config(): void
    {
        $page = Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->assertSet('editToolJudge', '')
            ->set('editToolJudge', 'approval')
            ->call('save')
            ->assertHasNoErrors();

        $config = $this->agent->fresh()->config;
        $this->assertSame('approval', $config['tool_judge']);
        $this->assertSame('high', $config['reasoning_effort']);

        $page->call('startEdit')
            ->set('editToolJudge', '')
            ->call('save')
            ->assertHasNoErrors();

        $config = $this->agent->fresh()->config;
        $this->assertArrayNotHasKey('tool_judge', $config);
        $this->assertSame('high', $config['reasoning_effort']);
    }

    public function test_invalid_value_gives_a_validation_error(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->set('editToolJudge', 'always')
            ->call('save')
            ->assertHasErrors(['editToolJudge']);

        $this->assertSame(['reasoning_effort' => 'high'], $this->agent->fresh()->config);
    }
}
