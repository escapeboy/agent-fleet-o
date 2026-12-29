<?php

namespace App\Domain\Crew\Models;

use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Crew\Actions\NotifyCrewExecutionFailedAction;
use App\Domain\Crew\Enums\CrewBudgetBlockReason;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewExecutionTrustMode;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Project\Actions\SyncProjectRunWithCrewExecutionAction;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Traits\BelongsToTeam;
use App\Domain\Webhook\Listeners\SendWebhookOnCrewExecutionEnded;
use App\Models\Artifact;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CrewExecution extends Model
{
    use BelongsToTeam, HasUuids;

    protected $fillable = [
        'team_id',
        'crew_id',
        'experiment_id',
        'goal',
        'status',
        'task_plan',
        'final_output',
        'config_snapshot',
        'quality_score',
        'coordinator_iterations',
        'total_cost_credits',
        'duration_ms',
        'error_message',
        'error_metadata',
        'delegation_depth',
        'started_at',
        'completed_at',
        'quality_dimensions',
        'trust_mode',
        'max_credits_per_run',
        'stalled_at',
        'recovery_attempts',
    ];

    /** The token is the whole secret of the public link. */
    protected $hidden = [
        'share_token',
    ];

    protected function casts(): array
    {
        return [
            'share_expires_at' => 'datetime',
            'share_config' => 'array',
            'status' => CrewExecutionStatus::class,
            'task_plan' => 'array',
            'final_output' => 'array',
            'config_snapshot' => 'array',
            'quality_score' => 'float',
            'quality_dimensions' => 'array',
            'coordinator_iterations' => 'integer',
            'total_cost_credits' => 'integer',
            'duration_ms' => 'integer',
            'delegation_depth' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'error_metadata' => 'array',
            'trust_mode' => CrewExecutionTrustMode::class,
            'max_credits_per_run' => 'integer',
            'stalled_at' => 'datetime',
            'recovery_attempts' => 'integer',
        ];
    }

    /** True while the run has a public link that has not expired. */
    public function isShared(): bool
    {
        $expiresAt = $this->getAttribute('share_expires_at');

        return $this->getAttribute('share_token') !== null
            && $expiresAt instanceof CarbonInterface
            && $expiresAt->isFuture();
    }

    /**
     * True when this run has a per-run credit cap and its spend has reached it.
     * A null or zero cap never blocks.
     */
    public function runBudgetExceeded(): bool
    {
        $cap = (int) $this->getAttribute('max_credits_per_run');

        return $cap > 0 && (int) $this->getAttribute('total_cost_credits') >= $cap;
    }

    /**
     * True when the run is Terminated in the database. Reads the current status, so a
     * stale model in a long-running job still sees the termination.
     *
     * @phpstan-impure
     */
    public function wasTerminated(): bool
    {
        return self::withoutGlobalScopes()
            ->whereKey($this->getKey())
            ->where('status', CrewExecutionStatus::Terminated->value)
            ->exists();
    }

    /**
     * The budget problem that currently blocks this run's jobs, if any: the linked
     * experiment's spent cap first, then the team's credits.
     */
    public function budgetBlockReason(): ?CrewBudgetBlockReason
    {
        $experimentId = $this->getAttribute('experiment_id');
        $experiment = $experimentId
            ? Experiment::withoutGlobalScopes()->whereKey($experimentId)->first()
            : null;

        if ($experiment?->budgetCapReached()) {
            return CrewBudgetBlockReason::ExperimentBudgetExceeded;
        }

        if (CreditLedger::teamCreditsExhausted((string) $this->getAttribute('team_id'))) {
            return CrewBudgetBlockReason::TeamCreditsExhausted;
        }

        return null;
    }

    /** True when the run failed because the budget check stopped it. */
    public function stoppedByBudgetBlock(): bool
    {
        $metadata = $this->getAttribute('error_metadata');
        $reason = is_array($metadata) ? ($metadata['reason'] ?? null) : null;

        return $this->getAttribute('status') === CrewExecutionStatus::Failed
            && is_string($reason)
            && CrewBudgetBlockReason::tryFrom($reason) !== null;
    }

    /**
     * End the run as Failed because its per-run credit cap was reached.
     * Does nothing when the run already ended.
     */
    public function markRunBudgetExceeded(): void
    {
        $status = $this->getAttribute('status');
        if ($status instanceof CrewExecutionStatus && $status->isTerminal()) {
            return;
        }

        $spent = (int) $this->getAttribute('total_cost_credits');
        $cap = (int) $this->getAttribute('max_credits_per_run');
        $error = "Crew run budget exceeded: spent {$spent} of {$cap} credits.";
        $startedAt = $this->getAttribute('started_at');

        $open = array_filter(CrewExecutionStatus::cases(), fn (CrewExecutionStatus $case) => ! $case->isTerminal());

        // Conditional on the stored status, so a stale model cannot fail the run twice.
        $updated = self::withoutGlobalScopes()
            ->whereKey($this->getKey())
            ->whereIn('status', array_column($open, 'value'))
            ->update([
                'status' => CrewExecutionStatus::Failed->value,
                'error_message' => $error,
                'error_metadata' => json_encode([
                    'reason' => 'run_budget_exceeded',
                    'spent' => $spent,
                    'cap' => $cap,
                ]),
                'completed_at' => now(),
                'duration_ms' => $startedAt instanceof CarbonInterface
                    ? (int) $startedAt->diffInMilliseconds(now())
                    : null,
            ]);

        if ($updated === 0) {
            return;
        }

        $this->refresh();

        activity()
            ->performedOn($this)
            ->withProperties(['error' => $error])
            ->log('crew.execution_failed');

        // The bulk update above fires no model event.
        app(SyncProjectRunWithCrewExecutionAction::class)->execute($this);

        app(NotifyCrewExecutionFailedAction::class)->execute($this);

        app(SendWebhookOnCrewExecutionEnded::class)->send($this);
    }

    /**
     * CrewOrchestrator and CoordinatorDecisionJob end a failed run with a bulk update,
     * which fires no model event, and then refresh the model. An end that first shows up
     * here is passed on to the project run; the sync does nothing when it already knows.
     */
    public function refresh(): static
    {
        $before = $this->getAttribute('status');

        parent::refresh();

        $status = $this->getAttribute('status');
        if ($status !== $before && $status instanceof CrewExecutionStatus && $status->isTerminal()) {
            app(SyncProjectRunWithCrewExecutionAction::class)->execute($this);
        }

        return $this;
    }

    /**
     * The project whose run this execution carries, or null for a standalone run.
     * Its tool, credential and watcher limits apply to the run's agents.
     */
    public function resolveProject(): ?Project
    {
        $projectId = ProjectRun::withoutGlobalScopes()
            ->where('crew_execution_id', $this->getKey())
            ->value('project_id');

        if (! $projectId) {
            return null;
        }

        return Project::withoutGlobalScopes()
            ->where('team_id', $this->getAttribute('team_id'))
            ->find($projectId);
    }

    public function crew(): BelongsTo
    {
        return $this->belongsTo(Crew::class);
    }

    public function experiment(): BelongsTo
    {
        return $this->belongsTo(Experiment::class);
    }

    /** @return HasMany<CrewTaskExecution, $this> */
    public function taskExecutions(): HasMany
    {
        return $this->hasMany(CrewTaskExecution::class)->orderBy('sort_order');
    }

    public function chatMessages(): HasMany
    {
        return $this->hasMany(CrewChatMessage::class)->orderBy('round')->orderBy('created_at');
    }

    /**
     * Notes added by users while the run was open, oldest first.
     *
     * @return HasMany<CrewChatMessage, $this>
     */
    public function operatorNotes(): HasMany
    {
        return $this->hasMany(CrewChatMessage::class)
            ->where('role', CrewChatMessage::ROLE_OPERATOR)
            ->orderBy('created_at')
            ->orderBy('id');
    }

    public function artifacts(): HasMany
    {
        return $this->hasMany(Artifact::class);
    }

    public function isRunning(): bool
    {
        return $this->status->isActive();
    }

    public function completedTaskCount(): int
    {
        return $this->taskExecutions()
            ->where('status', 'validated')
            ->count();
    }

    public function totalTaskCount(): int
    {
        return $this->taskExecutions()->count();
    }

    public function totalCost(): int
    {
        return $this->total_cost_credits;
    }

    /**
     * Derive the originating user for this run. Required by AiRequestDTO::userId
     * so claude-code-vps gateways can find the user via User::find(). Prefers
     * the linked experiment's owner; falls back to the team's owner for
     * standalone crew runs.
     */
    public function resolveUserId(): ?string
    {
        if ($this->experiment_id) {
            $userId = Experiment::withoutGlobalScopes()
                ->where('id', $this->experiment_id)
                ->value('user_id');

            if ($userId) {
                return $userId;
            }
        }

        return Team::withoutGlobalScopes()
            ->where('id', $this->team_id)
            ->value('owner_id');
    }
}
