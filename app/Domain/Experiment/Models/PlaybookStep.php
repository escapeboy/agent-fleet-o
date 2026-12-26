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
     * reset. A wait more than 60 minutes overdue counts as lost.
     */
    public function isWaitingForUsageLimit(): bool
    {
        $resumeAt = $this->getAttribute('resume_at');

        return $this->isPending()
            && $this->usageLimitWaitToken() !== null
            && $resumeAt instanceof CarbonInterface
            && $resumeAt->greaterThanOrEqualTo(now()->subMinutes(60));
    }

    public function usageLimitWaitToken(): ?string
    {
        return $this->usageLimitMetadata()['usage_limit_wait_token'] ?? null;
    }

    /**
     * A resumed workflow continues from its finished steps itself, while the
     * batch of a step waiting for a usage limit reset stays alive. Note on that
     * step which nodes the resume took over, so the batch does not run their
     * successors a second time. Running and waiting steps stay with their batch.
     *
     * @param  iterable<PlaybookStep>  $steps  all steps of the experiment
     */
    public static function recordUsageLimitResume(iterable $steps): void
    {
        $owners = [];
        $takenOver = [];

        foreach ($steps as $step) {
            if (! $step->isRunning() && ! $step->isWaitingForUsageLimit()) {
                $takenOver[] = $step->workflow_node_id;
            } elseif (isset($step->usageLimitMetadata()['usage_limit_wait_batch_id'])) {
                $owners[] = $step;
            }
        }

        foreach ($owners as $step) {
            $metadata = $step->usageLimitMetadata();
            $batchId = $metadata['usage_limit_wait_batch_id'];

            $metadata['usage_limit_resume'] = [
                'batch_id' => $batchId,
                'node_ids' => array_values(array_unique([...$step->nodesTakenOverFrom($batchId), ...$takenOver])),
            ];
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
        $resume = $this->usageLimitMetadata()['usage_limit_resume'] ?? null;

        return is_array($resume) && ($resume['batch_id'] ?? null) === $batchId ? $resume['node_ids'] : [];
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
            ->each(fn (self $step) => $step->update(['resume_at' => null, 'error_message' => null]));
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
