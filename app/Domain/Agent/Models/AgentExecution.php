<?php

namespace App\Domain\Agent\Models;

use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Audit\Services\OcsfMapper;
use App\Domain\Credential\Concerns\RedactsSecretsBeforePersist;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Traits\BelongsToTeam;
use App\Domain\Skill\Models\Skill;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * @property string $id
 * @property string $agent_id
 * @property string|null $experiment_id
 * @property string|null $team_id
 * @property string|null $triggered_by_user_id
 * @property string $status
 * @property array|null $input
 * @property array|null $output
 * @property array|null $skills_executed
 * @property array|null $tools_used
 * @property int $tool_calls_count
 * @property int $llm_steps_count
 * @property int $duration_ms
 * @property int $cost_credits
 * @property string|null $error_message
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AgentExecution extends Model
{
    use BelongsToTeam, HasUuids, RedactsSecretsBeforePersist;

    protected $fillable = [
        'agent_id',
        'experiment_id',
        'team_id',
        'status',
        'input',
        'output',
        'skills_executed',
        'tools_used',
        'tool_calls_count',
        'llm_steps_count',
        'duration_ms',
        'cost_credits',
        'quality_score',
        'quality_details',
        'evaluation_method',
        'judge_model',
        'error_message',
        'extracted_skill_id',
        'workspace_contract',
        'workdir_changes',
        'triggered_by_user_id',
    ];

    protected static function booted(): void
    {
        // Every person-triggered run gets an audit entry. Scheduled and
        // system runs (null triggered_by_user_id) are not audited here.
        static::created(function (AgentExecution $execution): void {
            if ($execution->triggered_by_user_id === null) {
                return;
            }

            try {
                $ocsf = OcsfMapper::classify('agent.run');
                AuditEntry::create([
                    'team_id' => $execution->team_id,
                    'user_id' => $execution->triggered_by_user_id,
                    'event' => 'agent.run',
                    'ocsf_class_uid' => $ocsf['class_uid'],
                    'ocsf_severity_id' => $ocsf['severity_id'],
                    'subject_type' => AgentExecution::class,
                    'subject_id' => $execution->id,
                    'properties' => [
                        'agent_id' => $execution->agent_id,
                        'status' => $execution->status,
                        'experiment_id' => $execution->experiment_id,
                    ],
                    'created_at' => now(),
                ]);
            } catch (\Throwable $e) {
                Log::warning('AgentExecution: failed to write agent.run audit entry', [
                    'execution_id' => $execution->id,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    /**
     * @return list<string>
     */
    protected function redactableAttributes(): array
    {
        return ['input', 'output', 'tools_used'];
    }

    protected function casts(): array
    {
        return [
            'input' => 'array',
            'output' => 'array',
            'skills_executed' => 'array',
            'tools_used' => 'array',
            'tool_calls_count' => 'integer',
            'llm_steps_count' => 'integer',
            'duration_ms' => 'integer',
            'cost_credits' => 'integer',
            'quality_score' => 'float',
            'quality_details' => 'array',
            'workspace_contract' => 'array',
            'workdir_changes' => 'array',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function experiment(): BelongsTo
    {
        return $this->belongsTo(Experiment::class);
    }

    /**
     * The person who started this run manually; null for scheduled/system runs.
     */
    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by_user_id');
    }

    public function extractedSkill(): BelongsTo
    {
        return $this->belongsTo(Skill::class, 'extracted_skill_id');
    }
}
