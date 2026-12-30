<?php

namespace App\Domain\Crew\Models;

use App\Domain\Agent\Models\Agent;
use App\Domain\AgentChatProtocol\Models\ExternalAgent;
use App\Domain\Credential\Concerns\RedactsSecretsBeforePersist;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Experiment\Models\WorklogEntry;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CrewTaskExecution extends Model
{
    use HasUuids, RedactsSecretsBeforePersist;

    protected $fillable = [
        'crew_execution_id',
        'agent_id',
        'external_agent_id',
        'title',
        'description',
        'status',
        'input_context',
        'output',
        'qa_feedback',
        'qa_score',
        'depends_on',
        'skip_condition',
        'attempt_number',
        'max_attempts',
        'cost_credits',
        'duration_ms',
        'error_message',
        'error_metadata',
        'sort_order',
        'batch_id',
        'started_at',
        'completed_at',
        'claimed_at',
        'belief_state',
        'recovery_attempts',
        'stalled_at',
        'claude_session_id',
        'claude_session_hash',
        'workdir_changes',
    ];

    /**
     * @return list<string>
     */
    protected function redactableAttributes(): array
    {
        return ['output'];
    }

    protected function casts(): array
    {
        return [
            'status' => CrewTaskStatus::class,
            'input_context' => 'array',
            'output' => 'array',
            'qa_feedback' => 'array',
            'qa_score' => 'float',
            'belief_state' => 'array',
            'depends_on' => 'array',
            'skip_condition' => 'array',
            'error_metadata' => 'array',
            'workdir_changes' => 'array',
            'attempt_number' => 'integer',
            'max_attempts' => 'integer',
            'cost_credits' => 'integer',
            'duration_ms' => 'integer',
            'sort_order' => 'integer',
            'recovery_attempts' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'claimed_at' => 'datetime',
            'stalled_at' => 'datetime',
        ];
    }

    public function crewExecution(): BelongsTo
    {
        return $this->belongsTo(CrewExecution::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function externalAgent(): BelongsTo
    {
        return $this->belongsTo(ExternalAgent::class);
    }

    public function isExternal(): bool
    {
        return $this->external_agent_id !== null;
    }

    public function isPending(): bool
    {
        return $this->status === CrewTaskStatus::Pending;
    }

    public function isBlocked(): bool
    {
        return $this->status === CrewTaskStatus::Blocked;
    }

    public function isValidated(): bool
    {
        return $this->status === CrewTaskStatus::Validated;
    }

    public function needsRevision(): bool
    {
        return $this->status === CrewTaskStatus::NeedsRevision;
    }

    public function qaRejected(): bool
    {
        return $this->status === CrewTaskStatus::QaFailed;
    }

    public function canRetry(): bool
    {
        return $this->attempt_number < $this->max_attempts;
    }

    public function isTerminal(): bool
    {
        return $this->status->isTerminal();
    }

    public function worklogEntries(): HasMany
    {
        return $this->hasMany(WorklogEntry::class, 'workloggable_id')
            ->where('workloggable_type', self::class)
            ->orderBy('created_at');
    }
}
