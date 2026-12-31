<?php

namespace App\Domain\Agent\Models;

use App\Domain\Agent\Enums\AgentEnvironment;
use App\Domain\Agent\Enums\AgentReasoningStrategy;
use App\Domain\Agent\Enums\AgentScope;
use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Enums\ToolPermissionLevel;
use App\Domain\AgentChatProtocol\Enums\AgentChatVisibility;
use App\Domain\Budget\Actions\AlertOnAgentBudgetThreshold;
use App\Domain\Evolution\Models\EvolutionProposal;
use App\Domain\Knowledge\Models\KnowledgeBase;
use App\Domain\Shared\Enums\DataClassification;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Traits\BelongsToTeam;
use App\Domain\Shared\Traits\HasPluginMeta;
use App\Domain\Skill\Models\Skill;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Models\Toolset;
use App\Infrastructure\AI\Models\CircuitBreakerState;
use App\Infrastructure\AI\Models\LlmRequestLog;
use App\Models\User;
use Database\Factories\Domain\Agent\AgentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * @property string|null $team_id
 * @property string $name
 * @property string|null $role
 * @property string|null $goal
 * @property string|null $backstory
 * @property array|null $personality
 * @property string $provider
 * @property string $model
 * @property AgentStatus $status
 * @property array|null $config
 * @property array|null $capabilities
 * @property array|null $constraints
 * @property array|null $charter
 * @property int|null $budget_cap_credits
 * @property int $budget_spent_credits
 * @property string|null $budget_period
 * @property Carbon|null $budget_period_started_at
 * @property Carbon|null $budget_warned_at
 * @property string|null $budget_saver_provider
 * @property string|null $budget_saver_model
 * @property int|null $budget_saver_threshold_pct
 * @property int|null $max_credits_per_call
 * @property int|null $run_cap
 * @property int|null $run_cap_window_hours
 * @property int $run_window_count
 * @property Carbon|null $run_window_started_at
 * @property Carbon|null $run_cap_notified_at
 * @property int $cost_per_1k_input
 * @property int $cost_per_1k_output
 * @property Carbon|null $last_health_check
 */
class Agent extends Model
{
    use BelongsToTeam, HasFactory, HasPluginMeta, HasUuids, SoftDeletes;

    /** Days after deletion during which an agent can still be restored. */
    public const RESTORE_WINDOW_DAYS = 30;

    /** Allowed run cap window lengths in hours. */
    public const RUN_CAP_WINDOWS = [24, 72, 168];

    /**
     * Text fields to be scanned for accidentally embedded secrets.
     *
     * @var array<int, string>
     */
    public array $scannableFields = ['role', 'goal', 'backstory'];

    protected $fillable = [
        'team_id',
        'name',
        'slug',
        'role',
        'goal',
        'backstory',
        'taste',
        'personality',
        'provider',
        'model',
        'output_schema',
        'output_schema_max_retries',
        'status',
        'config',
        'capabilities',
        'constraints',
        'budget_cap_credits',
        'budget_spent_credits',
        'budget_period',
        'budget_period_started_at',
        'budget_saver_provider',
        'budget_saver_model',
        'budget_saver_threshold_pct',
        'max_credits_per_call',
        'run_cap',
        'run_cap_window_hours',
        'evaluation_enabled',
        'evaluation_sample_rate',
        'evaluation_model',
        'evaluation_criteria',
        'cost_per_1k_input',
        'cost_per_1k_output',
        'last_health_check',
        'equivocation_count',
        'last_equivocated_at',
        'knowledge_base_id',
        'risk_score',
        'risk_profile',
        'risk_profile_updated_at',
        'meta',
        'heartbeat_definition',
        'data_classification',
        'sandbox_profile',
        'tool_profile',
        'environment',
        'system_prompt_template',
        'reasoning_strategy',
        'scope',
        'owner_user_id',
        'chat_protocol_enabled',
        'chat_protocol_visibility',
        'chat_protocol_slug',
        'chat_protocol_config',
        'chat_protocol_secret',
        'mcp_endpoint_enabled',
        'tool_deny_list',
        'default_workflow_id',
        'strict_mode',
        'tool_permission_default',
        'charter',
    ];

