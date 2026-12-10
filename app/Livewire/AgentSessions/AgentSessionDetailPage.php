<?php

namespace App\Livewire\AgentSessions;

use App\Domain\AgentSession\Actions\CancelAgentSessionAction;
use App\Domain\AgentSession\Actions\ExportAgentSessionAction;
use App\Domain\AgentSession\Actions\ForkAgentSessionAction;
use App\Domain\AgentSession\Actions\ReplayAgentSessionAction;
use App\Domain\AgentSession\Actions\WakeAgentSessionAction;
use App\Domain\AgentSession\Models\AgentSession;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @property-read AgentSession $session Resolved by the #[Computed] session() method
 */
class AgentSessionDetailPage extends Component
{
    public string $sessionId;

    public bool $showCancelConfirm = false;

    public bool $showForkModal = false;

    public ?int $forkAtSeq = null;

    public function mount(string $agentSession): void
    {
        // Route-model binding is avoided on purpose: a `public AgentSession`
        // property bound via `mount(AgentSession)` triggers a 22P02 cast error
        // when Livewire rehydrates the UUID. Resolve through a computed prop.
        $this->sessionId = $agentSession;

        // 404 if the session is outside the current team (TeamScope applies).
        abort_unless(AgentSession::whereKey($agentSession)->exists(), 404);
    }

    #[Computed]
    public function session(): AgentSession
    {
        return AgentSession::query()
            ->with('agent')
            ->withCount('events')
            ->findOrFail($this->sessionId);
    }

    public function wake(): void
    {
        Gate::authorize('edit-content');

        app(WakeAgentSessionAction::class)->execute(session: $this->session);

        unset($this->session);
        session()->flash('message', 'Session woken — recent context rehydrated.');
    }

    /**
     * Read-only JSON export of the session for review and incident
     * investigation. The computed session() goes through TeamScope, so a
     * session outside the current team 404s.
     */
    public function downloadExport(): StreamedResponse
    {
        $session = $this->session;
        $json = json_encode(
            app(ExportAgentSessionAction::class)->execute($session),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        return response()->streamDownload(function () use ($json): void {
            echo $json;
        }, "agent-session-{$session->id}.json", ['Content-Type' => 'application/json']);
    }

    public function openForkModal(): void
    {
        $this->forkAtSeq = $this->session->lastSeq() ?: null;
        $this->showForkModal = true;
    }

    public function fork(): void
    {
        Gate::authorize('edit-content');

        try {
            $result = app(ForkAgentSessionAction::class)->execute(
                source: $this->session,
                atSeq: $this->forkAtSeq,
                note: 'Forked from admin panel',
            );
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->addError('forkAtSeq', $e->getMessage());

            return;
        }

        $this->showForkModal = false;
        unset($this->session);
        session()->flash('message', "Forked at seq {$result['forked_at_seq']} — {$result['copied_events']} events copied into the new session.");

        $this->redirectRoute('agent-sessions.show', ['agentSession' => $result['child']->id], navigate: true);
    }

    public function cancel(): void
    {
        Gate::authorize('edit-content');

        app(CancelAgentSessionAction::class)->execute(
            session: $this->session,
            reason: 'Cancelled from admin panel',
        );

        unset($this->session);
        $this->showCancelConfirm = false;
        session()->flash('message', 'Session cancelled.');
    }

    public function render()
    {
        $replay = app(ReplayAgentSessionAction::class)->execute($this->session);

        $events = $this->session->events()
            ->orderByDesc('seq')
            ->limit(500)
            ->get(['seq', 'kind', 'payload', 'created_at']);

        return view('livewire.agent-sessions.agent-session-detail-page', [
            'replay' => $replay,
            'events' => $events,
            'parentSession' => $this->session->parent,
            'forks' => $this->session->forks()->get(['id', 'status', 'forked_at_seq', 'created_at']),
        ])->layout('layouts.app', ['header' => 'Agent Session']);
    }
}
