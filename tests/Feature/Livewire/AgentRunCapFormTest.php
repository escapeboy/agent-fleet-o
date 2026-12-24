<?php

namespace Tests\Feature\Livewire;

use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Services\BudgetCapPermission;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AgentRunCapFormTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Run Cap Form Team',
            'slug' => 'run-cap-form-'.uniqid(),
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
        $this->team->users()->attach($this->member->id, ['role' => 'member']);
        foreach ([$this->owner, $this->member] as $user) {
            $user->update(['current_team_id' => $this->team->id]);
        }
    }

    public function test_owner_saves_cap_and_window(): void
    {
        $agent = $this->agent();
        $this->actingAs($this->owner);

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->call('startEdit')
            ->set('editRunCap', 20)
            ->set('editRunCapWindowHours', 168)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(20, $this->fresh($agent)->run_cap);
        $this->assertSame(168, $this->fresh($agent)->run_cap_window_hours);
    }

    public function test_member_cannot_change_the_cap(): void
    {
        $agent = $this->agent(['run_cap' => 5]);
        $this->actingAs($this->member);

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->call('startEdit')
            ->set('editName', 'Should Not Save')
            ->set('editRunCap', 500)
            ->call('save')
            ->assertHasErrors(['editRunCap' => BudgetCapPermission::DENIED_MESSAGE]);

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->call('startEdit')
            ->set('editRunCapWindowHours', 72)
            ->call('save')
            ->assertHasErrors(['editRunCap' => BudgetCapPermission::DENIED_MESSAGE]);

        $fresh = $this->fresh($agent);
        $this->assertSame(5, $fresh->run_cap);
        $this->assertNull($fresh->run_cap_window_hours);
        $this->assertNotSame('Should Not Save', $fresh->name);
    }

    public function test_member_can_rename_with_the_cap_untouched(): void
    {
        $agent = $this->agent(['run_cap' => 5]);
        $this->actingAs($this->member);

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->call('startEdit')
            ->set('editName', 'Renamed Agent')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Renamed Agent', $this->fresh($agent)->name);
        $this->assertSame(5, $this->fresh($agent)->run_cap);
    }

    public function test_page_shows_used_and_allowed_runs(): void
    {
        $agent = $this->agent(['run_cap' => 5, 'run_window_count' => 3, 'run_window_started_at' => now()]);
        $this->actingAs($this->owner);

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->assertSee('3 / 5 runs used')
            ->assertSee('Run cap resets');
    }

    /** @param  array<string, mixed>  $attributes */
    private function agent(array $attributes = []): Agent
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $agent->forceFill($attributes)->save();

        return $agent;
    }

    private function fresh(Agent $agent): Agent
    {
        return Agent::withoutGlobalScopes()->findOrFail($agent->id);
    }
}
