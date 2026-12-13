<?php

namespace Tests\Feature\Livewire;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AgentBudgetSaverFormTest extends TestCase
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
            'config' => [],
            'budget_saver_provider' => 'anthropic',
            'budget_saver_model' => 'claude-haiku-4-5',
            'budget_saver_threshold_pct' => 70,
        ]);
    }

    public function test_start_edit_loads_saver_fields(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->assertSet('editBudgetSaverProvider', 'anthropic')
            ->assertSet('editBudgetSaverModel', 'claude-haiku-4-5')
            ->assertSet('editBudgetSaverThresholdPct', 70);
    }

    public function test_save_stores_and_clears_saver_fields(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->set('editBudgetSaverProvider', 'openai')
            ->set('editBudgetSaverModel', 'gpt-4o-mini')
            ->set('editBudgetSaverThresholdPct', 90)
            ->call('save')
            ->assertHasNoErrors();

        $fresh = $this->agent->fresh();
        $this->assertSame('openai', $fresh->budget_saver_provider);
        $this->assertSame('gpt-4o-mini', $fresh->budget_saver_model);
        $this->assertSame(90, $fresh->budget_saver_threshold_pct);

        Livewire::test(AgentDetailPage::class, ['agent' => $fresh])
            ->call('startEdit')
            ->set('editBudgetSaverProvider', '')
            ->set('editBudgetSaverModel', '')
            ->set('editBudgetSaverThresholdPct', null)
            ->call('save')
            ->assertHasNoErrors();

        $fresh = $this->agent->fresh();
        $this->assertNull($fresh->budget_saver_provider);
        $this->assertNull($fresh->budget_saver_model);
        $this->assertNull($fresh->budget_saver_threshold_pct);
    }

    public function test_invalid_threshold_shows_error(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->set('editBudgetSaverThresholdPct', 101)
            ->call('save')
            ->assertHasErrors(['editBudgetSaverThresholdPct' => 'max']);

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->set('editBudgetSaverThresholdPct', 0)
            ->call('save')
            ->assertHasErrors(['editBudgetSaverThresholdPct' => 'min']);

        $this->assertSame(70, $this->agent->fresh()->budget_saver_threshold_pct);
    }

    public function test_half_filled_pair_shows_error(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->set('editBudgetSaverModel', '')
            ->call('save')
            ->assertHasErrors(['editBudgetSaverModel' => 'required_with']);

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->set('editBudgetSaverProvider', '')
            ->call('save')
            ->assertHasErrors(['editBudgetSaverProvider' => 'required_with']);

        $this->assertSame('claude-haiku-4-5', $this->agent->fresh()->budget_saver_model);
    }
}
