<?php

namespace Tests\Feature\Livewire\Agents;

use App\Domain\Agent\Enums\AgentScope;
use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Livewire\Agents\AgentListPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class AgentListRestoreTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();

        $user = User::factory()->create();
        $this->team = $this->makeTeam($user);
        $this->team->users()->attach($user, ['role' => 'member']);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    private function makeTeam(User $owner): Team
    {
        return Team::create([
            'name' => 'Restore Page Team',
            'slug' => 'restore-page-'.uniqid(),
            'owner_id' => $owner->id,
            'settings' => [],
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function makeAgent(string $name, ?int $deletedDaysAgo = null, array $attributes = []): Agent
    {
        $agent = Agent::factory()->create(array_merge([
            'team_id' => $this->team->id,
            'name' => $name,
            'slug' => str($name)->slug()->toString(),
        ], $attributes));

        if ($deletedDaysAgo !== null) {
            Agent::withoutGlobalScopes()->whereKey($agent->id)
                ->update(['deleted_at' => now()->subDays($deletedDaysAgo)]);
        }

        return $agent;
    }

    /** @return array<string, Agent> */
    private function makeHiddenAgents(): array
    {
        $otherOwner = User::factory()->create();

        return [
            'expired' => $this->makeAgent('Expired Bot', 31),
            'other team' => $this->makeAgent('Foreign Bot', 1, ['team_id' => $this->makeTeam($otherOwner)->id]),
            'team-less' => $this->makeAgent('Platform Bot', 1, ['team_id' => null]),
            'chatbot' => $this->makeAgent('Chatbot Backer', 1, ['config' => ['is_chatbot_agent' => true]]),
            'personal of another user' => $this->makeAgent('Private Bot', 1, [
                'scope' => AgentScope::Personal,
                'owner_user_id' => $otherOwner->id,
            ]),
        ];
    }

    public function test_default_list_hides_deleted_agents(): void
    {
        $this->makeAgent('Live Bot');
        $this->makeAgent('Gone Bot', 1);

        Livewire::test(AgentListPage::class)
            ->assertSee('Live Bot')
            ->assertDontSee('Gone Bot')
            ->assertSeeHtml('aria-pressed="false"');
    }

    public function test_deleted_view_shows_only_restorable_agents_of_the_current_team(): void
    {
        $this->makeAgent('Live Bot');
        $this->makeAgent('Gone Bot', 29);
        $hidden = $this->makeHiddenAgents();

        $component = Livewire::test(AgentListPage::class)
            ->set('showDeleted', true)
            ->assertSee('Gone Bot')
            ->assertSee('1 day left')
            ->assertSeeHtml('aria-label="Restore Gone Bot"')
            ->assertSeeHtml('aria-pressed="true"')
            ->assertDontSee('Live Bot');

        foreach ($hidden as $agent) {
            $component->assertDontSee($agent->name);
        }
    }

    public function test_deleted_view_has_an_empty_state(): void
    {
        Livewire::test(AgentListPage::class)
            ->set('showDeleted', true)
            ->assertSee('No deleted agents to restore.');
    }

    public function test_restore_restores_the_agent_and_redirects_to_it(): void
    {
        $agent = $this->makeAgent('Gone Bot', 5);

        Livewire::test(AgentListPage::class)
            ->set('showDeleted', true)
            ->call('restoreAgent', $agent->id)
            ->assertRedirect(route('agents.show', $agent));

        $fresh = Agent::findOrFail($agent->id);
        $this->assertSame(AgentStatus::Disabled, $fresh->status);
        $this->assertSame('Agent restored. It is disabled and ready for review.', session('message'));
    }

    public function test_restore_returns_404_for_agents_outside_the_view(): void
    {
        $targets = $this->makeHiddenAgents();
        $targets['live'] = $this->makeAgent('Live Bot');

        foreach ($targets as $case => $agent) {
            Livewire::test(AgentListPage::class)
                ->call('restoreAgent', $agent->id)
                ->assertStatus(404);

            $this->assertSame(
                AgentStatus::Active,
                Agent::withoutGlobalScopes()->findOrFail($agent->id)->status,
                $case,
            );
        }

        Livewire::test(AgentListPage::class)
            ->call('restoreAgent', 'not-a-uuid')
            ->assertStatus(404);
    }

    public function test_restore_is_forbidden_without_edit_content(): void
    {
        $agent = $this->makeAgent('Gone Bot', 1);
        Gate::define('edit-content', fn () => false);

        Livewire::test(AgentListPage::class)
            ->set('showDeleted', true)
            ->assertDontSeeHtml('wire:click="restoreAgent')
            ->call('restoreAgent', $agent->id)
            ->assertForbidden();

        $this->assertSoftDeleted('agents', ['id' => $agent->id]);
    }

    public function test_delete_confirmation_mentions_the_restore_window(): void
    {
        $agent = $this->makeAgent('Live Bot');

        Livewire::test(AgentDetailPage::class, ['agent' => $agent])
            ->call('startEdit')
            ->assertSeeHtml('restore it from the Deleted view on the Agents page within 30 days')
            ->assertDontSee('This cannot be undone');
    }

    public function test_delete_confirmation_does_not_promise_a_restore_the_user_cannot_do(): void
    {
        $agents = [
            $this->makeAgent('Chatbot Backer', null, ['config' => ['is_chatbot_agent' => true]]),
            $this->makeAgent('Private Bot', null, [
                'scope' => AgentScope::Personal,
                'owner_user_id' => User::factory()->create()->id,
            ]),
        ];

        foreach ($agents as $agent) {
            Livewire::test(AgentDetailPage::class, ['agent' => $agent])
                ->call('startEdit')
                ->assertSeeHtml('You will not be able to restore it.')
                ->assertDontSee('restore it from the Deleted view');
        }
    }
}
