<?php

namespace App\Domain\Experiment\Models;

use App\Domain\Agent\Models\Agent;
use App\Domain\Credential\Concerns\RedactsSecretsBeforePersist;
use App\Domain\Crew\Models\Crew;
use App\Domain\Experiment\Enums\ExecutionMode;
use App\Domain\Skill\Models\Skill;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlaybookStep extends Model
{
    use HasUuids, RedactsSecretsBeforePersist;

    protected $fillable = [
        'experiment_id',
        'agent_id',
        'skill_id',
        'crew_id',
        'workflow_node_id',
        'order',
        'execution_mode',
        'group_id',
        'conditions',
        'input_mapping',
        'output',
        'checkpoint_data',
        'status',
        'duration_ms',
        'cost_credits',
        'loop_count',
        'error_message',
        'error_metadata',
        'started_at',
        'completed_at',
        'last_heartbeat_at',
        'worker_id',
        'idempotency_key',
        'checkpoint_version',
        'guardrail_result',
        'resume_at',
        'root_event_id',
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
            'execution_mode' => ExecutionMode::class,
            'conditions' => 'array',
            'input_mapping' => 'array',
            'output' => 'array',
            'checkpoint_data' => 'array',
            'duration_ms' => 'integer',
            'cost_credits' => 'integer',
            'checkpoint_version' => 'integer',
            'guardrail_result' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'resume_at' => 'datetime',
            'error_metadata' => 'array',
        ];
    }

    /** @return BelongsTo<Experiment, $this> */
    public function experiment(): BelongsTo
    {
        return $this->belongsTo(Experiment::class);
    }

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /** @return BelongsTo<Skill, $this> */
    public function skill(): BelongsTo
    {
        return $this->belongsTo(Skill::class);
    }

    /** @return BelongsTo<Crew, $this> */
    public function crew(): BelongsTo
    {
        return $this->belongsTo(Crew::class);
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    public function isRunning(): bool
    {
        return $this->status === 'running';
    }

    public function isSkipped(): bool
    {
        return $this->status === 'skipped';
    }

    public function isWaitingHuman(): bool
    {
        return $this->status === 'waiting_human';
    }

    public function isWaitingTime(): bool
    {
        return $this->status === 'waiting_time';
    }

    /**
     * A delayed job is due to run this step after a Claude Code usage limit
     * reset. A wait more than 60 minutes overdue counts as lost. started_at is
     * null only until that job starts, so a step set back to pending after it
     * ran (for example by a resume from checkpoint) is not waiting.
     */
    public function isWaitingForUsageLimit(): bool
    {
        $resumeAt = $this->getAttribute('resume_at');

        return $this->isPending()
            && $this->getAttribute('started_at') === null
            && $this->usageLimitWaitToken() !== null
            && $resumeAt instanceof CarbonInterface
            && $resumeAt->greaterThanOrEqualTo(now()->subMinutes(60));
    }

    public function usageLimitWaitToken(): ?string
    {
        return $this->usageLimitMetadata()['usage_limit_wait_token'] ?? null;
    }

    /**
     * End this step's wait: its delayed job no longer counts as current. When
     * $dropped is true, the step is left for the next resume to dispatch.
     */
    public function forgetUsageLimitWait(bool $dropped = false): void
    {
        $metadata = $this->usageLimitMetadata();
        unset($metadata['usage_limit_wait_token']);

        if ($dropped) {
            $metadata['usage_limit_dropped'] = true;
        }

        $this->update(['resume_at' => null, 'error_message' => null, 'error_metadata' => $metadata]);
    }

    /**
     * A resumed workflow continues from its finished steps itself and dispatches
     * pending ones, while a batch that had a usage limit wait may still be alive.
     * Note on the steps that waited which nodes the resume took over, so that
     * batch does not continue them a second time. Running and waiting steps stay
     * with their batch.
     *
     * @param  iterable<PlaybookStep>  $steps  all steps of the experiment
     */
    public static function recordUsageLimitResume(iterable $steps): void
    {
        $waited = [];
        $takenOver = [];

        foreach ($steps as $step) {
            if (isset($step->usageLimitMetadata()['usage_limit_wait_batch_id'])) {
                $waited[] = $step;
            }
            if (! $step->isRunning() && ! $step->isWaitingForUsageLimit()) {
                $takenOver[] = $step->workflow_node_id;
            }
        }

        foreach ($waited as $step) {
            $metadata = $step->usageLimitMetadata();
            $batchId = $metadata['usage_limit_wait_batch_id'];

            $metadata['usage_limit_resumes'][$batchId] = array_values(array_unique([
                ...$step->nodesTakenOverFrom($batchId),
                ...$takenOver,
            ]));
            unset($metadata['usage_limit_dropped']);
            $step->update(['error_metadata' => $metadata]);
        }
    }

    /**
     * Node ids a resume took over from the given batch; see recordUsageLimitResume().
     *
     * @return list<string>
     */
    public function nodesTakenOverFrom(string $batchId): array
    {
        return $this->usageLimitMetadata()['usage_limit_resumes'][$batchId] ?? [];
    }

    /** Whether this step waited for a usage limit reset in the given batch. */
    public function waitedInBatch(string $batchId): bool
    {
        $metadata = $this->usageLimitMetadata();

        return ($metadata['usage_limit_wait_batch_id'] ?? null) === $batchId
            || isset($metadata['usage_limit_resumes'][$batchId]);
    }

    /** Whether the wait was dropped during a pause and no resume has followed yet. */
    public function hasDroppedUsageLimitWait(): bool
    {
        return isset($this->usageLimitMetadata()['usage_limit_dropped']);
    }

    /**
     * @return array<string, mixed>
     */
    private function usageLimitMetadata(): array
    {
        $metadata = $this->getAttribute('error_metadata');

        return is_array($metadata) ? $metadata : [];
    }

    /** Forget the usage limit waits of an experiment's pending steps. */
    public static function clearUsageLimitWaits(string $experimentId): void
    {
        self::where('experiment_id', $experimentId)
            ->where('status', 'pending')
            ->whereNotNull('resume_at')
            ->get()
            ->filter(fn (self $step) => $step->usageLimitWaitToken() !== null)
            ->each(fn (self $step) => $step->forgetUsageLimitWait());
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, ['completed', 'failed', 'skipped']);
    }

    public function hasCheckpoint(): bool
    {
        return ! empty($this->checkpoint_data);
    }
}
