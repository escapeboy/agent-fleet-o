<?php

namespace Tests\Feature\Livewire\Agents;

use App\Domain\Agent\Actions\RecordAgentConfigRevisionAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentConfigRevision;
use App\Domain\Budget\Services\BudgetCapPermission;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class AgentDetailConfigHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->team = $this->makeTeam($this->owner);
        $this->actingAs($this->owner);
        $this->agent = $this->makeAgent($this->team);
    }

    public function test_history_tab_shows_old_and_new_values_and_never_a_stored_secret(): void
    {
        $this->changeAgent($this->agent, [
            'goal' => 'Brand new goal text',
            'model' => 'brand-new-model',
            'config' => ['api_key' => 'very-private-value-123'],
        ]);

        $this->page()
            ->assertSee('Original goal text')
            ->assertSee('Brand new goal text')
            ->assertSee('original-model')
            ->assertSee('brand-new-model')
            ->assertSee('config: api_key')
            ->assertDontSee('very-private-value-123');
    }

    public function test_confirmation_lists_every_field_that_differs_from_the_current_agent(): void
    {
        $first = $this->changeAgent($this->agent, ['goal' => 'Second goal']);
        $this->changeAgent($this->agent, ['role' => 'Later role']);

        $this->page()
            ->call('confirmRestoreRevision', $first->id)
            ->assertViewHas('restoreRows', fn (array $rows) => array_column($rows, 'label') === ['role', 'goal'])
            ->assertSee('Later role')
            ->assertSeeHtml('wire:click="restoreRevision"');
    }

    public function test_confirming_a_restore_puts_the_old_values_back_and_records_a_rollback(): void
    {
        $revision = $this->changeAgent($this->agent, ['goal' => 'Second goal']);

        $this->page()
            ->call('startEdit')
            ->call('confirmRestoreRevision', $revision->id)
            ->call('restoreRevision')
            ->assertHasNoErrors()
            ->assertSet('editing', false)
            ->assertSet('restoringRevisionId', null);

        $this->assertSame('Original goal text', $this->agent->fresh()->goal);
        $rollback = AgentConfigRevision::where('source', 'rollback')->sole();
        $this->assertSame($revision->id, $rollback->rolled_back_from_revision_id);
        $this->assertSame($this->owner->id, $rollback->created_by);
        $this->assertSame(2, AgentConfigRevision::count());
    }

    public function test_foreign_and_malformed_revision_ids_return_404_and_change_nothing(): void
    {
        $sibling = $this->makeAgent($this->team);
        $siblingRevision = $this->changeAgent($sibling, ['goal' => 'Sibling goal']);

        $otherTeam = $this->makeTeam(User::factory()->create());
        $foreignRevision = $this->changeAgent($this->makeAgent($otherTeam), ['goal' => 'Foreign goal']);
        $this->owner->update(['current_team_id' => $this->team->id]);

        foreach ([$foreignRevision->id, $siblingRevision->id, 'not-a-uuid'] as $id) {
            $this->page()->call('confirmRestoreRevision', $id)->assertStatus(404);
        }

        $this->assertSame('Original goal text', $this->agent->fresh()->goal);
        $this->assertSame(2, AgentConfigRevision::withoutGlobalScopes()->count());
    }

    public function test_viewer_sees_no_restore_button_and_is_forbidden(): void
    {
        $revision = $this->changeAgent($this->agent, ['goal' => 'Second goal']);
        $this->actingAs($this->makeUser('viewer'));

        $this->page()
            ->assertSee('View changes')
            ->assertDontSee('Restore version before this change');
        $this->page()->call('confirmRestoreRevision', $revision->id)->assertForbidden();
        $this->page()->call('restoreRevision')->assertForbidden();

        $this->assertSame('Second goal', $this->agent->fresh()->goal);
    }

    public function test_only_owner_can_restore_a_spending_limit(): void
    {
        $limit = $this->changeAgent($this->agent, ['budget_cap_credits' => 900]);
        $member = $this->makeUser('member');
        $this->actingAs($member);

        $this->page()
            ->call('confirmRestoreRevision', $limit->id)
            ->call('restoreRevision')
            ->assertHasErrors(['restoreRevision' => BudgetCapPermission::DENIED_MESSAGE])
            ->assertSee(BudgetCapPermission::DENIED_MESSAGE);
        $this->assertSame(900, $this->agent->fresh()->budget_cap_credits);

        $this->actingAs($this->owner);
        $this->page()
            ->call('confirmRestoreRevision', $limit->id)
            ->call('restoreRevision')
            ->assertHasNoErrors();
        $this->assertSame(500, $this->agent->fresh()->budget_cap_credits);

        $this->agent = $this->agent->fresh();
        $goal = $this->changeAgent($this->agent, ['goal' => 'Second goal']);
        $this->actingAs($member);
        $this->page()
            ->call('confirmRestoreRevision', $goal->id)
            ->call('restoreRevision')
            ->assertHasNoErrors();
        $this->assertSame('Original goal text', $this->agent->fresh()->goal);
    }

    public function test_member_can_restore_when_the_run_window_only_changes_from_default_to_unset(): void
    {
        $revision = $this->changeAgent($this->agent, ['goal' => 'Second goal']);
        $this->agent->update(['run_cap_window_hours' => 24]);
        $this->actingAs($this->makeUser('member'));

        $this->page()
            ->call('confirmRestoreRevision', $revision->id)
            ->call('restoreRevision')
            ->assertHasNoErrors();
        $this->assertSame('Original goal text', $this->agent->fresh()->goal);

        $this->agent->refresh()->update(['run_cap_window_hours' => 72]);
        $this->page()
            ->call('confirmRestoreRevision', $revision->id)
            ->call('restoreRevision')
            ->assertHasErrors(['restoreRevision' => BudgetCapPermission::DENIED_MESSAGE]);
        $this->assertSame(72, $this->agent->fresh()->run_cap_window_hours);
    }

    public function test_agent_changed_after_opening_the_confirmation_needs_a_second_confirm(): void
    {
        $revision = $this->changeAgent($this->agent, ['goal' => 'Second goal']);
        $page = $this->page()->call('confirmRestoreRevision', $revision->id);

        Agent::findOrFail($this->agent->id)->update(['goal' => 'Changed meanwhile']);

        $page->call('restoreRevision')
            ->assertHasErrors('restoreRevision')
            ->assertSet('restoringRevisionId', $revision->id)
            ->assertSee('Changed meanwhile');
        $this->assertSame('Changed meanwhile', $this->agent->fresh()->goal);
        $this->assertSame(1, AgentConfigRevision::count());

        $page->call('restoreRevision')->assertHasNoErrors();
        $this->assertSame('Original goal text', $this->agent->fresh()->goal);
    }

    public function test_snapshot_equal_to_the_current_values_creates_no_revision(): void
    {
        $revision = $this->changeAgent($this->agent, ['goal' => 'Second goal']);
        $this->agent->update(['goal' => 'Original goal text']);

        $page = $this->page()->call('confirmRestoreRevision', $revision->id);
        $page->assertViewHas('restoreRows', [])
            ->assertDontSeeHtml('wire:click="restoreRevision"');

        $page->call('restoreRevision')
            ->assertSet('restoringRevisionId', null)
            ->assertSee('Nothing to restore');

        $this->assertSame(1, AgentConfigRevision::count());
    }

    private function page(): Testable
    {
        return Livewire::test(AgentDetailPage::class, ['agent' => $this->agent->fresh()])
            ->set('activeTab', 'history');
    }

    private function makeTeam(User $owner): Team
    {
        $team = Team::create([
            'name' => 'Config History Team',
            'slug' => 'config-history-'.uniqid(),
            'owner_id' => $owner->id,
            'settings' => [],
        ]);
        $team->users()->attach($owner->id, ['role' => 'owner']);
        $owner->update(['current_team_id' => $team->id]);

        return $team;
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $this->team->users()->attach($user->id, ['role' => $role]);
        $user->update(['current_team_id' => $this->team->id]);

        return $user;
    }

    private function makeAgent(Team $team): Agent
    {
        // Reload so snapshots hold the column defaults, as for an agent loaded by the page.
        return Agent::factory()->create([
            'team_id' => $team->id,
            'role' => 'Original role',
            'goal' => 'Original goal text',
            'model' => 'original-model',
            'budget_cap_credits' => 500,
            'config' => [],
        ])->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function changeAgent(Agent $agent, array $data): AgentConfigRevision
    {
        $revision = app(RecordAgentConfigRevisionAction::class)->execute($agent, $data, source: 'ui');
        $agent->update($data);

        return $revision;
    }
}