    protected function casts(): array
    {
        return [
            'status' => AgentStatus::class,
            'chat_protocol_enabled' => 'boolean',
            'chat_protocol_visibility' => AgentChatVisibility::class,
            'chat_protocol_config' => 'array',
            'mcp_endpoint_enabled' => 'boolean',
            'reasoning_strategy' => AgentReasoningStrategy::class,
            'meta' => 'array',
            'personality' => 'array',
            'config' => 'array',
            'capabilities' => 'array',
            'constraints' => 'array',
            'output_schema' => 'array',
            'output_schema_max_retries' => 'integer',
            'cost_per_1k_input' => 'integer',
            'cost_per_1k_output' => 'integer',
            'budget_cap_credits' => 'integer',
            'budget_spent_credits' => 'integer',
            'budget_period_started_at' => 'datetime',
            'budget_warned_at' => 'datetime',
            'budget_saver_threshold_pct' => 'integer',
            'max_credits_per_call' => 'integer',
            'run_cap' => 'integer',
            'run_cap_window_hours' => 'integer',
            'run_window_count' => 'integer',
            'run_window_started_at' => 'datetime',
            'run_cap_notified_at' => 'datetime',
            'evaluation_enabled' => 'boolean',
            'evaluation_sample_rate' => 'float',
            'evaluation_criteria' => 'array',
            'last_health_check' => 'datetime',
            'last_equivocated_at' => 'datetime',
            'equivocation_count' => 'integer',
            'risk_score' => 'decimal:2',
            'risk_profile' => 'array',
            'risk_profile_updated_at' => 'datetime',
            'heartbeat_definition' => 'array',
            'data_classification' => DataClassification::class,
            'sandbox_profile' => 'array',
            'system_prompt_template' => 'array',
            'scope' => AgentScope::class,
            'environment' => AgentEnvironment::class,
            'tool_deny_list' => 'array',
            'strict_mode' => 'boolean',
            'tool_permission_default' => ToolPermissionLevel::class,
            'charter' => 'array',
        ];
    }

    public function knowledgeBase(): BelongsTo
    {
        return $this->belongsTo(KnowledgeBase::class);
    }

    public function knowledgeBases(): BelongsToMany
    {
        return $this->belongsToMany(KnowledgeBase::class, 'agent_knowledge_base')
            ->withTimestamps();
    }

    public function aiRuns(): HasMany
    {
        return $this->hasMany(AiRun::class);
    }

    public function llmRequestLogs(): HasMany
    {
        return $this->hasMany(LlmRequestLog::class);
    }

    public function circuitBreakerState(): HasOne
    {
        return $this->hasOne(CircuitBreakerState::class);
    }

    /** @return BelongsToMany<Skill, $this> */
    public function skills(): BelongsToMany
    {
        return $this->belongsToMany(Skill::class, 'agent_skill')
            ->using(AgentSkillPivot::class)
            ->withPivot('priority', 'overrides')
            ->withTimestamps()
            ->orderByPivot('priority');
    }

    /** @return BelongsToMany<Tool, $this> */
    public function tools(): BelongsToMany
    {
        return $this->belongsToMany(Tool::class, 'agent_tool')
            ->using(AgentToolPivot::class)
            ->withPivot('priority', 'overrides', 'approval_mode', 'approval_timeout_minutes', 'approval_timeout_action', 'approval_conditions')
            ->withTimestamps()
            ->orderByPivot('priority');
    }

    public function toolsets(): BelongsToMany
    {
        return $this->belongsToMany(Toolset::class, 'agent_toolset')
            ->withPivot('priority', 'auto_select')
            ->withTimestamps();
    }

