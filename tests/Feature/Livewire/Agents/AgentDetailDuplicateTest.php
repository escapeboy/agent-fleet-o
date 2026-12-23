<?php

namespace Tests\Feature\Livewire\Agents;

use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Models\Tool;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class AgentDetailDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'Duplicate Page Team',
            'slug' => 'duplicate-page-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $team->id]);
        $this->actingAs($user);

        $this->agent = Agent::factory()->create(['team_id' => $team->id, 'name' => 'Sales Bot', 'slug' => 'sales-bot']);
        $this->agent->tools()->attach(Tool::factory()->create(['team_id' => $team->id])->id);
    }

    public function test_page_shows_the_duplicate_button(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->assertSeeHtml('wire:click="duplicateAgent"')
            ->assertSeeHtml('aria-label="Duplicate Agent"');
    }

    public function test_duplicate_creates_one_disabled_copy_and_redirects_to_it(): void
    {
        $component = Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('duplicateAgent');

        $clone = Agent::where('id', '!=', $this->agent->id)->sole();
        $this->assertSame(AgentStatus::Disabled, $clone->status);
        $this->assertSame(1, DB::table('agent_tool')->where('agent_id', $clone->id)->count());
        $component->assertRedirect(route('agents.show', $clone));
    }

    public function test_duplicate_is_forbidden_without_edit_content(): void
    {
        Gate::define('edit-content', fn () => false);

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('duplicateAgent')
            ->assertForbidden();

        $this->assertSame(1, Agent::count());
    }
}
