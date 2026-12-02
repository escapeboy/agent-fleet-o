<?php

namespace Tests\Feature\Livewire\Agents;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Livewire\Agents\AgentListPage;
use App\Livewire\Agents\CreateAgentForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AgentOwnerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $member;

    private User $outsider;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['name' => 'Olga Owner']);
        $this->member = User::factory()->create(['name' => 'Mia Member']);
        $this->outsider = User::factory()->create(['name' => 'Otto Outsider']);

        $this->team = Team::create([
            'name' => 'Owner Team',
            'slug' => 'owner-team-'.uniqid(),
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->user->id, ['role' => 'owner']);
        $this->team->users()->attach($this->member->id, ['role' => 'member']);

        $otherTeam = Team::create([
            'name' => 'Other Team',
            'slug' => 'other-team-'.uniqid(),
            'owner_id' => $this->outsider->id,
            'settings' => [],
        ]);
        $otherTeam->users()->attach($this->outsider->id, ['role' => 'owner']);

        $this->user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->user);
    }

    public function test_detail_save_sets_owner_to_team_member(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id]);

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->call('startEdit')
            ->set('editOwnerUserId', $this->member->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($this->member->id, $agent->fresh()->owner_user_id);
    }

    public function test_detail_save_rejects_non_member_owner(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id, 'owner_user_id' => $this->member->id]);

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->call('startEdit')
            ->set('editOwnerUserId', $this->outsider->id)
            ->call('save')
            ->assertHasErrors('editOwnerUserId');

        $this->assertSame($this->member->id, $agent->fresh()->owner_user_id);
    }

    public function test_detail_save_keeps_former_member_owner_without_blocking_other_edits(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id, 'owner_user_id' => $this->member->id]);
        $this->team->users()->detach($this->member->id);

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->call('startEdit')
            ->set('editName', 'Renamed Agent')
            ->call('save')
            ->assertHasNoErrors();

        $fresh = $agent->fresh();
        $this->assertSame('Renamed Agent', $fresh->name);
        $this->assertSame($this->member->id, $fresh->owner_user_id);
    }

    public function test_detail_save_with_empty_owner_clears_it(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id, 'owner_user_id' => $this->member->id]);

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->call('startEdit')
            ->assertSet('editOwnerUserId', $this->member->id)
            ->set('editOwnerUserId', '')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull($agent->fresh()->owner_user_id);
    }

    public function test_detail_save_does_not_change_personal_agent_owner(): void
    {
        $agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'scope' => 'personal',
            'owner_user_id' => $this->user->id,
        ]);

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->call('startEdit')
            ->set('editOwnerUserId', $this->member->id)
            ->call('save');

        $this->assertSame($this->user->id, $agent->fresh()->owner_user_id);
    }

    public function test_detail_page_shows_owner_name(): void
    {
        $owned = Agent::factory()->create(['team_id' => $this->team->id, 'owner_user_id' => $this->user->id]);
        $unowned = Agent::factory()->create(['team_id' => $this->team->id, 'owner_user_id' => null]);

        Livewire::test(AgentDetailPage::class, ['agent' => $owned])
            ->assertSee('Owner')
            ->assertSee('Olga Owner');

        Livewire::test(AgentDetailPage::class, ['agent' => $unowned])
            ->assertSee('Unassigned');
    }

    public function test_create_form_sets_owner(): void
    {
        Livewire::test(CreateAgentForm::class)
            ->set('name', 'Owned Agent')
            ->set('role', 'Researcher')
            ->set('goal', 'Find things')
            ->set('ownerUserId', $this->member->id)
            ->call('save')
            ->assertHasNoErrors();

        $agent = Agent::withoutGlobalScopes()->where('name', 'Owned Agent')->first();
        $this->assertNotNull($agent);
        $this->assertSame($this->member->id, $agent->owner_user_id);
    }

    public function test_create_form_rejects_non_member_owner(): void
    {
        Livewire::test(CreateAgentForm::class)
            ->set('name', 'Outsider Agent')
            ->set('role', 'Researcher')
            ->set('goal', 'Find things')
            ->set('ownerUserId', $this->outsider->id)
            ->call('save')
            ->assertHasErrors('ownerUserId');

        $this->assertFalse(Agent::withoutGlobalScopes()->where('name', 'Outsider Agent')->exists());
    }

    public function test_list_shows_owner_and_filters_by_owner(): void
    {
        Agent::factory()->create(['team_id' => $this->team->id, 'name' => 'Alpha Agent', 'owner_user_id' => $this->user->id]);
        Agent::factory()->create(['team_id' => $this->team->id, 'name' => 'Bravo Agent', 'owner_user_id' => $this->member->id]);
        Agent::factory()->create(['team_id' => $this->team->id, 'name' => 'Charlie Agent', 'owner_user_id' => null]);

        Livewire::test(AgentListPage::class)
            ->assertSee('Alpha Agent')
            ->assertSee('Bravo Agent')
            ->assertSee('Charlie Agent')
            ->assertSee('Olga Owner')
            ->assertSee('Mia Member')
            ->set('ownerFilter', $this->user->id)
            ->assertSee('Alpha Agent')
            ->assertDontSee('Bravo Agent')
            ->assertDontSee('Charlie Agent')
            ->set('ownerFilter', 'unassigned')
            ->assertSee('Charlie Agent')
            ->assertDontSee('Alpha Agent')
            ->assertDontSee('Bravo Agent')
            ->set('ownerFilter', 'mine')
            ->assertSee('Alpha Agent')
            ->assertDontSee('Bravo Agent')
            ->assertDontSee('Charlie Agent');
    }

    public function test_list_ignores_non_uuid_owner_filter(): void
    {
        Agent::factory()->create(['team_id' => $this->team->id, 'name' => 'Alpha Agent', 'owner_user_id' => $this->user->id]);
        Agent::factory()->create(['team_id' => $this->team->id, 'name' => 'Charlie Agent', 'owner_user_id' => null]);

        Livewire::withQueryParams(['ownerFilter' => 'not-a-uuid'])
            ->test(AgentListPage::class)
            ->assertSet('ownerFilter', '')
            ->assertSee('Alpha Agent')
            ->assertSee('Charlie Agent');
    }
}