    public function hooks(): HasMany
    {
        return $this->hasMany(AgentHook::class)->orderBy('priority');
    }

    public function executions(): HasMany
    {
        return $this->hasMany(AgentExecution::class)->orderByDesc('created_at');
    }

    /**
     * The newest run. Only populated through scopeWithLatestExecution(), which selects latest_execution_id.
     *
     * @return BelongsTo<AgentExecution, $this>
     */
    public function latestExecution(): BelongsTo
    {
        return $this->belongsTo(AgentExecution::class, 'latest_execution_id');
    }

    /**
     * @param  Builder<Agent>  $query
     * @return Builder<Agent>
     */
    public function scopeWithLatestExecution(Builder $query): Builder
    {
        return $query
            ->addSelect(['latest_execution_id' => self::latestExecutionQuery()->select('agent_executions.id')])
            ->with('latestExecution:id,agent_id,status,created_at');
    }

    /**
     * @param  Builder<Agent>  $query
     * @return Builder<Agent>
     */
    public function scopeWhereLatestExecutionStatus(Builder $query, string $status): Builder
    {
        // where(subquery, '=', $status) written raw: PHPStan rejects a builder as the column.
        $latest = self::latestExecutionQuery()->select('agent_executions.status')->toBase();

        return $query->whereRaw('('.$latest->toSql().') = ?', [...$latest->getBindings(), $status]);
    }

    /**
     * Correlated subquery for an agent's newest run. TeamScope stays active, so
     * only the current team's runs count, also for agents without a team.
     * latestOfMany() is avoided: it needs max() on the UUID key.
     *
     * @return Builder<AgentExecution>
     */
    private static function latestExecutionQuery(): Builder
    {
        return AgentExecution::query()
            ->whereColumn('agent_executions.agent_id', 'agents.id')
            ->orderByDesc('agent_executions.created_at')
            ->orderByDesc('agent_executions.id')
            ->limit(1);
    }

    public function evolutionProposals(): HasMany
    {
        return $this->hasMany(EvolutionProposal::class)->orderByDesc('created_at');
    }

    public function configRevisions(): HasMany
    {
        return $this->hasMany(AgentConfigRevision::class)->orderByDesc('created_at');
    }

