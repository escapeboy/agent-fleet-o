<?php

namespace App\Livewire\Crews;

use App\Domain\Budget\Services\BudgetCapPermission;
use App\Domain\Crew\Actions\AddCrewExecutionNoteAction;
use App\Domain\Crew\Actions\PauseCrewExecutionAction;
use App\Domain\Crew\Actions\ResumeCrewExecutionAction;
use App\Domain\Crew\Actions\ResumeFailedCrewExecutionAction;
use App\Domain\Crew\Actions\TerminateCrewExecutionAction;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Models\CrewChatMessage;
use App\Domain\Crew\Models\CrewExecution;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Attributes\Reactive;
use Livewire\Component;

class CrewExecutionPanel extends Component
{
    #[Reactive]
    public string $executionId;

    public string $newRunCap = '';

    public string $note = '';

    public function terminateExecution(TerminateCrewExecutionAction $action): void
    {
        Gate::authorize('edit-content');

        $this->transitionExecution($action->execute(...));
    }

    public function pauseExecution(PauseCrewExecutionAction $action): void
    {
        Gate::authorize('edit-content');

        $this->transitionExecution($action->execute(...));
    }

    public function resumeExecution(ResumeCrewExecutionAction $action): void
    {
        Gate::authorize('edit-content');

        $this->transitionExecution($action->execute(...));
    }

    public function resumeFailedExecution(ResumeFailedCrewExecutionAction $action): void
    {
        Gate::authorize('edit-content');

        $this->transitionExecution($action->execute(...));
    }

    public function raiseCapAndResume(ResumeFailedCrewExecutionAction $action): void
    {
        Gate::authorize('edit-content');

        $execution = CrewExecution::query()->find($this->executionId);

        if (! $execution) {
            return;
        }

        if (! BudgetCapPermission::canChange(auth()->user(), $execution->team_id)) {
            $this->addError('newRunCap', BudgetCapPermission::DENIED_MESSAGE);

            return;
        }

        // The upper bound is the limit of a PostgreSQL integer column.
        $this->validate(['newRunCap' => 'required|integer|min:1|max:2147483647'], attributes: ['newRunCap' => 'new cap']);

        try {
            $action->execute($execution, (int) $this->newRunCap, auth()->user());
        } catch (InvalidCrewExecutionStateException|AuthorizationException $e) {
            $this->addError('newRunCap', $e->getMessage());

            return;
        }

        $this->reset('newRunCap');
    }

    public function addNote(AddCrewExecutionNoteAction $action): void
    {
        Gate::authorize('edit-content');

        $execution = CrewExecution::query()->find($this->executionId);

        if (! $execution) {
            return;
        }

        $this->note = trim($this->note);
        $this->validate(['note' => 'required|string|max:'.AddCrewExecutionNoteAction::MAX_LENGTH]);

        try {
            $action->execute($execution, $this->note, auth()->user());
        } catch (InvalidCrewExecutionStateException|InvalidArgumentException $e) {
            $this->addError('note', $e->getMessage());

            return;
        }

        $this->reset('note');
    }

    /**
     * Runs a status transition on this team's execution. Callers must authorize first.
     * TeamScope resolves another team's executionId to null. A state exception means
     * the status changed since the last poll, so it is ignored and the re-render
     * shows the current status.
     *
     * @param  callable(CrewExecution): CrewExecution  $transition
     */
    private function transitionExecution(callable $transition): void
    {
        $execution = CrewExecution::query()->find($this->executionId);

        if (! $execution) {
            return;
        }

        try {
            $transition($execution);
        } catch (InvalidCrewExecutionStateException) {
        }
    }

    public function render()
    {
        $canEdit = Gate::allows('edit-content');

        $execution = CrewExecution::query()
            ->withCount('artifacts')
            ->with(['taskExecutions' => fn ($q) => $q->orderBy('sort_order'), 'taskExecutions.agent', 'chatMessages'])
            ->find($this->executionId);

        if (! $execution) {
            return view('livewire.crews.crew-execution-panel', [
                'execution' => null,
                'tasks' => collect(),
                'progress' => 0,
                'canEdit' => $canEdit,
                'canAddNote' => false,
                'operatorNotes' => collect(),
            ]);
        }

        $tasks = $execution->taskExecutions;
        $total = $tasks->count();
        $validated = $tasks->filter(fn ($t) => $t->isValidated())->count();
        $progress = $total > 0 ? round(($validated / $total) * 100) : 0;

        $chatMessages = $execution->chatMessages ?? collect();
        $isChatRoom = ($execution->config_snapshot['process_type'] ?? '') === 'chat_room';
        $canResumeFailed = ResumeFailedCrewExecutionAction::canResume($execution);
        $canRaiseCap = ResumeFailedCrewExecutionAction::canRaiseCapAndResume($execution)
            && BudgetCapPermission::canChange(auth()->user(), $execution->team_id);

        return view('livewire.crews.crew-execution-panel', [
            'execution' => $execution,
            'tasks' => $tasks,
            'progress' => $progress,
            'validatedCount' => $validated,
            'runningCount' => $tasks->filter(fn ($t) => $t->status->isActive())->count(),
            'failedCount' => $tasks->filter(fn ($t) => $t->status === CrewTaskStatus::QaFailed || $t->status === CrewTaskStatus::Failed)->count(),
            'chatMessages' => $chatMessages,
            'isChatRoom' => $isChatRoom,
            'canResumeFailed' => $canResumeFailed,
            'canRaiseCap' => $canRaiseCap,
            'canEdit' => $canEdit,
            'canAddNote' => AddCrewExecutionNoteAction::canAddNote($execution),
            'operatorNotes' => $chatMessages
                ->where('role', CrewChatMessage::ROLE_OPERATOR)
                ->sortBy([['created_at', 'asc'], ['id', 'asc']])
                ->values(),
        ]);
    }
}
