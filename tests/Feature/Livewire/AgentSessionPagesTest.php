<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire;

use App\Domain\AgentSession\Actions\AppendSessionEventAction;
use App\Domain\AgentSession\Enums\AgentSessionEventKind;
use App\Domain\AgentSession\Enums\AgentSessionStatus;
use App\Domain\AgentSession\Models\AgentSession;
use App\Domain\Shared\Models\Team;
use App\Livewire\AgentSessions\AgentSessionDetailPage;
use App\Livewire\AgentSessions\AgentSessionListPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class AgentSessionPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Agent Session Test',
            'slug' => 'agent-session-test',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
    }

    private function makeSession(Team $team, AgentSessionStatus $status = AgentSessionStatus::Active): AgentSession
    {
        return AgentSession::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'status' => $status,
            'started_at' => now(),
            'last_heartbeat_at' => now(),
        ]);
    }

    public function test_list_shows_only_current_team_sessions(): void
    {
        $mine = $this->makeSession($this->team);

        $otherUser = User::factory()->create();
        $otherTeam = Team::create([
            'name' => 'Other Team',
            'slug' => 'other-agent-session-team',
            'owner_id' => $otherUser->id,
            'settings' => [],
        ]);
        $theirs = $this->makeSession($otherTeam);

        Livewire::test(AgentSessionListPage::class)
            ->assertSee($mine->id)
            ->assertDontSee($theirs->id);
    }

    public function test_unauthorized_wake_aborts(): void
    {
        $session = $this->makeSession($this->team, AgentSessionStatus::Sleeping);

        // Deny the per-action gate to prove wake() authorizes on the action,
        // not only on mount(). Livewire renders the AuthorizationException as a 403.
        Gate::define('edit-content', fn () => false);

        Livewire::test(AgentSessionDetailPage::class, ['agentSession' => $session->id])
            ->call('wake')
            ->assertForbidden();

        $session->refresh();
        $this->assertSame(AgentSessionStatus::Sleeping, $session->status);
    }

    public function test_unauthorized_fork_aborts(): void
    {
        $session = $this->makeSession($this->team);
        $this->appendNotes($session, 2);

        Gate::define('edit-content', fn () => false);

        Livewire::test(AgentSessionDetailPage::class, ['agentSession' => $session->id])
            ->set('forkAtSeq', 1)
            ->call('fork')
            ->assertForbidden();

        $this->assertSame(0, AgentSession::withoutGlobalScopes()
            ->where('parent_session_id', $session->id)->count());
    }

    public function test_fork_creates_a_child_and_redirects_to_it(): void
    {
        $session = $this->makeSession($this->team);
        $this->appendNotes($session, 3);

        Livewire::test(AgentSessionDetailPage::class, ['agentSession' => $session->id])
            ->call('openForkModal')
            ->assertSet('forkAtSeq', 3)
            ->set('forkAtSeq', 2)
            ->call('fork')
            ->assertHasNoErrors();

        $child = AgentSession::withoutGlobalScopes()
            ->where('parent_session_id', $session->id)->firstOrFail();

        $this->assertSame(2, $child->forked_at_seq);
        $this->assertSame(AgentSessionStatus::Pending, $child->status);
        $this->assertSame($this->team->id, $child->team_id);

        // The child's page renders the lineage block pointing back at the parent,
        // and the parent's page lists the child.
        Livewire::test(AgentSessionDetailPage::class, ['agentSession' => $child->id])
            ->assertSee('Lineage')
            ->assertSee($session->id);

        Livewire::test(AgentSessionDetailPage::class, ['agentSession' => $session->id])
            ->assertSee('Forks of this session')
            ->assertSee($child->id);
    }

    public function test_fork_surfaces_an_out_of_range_seq_as_a_field_error(): void
    {
        $session = $this->makeSession($this->team);
        $this->appendNotes($session, 2);

        Livewire::test(AgentSessionDetailPage::class, ['agentSession' => $session->id])
            ->set('forkAtSeq', 99)
            ->call('fork')
            ->assertHasErrors('forkAtSeq');

        $this->assertSame(0, AgentSession::withoutGlobalScopes()
            ->where('parent_session_id', $session->id)->count());
    }

    public function test_detail_page_downloads_session_export(): void
    {
        $session = $this->makeSession($this->team);
        $this->appendNotes($session, 2);

        $component = Livewire::test(AgentSessionDetailPage::class, ['agentSession' => $session->id])
            ->assertSee('Download JSON')
            ->call('downloadExport');

        $download = $component->effects['download'] ?? null;
        $this->assertIsArray($download);
        $this->assertStringStartsWith('agent-session-', $download['name']);
        $this->assertStringEndsWith('.json', $download['name']);

        $decoded = json_decode((string) base64_decode($download['content']), true);
        $this->assertIsArray($decoded);
        $this->assertSame($session->id, $decoded['session']['id']);
        $this->assertSame([1, 2], array_column($decoded['events'], 'seq'));
    }

    private function appendNotes(AgentSession $session, int $count): void
    {
        $append = app(AppendSessionEventAction::class);
        for ($i = 1; $i <= $count; $i++) {
            $append->execute($session, AgentSessionEventKind::Note, ['step' => $i]);
        }
    }
}