    public function runtimeState(): HasOne
    {
        return $this->hasOne(AgentRuntimeState::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * Scope to agents visible to a given user.
     * Team agents are visible to all team members.
     * Personal agents are visible to the owner and team admins/owners.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(function ($q) use ($user) {
            $q->where('scope', AgentScope::Team->value)
                ->orWhere(function ($q2) use ($user) {
                    $q2->where('scope', AgentScope::Personal->value)
                        ->where(function ($q3) use ($user) {
                            $q3->where('owner_user_id', $user->id)
                                ->orWhereHas('team', function ($teamQ) use ($user) {
                                    $teamQ->whereHas('users', function ($uQ) use ($user) {
                                        $uQ->where('users.id', $user->id)
                                            ->whereIn('team_user.role', ['owner', 'admin']);
                                    });
                                });
                        });
                });
        });
    }

    /**
     * Scope to deleted agents that are still inside the restore window.
     *
     * @param  Builder<Agent>  $query
     * @return Builder<Agent>
     */
    public function scopeRestorable(Builder $query): Builder
    {
        return $query->onlyTrashed()
            ->where($this->qualifyColumn('deleted_at'), '>=', now()->subDays(self::RESTORE_WINDOW_DAYS));
    }

    /**
     * Scope to agents of the user's current team that the user may restore after deletion.
     * TeamScope also admits rows with no team, so the team is matched explicitly.
     *
     * @param  Builder<Agent>  $query
     * @return Builder<Agent>
     */
    public function scopeRecoverableBy(Builder $query, User $user): Builder
    {
        return $query->notChatbotAgent()
            ->visibleTo($user)
            ->where($this->qualifyColumn('team_id'), $user->current_team_id);
    }

    public function scopeNotChatbotAgent($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('config->is_chatbot_agent')
                ->orWhere('config->is_chatbot_agent', false);
        });
    }

    protected static function newFactory()
    {
        return AgentFactory::new();
    }

    public function hasBudgetRemaining(): bool
    {
        if ($this->budget_cap_credits === null) {
            return true;
        }

        return $this->effectiveBudgetSpentCredits() < $this->budget_cap_credits;
    }

    public function budgetRemainingCredits(): ?int
    {
        if ($this->budget_cap_credits === null) {
            return null;
        }

        return max(0, $this->budget_cap_credits - $this->effectiveBudgetSpentCredits());
    }

    /**
     * Start of the current budget period in UTC, or null for a lifetime cap.
     */
    public function currentBudgetPeriodStart(): ?Carbon
    {
        return match ($this->budget_period) {
            'daily' => Carbon::now('UTC')->startOfDay(),
            'monthly' => Carbon::now('UTC')->startOfMonth(),
            default => null,
        };
    }

    /**
     * When the current budget period ends (UTC), or null for a lifetime cap.
     */
    public function resetsAt(): ?Carbon
    {
        $start = $this->currentBudgetPeriodStart();
        if ($start === null) {
            return null;
        }

        return $this->budget_period === 'monthly'
            ? $start->copy()->addMonthNoOverflow()
            : $start->copy()->addDay();
    }

    /**
     * Spend that counts against the cap: spend recorded in an earlier period counts as 0.
     */
    public function effectiveBudgetSpentCredits(): int
    {
        if ($this->isBudgetSpendStale()) {
            return 0;
        }

        return (int) $this->budget_spent_credits;
    }

    /**
     * Percent of the budget cap at which the budget saver model takes over (default 80).
     */
    public function budgetSaverThresholdPct(): int
    {
        return $this->budget_saver_threshold_pct ?? 80;
    }

    /**
     * True when the agent has a cap, a full saver provider/model pair, and has spent
     * at least the saver threshold of its cap in the current budget period.
     */
    public function isBudgetSaverActive(): bool
    {
        if ($this->budget_cap_credits === null || $this->budget_cap_credits <= 0) {
            return false;
        }

        if (empty($this->budget_saver_provider) || empty($this->budget_saver_model)) {
            return false;
        }

        return $this->effectiveBudgetSpentCredits() * 100 >= $this->budget_cap_credits * $this->budgetSaverThresholdPct();
    }

    /**
     * The saver provider/model pair, or null when either part is missing.
     *
     * @return array{provider: string, model: string}|null
     */
    public function budgetSaverPair(): ?array
    {
        if (empty($this->budget_saver_provider) || empty($this->budget_saver_model)) {
            return null;
        }

        return [
            'provider' => (string) $this->budget_saver_provider,
            'model' => (string) $this->budget_saver_model,
        ];
    }

    /**
     * Add spend to the agent's budget counter under a row lock. When a periodic
     * budget has rolled over since the last spend, the counter starts again from 0.
     */
    public function recordBudgetSpend(int $credits): void
    {
        $locked = DB::transaction(function () use ($credits) {
            $locked = self::withoutGlobalScopes()->lockForUpdate()->where('id', $this->id)->first();
            if ($locked === null) {
                return null;
            }

            if ($locked->isBudgetSpendStale()) {
                $locked->forceFill([
                    'budget_spent_credits' => $credits,
                    'budget_period_started_at' => $locked->currentBudgetPeriodStart(),
                ])->save();
            } else {
                $locked->increment('budget_spent_credits', $credits);
            }

            return $locked;
        });

        if ($locked instanceof self) {
            $this->setRawAttributes(array_merge($this->getAttributes(), [
                'budget_spent_credits' => $locked->getAttributes()['budget_spent_credits'] ?? null,
                'budget_period_started_at' => $locked->getAttributes()['budget_period_started_at'] ?? null,
            ]));
            $this->syncOriginalAttributes(['budget_spent_credits', 'budget_period_started_at']);

            try {
                app(AlertOnAgentBudgetThreshold::class)->execute($this);
            } catch (\Throwable $e) {
                Log::warning('Agent budget threshold alert failed', [
                    'agent_id' => $this->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    public function runCapWindowHours(): int
    {
        return $this->run_cap_window_hours ?? 24;
    }

    /**
     * Runs counted in the current window: 0 once the window has expired.
     */
    public function effectiveRunCount(): int
    {
        return $this->isRunWindowActive() ? (int) $this->run_window_count : 0;
    }

    /**
     * When the current run window ends, or null when there is no cap or no active window.
     */
    public function runCapResetsAt(): ?Carbon
    {
        if ($this->run_cap === null || ! $this->isRunWindowActive()) {
            return null;
        }

        return $this->run_window_started_at?->copy()->addHours($this->runCapWindowHours());
    }

    /**
     * Take one run slot under a row lock. The window is fixed: it starts with the
     * first counted run and lasts 24, 72 or 168 hours. A refused run is not
     * counted. "notify" is true once per window, when the cap is reached.
     *
     * @return array{allowed: bool, notify: bool}
     */
    public function claimRun(): array
    {
        if ($this->run_cap === null) {
            return ['allowed' => true, 'notify' => false];
        }

        [$locked, $result] = DB::transaction(function () {
            $locked = self::withoutGlobalScopes()->lockForUpdate()->where('id', $this->id)->first();
            if ($locked === null || $locked->run_cap === null) {
                return [$locked, ['allowed' => true, 'notify' => false]];
            }

            if (! $locked->isRunWindowActive()) {
                $locked->forceFill([
                    'run_window_count' => 0,
                    'run_window_started_at' => now(),
                    'run_cap_notified_at' => null,
                ]);
            }

            $allowed = $locked->run_window_count < $locked->run_cap;
            if ($allowed) {
                $locked->forceFill(['run_window_count' => $locked->run_window_count + 1]);
            }

            $notify = false;
            if ($locked->run_window_count < $locked->run_cap) {
                $locked->forceFill(['run_cap_notified_at' => null]);
            } elseif ($locked->run_cap_notified_at === null) {
                $locked->forceFill(['run_cap_notified_at' => now()]);
                $notify = true;
            }

            $locked->save();

            return [$locked, ['allowed' => $allowed, 'notify' => $notify]];
        });

        if ($locked instanceof self) {
            $keys = ['run_cap', 'run_cap_window_hours', 'run_window_count', 'run_window_started_at', 'run_cap_notified_at'];
            $fresh = array_intersect_key($locked->getAttributes(), array_flip($keys));
            $this->setRawAttributes(array_merge($this->getAttributes(), $fresh));
            $this->syncOriginalAttributes(array_keys($fresh));
        }

        return $result;
    }

    private function isRunWindowActive(): bool
    {
        return $this->run_window_started_at !== null
            && $this->run_window_started_at->copy()->addHours($this->runCapWindowHours())->isFuture();
    }

    private function isBudgetSpendStale(): bool
    {
        $periodStart = $this->currentBudgetPeriodStart();
        if ($periodStart === null) {
            return false;
        }

        return $this->budget_period_started_at === null
            || $this->budget_period_started_at->lt($periodStart);
    }

    /**
     * Resolve the effective max-credits-per-call cap with precedence:
     * agent.max_credits_per_call → team.effectiveMaxCreditsPerCall() → config.
     * Returns null when uncapped.
     */
    public function effectiveMaxCreditsPerCall(?Team $team = null): ?int
    {
        if ($this->max_credits_per_call !== null) {
            return (int) $this->max_credits_per_call;
        }

        if ($team !== null) {
            return $team->effectiveMaxCreditsPerCall();
        }

        $configMax = config('llm_pricing.max_credits_per_call');

        return $configMax !== null ? (int) $configMax : null;
    }
}
