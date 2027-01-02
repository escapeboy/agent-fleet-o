<?php

namespace App\Livewire\Agents;

use App\Domain\Agent\Actions\CloneAgentAction;
use App\Domain\Agent\Actions\CreateAgentFeedbackAction;
use App\Domain\Agent\Actions\DryRunAgentAction;
use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Actions\ExportAgentWorkspaceAction;
use App\Domain\Agent\Actions\RecordAgentConfigRevisionAction;
use App\Domain\Agent\Actions\RollbackAgentConfigAction;
use App\Domain\Agent\DTOs\AgentHeartbeatTask;
use App\Domain\Agent\DTOs\CommandRule;
use App\Domain\Agent\Enums\AgentEnvironment;
use App\Domain\Agent\Enums\AgentScope;
use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Enums\CommandRuleAction;
use App\Domain\Agent\Enums\FeedbackRating;
use App\Domain\Agent\Enums\ToolJudgeMode;
use App\Domain\Agent\Jobs\ExecuteAgentHeartbeatJob;
use App\Domain\Agent\Jobs\RunAgentTaskJob;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentConfigRevision;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Agent\Models\AgentFeedback;
use App\Domain\Agent\Models\AgentHook;
use App\Domain\Agent\Models\AgentRuntimeState;
use App\Domain\Agent\Services\CommandRuleMatcher;
use App\Domain\Agent\Support\AgentConfigDiffPresenter;
use App\Domain\Agent\Support\AgentToolApprovalYamlSerializer;
use App\Domain\AgentChatProtocol\Actions\PublishAgentManifestAction;
use App\Domain\AgentChatProtocol\Actions\RevokeAgentManifestAction;
use App\Domain\AgentChatProtocol\Actions\RotateAgentChatSecretAction;
use App\Domain\AgentChatProtocol\Enums\AgentChatVisibility;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Bridge\Services\BridgeRouter;
use App\Domain\Budget\Services\BudgetCapPermission;
use App\Domain\Budget\Services\CostCalculator;
use App\Domain\Budget\Services\MemberSpendLimit;
use App\Domain\Credential\Services\SecretRedactor;
use App\Domain\GitRepository\Models\GitRepository;
use App\Domain\Knowledge\Models\KnowledgeBase;
use App\Domain\Memory\Models\Memory;
use App\Domain\Shared\Models\Team;
use App\Domain\Skill\Models\Skill;
use App\Domain\Tool\Enums\ApprovalTimeoutAction;
use App\Domain\Tool\Enums\ToolApprovalMode;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Models\ToolSearchLog;
use App\Domain\Tool\Services\ToolApprovalGate;
use App\Infrastructure\AI\Enums\ReasoningEffort;
use App\Infrastructure\AI\Exceptions\BridgeNotConnectedException;
use App\Infrastructure\AI\Gateways\ClaudeCodeSettingsBuilder;
use App\Infrastructure\AI\Services\ClaudeCodeCommandRuleHook;
use App\Infrastructure\AI\Services\ProviderResolver;
use App\Support\LlmDefaults;
use Cron\CronExpression;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AgentDetailPage extends Component
{
    public Agent $agent;

    public string $activeTab = 'overview';

    /** Run linked with ?run=, expanded on the Executions tab. */
    #[Locked]
    public ?string $openRunId = null;

    /** YAML document pasted into the Tools tab import panel (AgentToolApprovals). */
    public string $toolApprovalYamlImport = '';

    // Editing state
    public bool $editing = false;

    public string $editName = '';

    public string $editRole = '';

    public string $editGoal = '';

    public string $editBackstory = '';

    public string $editTaste = '';

    public string $editProvider = '';

    public string $editModel = '';

    public ?int $editBudgetCap = null;

    /** '' = lifetime cap, 'daily' or 'monthly' = cap resets at the UTC day/month start. */
    public string $editBudgetPeriod = '';

    /** null = no run cap. */
    public ?int $editRunCap = null;

    public int $editRunCapWindowHours = 24;

    /** Cheaper provider/model used once spend reaches the saver threshold of the cap. */
    public string $editBudgetSaverProvider = '';

    public string $editBudgetSaverModel = '';

    /** null = default (80%). */
    public ?int $editBudgetSaverThresholdPct = null;

    public ?int $editMaxCreditsPerCall = null;

    /** '' = unassigned, otherwise the user id of a team member. Team-scope agents only. */
    public string $editOwnerUserId = '';

    public array $editFallbackChain = [];

    public string $editExecutionTier = 'standard';

    // Personality editing
    public string $editPersonalityTone = '';

    public string $editPersonalityCommunicationStyle = '';

    public string $editPersonalityTraits = '';

    public string $editPersonalityBehavioralRules = '';

    public string $editPersonalityResponseFormat = '';

    public array $editSkillIds = [];

    public array $editToolIds = [];

    public bool $editUseFederation = false;

    public string $editFederationGroupId = '';

    public bool $editUseMemory = false;

    public bool $editEnableScoutPhase = false;

    public bool $editAskQuestions = false;

    /** Second-model tool check: '' (off), 'approval' or 'block'. */
    public string $editToolJudge = '';

    public string $editToolProfile = '';

    public string $editEnvironment = '';

    // Output schema editor (Sprint 8 + 12 + 16)
    public string $editOutputSchemaJson = '';

    public ?int $editOutputSchemaMaxRetries = null;

    public string $outputSchemaSaveMessage = '';

    public string $editReasoningEffort = 'none';

    public bool $editUseToolSearch = false;

    public int $editToolSearchTopK = 5;

    /** Shell command rules, one "allow|ask|block: prefix" per line. */
    public string $editCommandRules = '';

    /** Command typed into the "Test a command" box. It is never run. */
    public string $commandToTest = '';

    /** @var array{action: string, label: string, matched: list<array{rule: string, granted: bool}>, unverifiable: bool, approvable: bool, enforced: bool}|null */
    #[Locked]
    public ?array $commandTestResult = null;

    /** @var array<string> */
    public array $editKnowledgeBaseIds = [];

    public bool $editEvaluationEnabled = false;

    public ?float $editEvaluationSampleRate = null;

    /** @var array<string> */
    public array $editGitRepositoryIds = [];

    // Hook management
    public bool $showHookForm = false;

    public string $hookName = '';

    public string $hookPosition = 'pre_execute';

    public string $hookType = 'prompt_injection';

    public string $hookConfigJson = '{}';

    public int $hookPriority = 100;

    public ?string $editingHookId = null;

    // System Prompt Template (Identity)
    public bool $useStructuredTemplate = false;

    public ?string $templatePersonality = '';

    /** @var array<string> */
    public array $templateRules = [];

    public ?string $templateContextInjection = '';

    public ?string $templateOutputFormat = '';

    public string $newRule = '';

    // Export
    public string $exportFormat = 'zip';

    public bool $exportIncludeMemories = true;

    // Heartbeat schedule editor
    public bool $editingHeartbeat = false;

    public string $heartbeatCron = '0 * * * *';

    public string $heartbeatPrompt = '';

    public bool $heartbeatEnabled = true;

    // Agent dry-run
    public string $dryRunInput = '';

    /** @var array<string, mixed>|null */
    public ?array $dryRunResult = null;

    public ?string $dryRunError = null;

    /** @var array<string, mixed>|null */
    public ?array $replayOriginal = null;

    // Task box ("Run agent")
    public string $runTaskInput = '';

    #[Locked]
    public ?string $runTaskId = null;

    #[Locked]
    public ?int $runTaskStartedAt = null;

    /**
     * Outcome of the run, kept here because the cached copy expires.
     *
     * @var array{execution_id?: string, message?: string}|null
     */
    #[Locked]
    public ?array $runTaskResult = null;

    /** Revision whose restore confirmation is open (Config History tab). */
    #[Locked]
    public ?string $restoringRevisionId = null;

    /** Hash of the current values the open confirmation compared against. */
    #[Locked]
    public ?string $restoreComparedHash = null;

    /** How long a run is polled, and how long its lock lives. */
    private const RUN_TASK_WAIT_SECONDS = 900;

    /** Characters of a run's input, output or error shown on the Executions tab. */
    private const RUN_DETAIL_LIMIT = 5000;

    public function mount(Agent $agent): void
    {
        $this->agent = $agent;

        $template = $this->agent->system_prompt_template;
        if ($template) {
            $this->useStructuredTemplate = true;
            $this->templatePersonality = $template['personality'] ?? '';
            $this->templateRules = $template['rules'] ?? [];
            $this->templateContextInjection = $template['context_injection'] ?? '';
            $this->templateOutputFormat = $template['output_format'] ?? '';
        }

        // Output schema editor — pretty-print the existing JSONB for the textarea.
        if (! empty($this->agent->output_schema)) {
            $this->editOutputSchemaJson = json_encode($this->agent->output_schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }
        $this->editOutputSchemaMaxRetries = $this->agent->output_schema_max_retries;

        $this->restoreLatestRunTask();

        // A non-UUID would raise a PostgreSQL 22P02 (500), so check before querying.
        $runId = request()->query('run');
        if (is_string($runId) && Str::isUuid($runId)
            && AgentExecution::where('agent_id', $agent->id)->whereKey($runId)->exists()) {
            // PostgreSQL matches any case but returns lowercase ids; the view compares strings.
            $this->openRunId = strtolower($runId);
            $this->activeTab = 'executions';
        }
    }

    /**
     * Save or clear the agent's output_schema + max-retries. The schema must
     * be valid JSON and decode to an object (or be empty to clear).
     */
    public function saveOutputSchema(): void
    {
        $this->authorize('edit-content');

        $trimmed = trim($this->editOutputSchemaJson);
        if ($trimmed === '') {
            $this->agent->update([
                'output_schema' => null,
                'output_schema_max_retries' => null,
            ]);
            $this->outputSchemaSaveMessage = 'Schema cleared.';
            $this->agent->refresh();

            return;
        }

        $decoded = json_decode($trimmed, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->addError('editOutputSchemaJson', 'Invalid JSON: '.json_last_error_msg());

            return;
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            $this->addError('editOutputSchemaJson', 'Schema must be a JSON object, not an array or scalar.');

            return;
        }

        $retries = $this->editOutputSchemaMaxRetries;
        if ($retries !== null && ($retries < 0 || $retries > 5)) {
            $this->addError('editOutputSchemaMaxRetries', 'Max retries must be between 0 and 5.');

            return;
        }

        $this->agent->update([
            'output_schema' => $decoded,
            'output_schema_max_retries' => $retries,
        ]);
        $this->agent->refresh();
        $this->outputSchemaSaveMessage = 'Output schema saved.';
    }

    public function clearOutputSchema(): void
    {
        $this->editOutputSchemaJson = '';
        $this->editOutputSchemaMaxRetries = null;
        $this->saveOutputSchema();
    }

    public function toggleStatus(): void
    {
        $this->authorize('edit-content');

        $newStatus = $this->agent->status === AgentStatus::Active
            ? AgentStatus::Disabled
            : AgentStatus::Active;

        $this->agent->update(['status' => $newStatus]);
        $this->agent->refresh();
    }

    public function startEdit(): void
    {
        $this->editName = $this->agent->name;
        $this->editRole = $this->agent->role ?? '';
        $this->editGoal = $this->agent->goal ?? '';
        $this->editBackstory = $this->agent->backstory ?? '';
        $this->editTaste = $this->agent->taste ?? '';
        $this->editProvider = $this->agent->provider;
        $this->editModel = $this->agent->model;
        $this->editBudgetCap = $this->agent->budget_cap_credits;
        $this->editBudgetPeriod = $this->agent->budget_period ?? '';
        $this->editRunCap = $this->agent->run_cap;
        $this->editRunCapWindowHours = $this->agent->runCapWindowHours();
        $this->editBudgetSaverProvider = $this->agent->budget_saver_provider ?? '';
        $this->editBudgetSaverModel = $this->agent->budget_saver_model ?? '';
        $this->editBudgetSaverThresholdPct = $this->agent->budget_saver_threshold_pct;
        $this->editOwnerUserId = (string) ($this->agent->owner_user_id ?? '');
        $this->editMaxCreditsPerCall = Schema::hasColumn('agents', 'max_credits_per_call')
            ? $this->agent->max_credits_per_call
            : null;
        $this->editFallbackChain = $this->agent->config['fallback_chain'] ?? [];
        $this->editExecutionTier = $this->agent->config['execution_tier'] ?? 'standard';
        /** @var array<string, mixed> $personality */
        $personality = $this->agent->personality ?? [];
        $this->editPersonalityTone = $personality['tone'] ?? '';
        $this->editPersonalityCommunicationStyle = $personality['communication_style'] ?? '';
        $this->editPersonalityTraits = implode(', ', $personality['traits'] ?? []);
        $this->editPersonalityBehavioralRules = implode("\n", $personality['behavioral_rules'] ?? []);
        $this->editPersonalityResponseFormat = $personality['response_format_preference'] ?? '';
        $this->editSkillIds = $this->agent->skills()->pluck('skills.id')->toArray();
        $this->editToolIds = $this->agent->tools()->pluck('tools.id')->toArray();
        $this->editUseFederation = (bool) ($this->agent->config['use_tool_federation'] ?? false);
        $this->editFederationGroupId = $this->agent->config['tool_federation_group_id'] ?? '';
        $this->editUseMemory = (bool) ($this->agent->config['use_memory'] ?? false);
        $this->editEnableScoutPhase = (bool) ($this->agent->config['enable_scout_phase'] ?? false);
        $this->editAskQuestions = (bool) ($this->agent->config['clarification_detection_enabled'] ?? false);
        $this->editToolJudge = ToolJudgeMode::fromAgent($this->agent)->value ?? '';
        $this->editGitRepositoryIds = $this->agent->config['git_repository_ids'] ?? [];
        $this->editToolProfile = $this->agent->tool_profile ?? '';
        $this->editEnvironment = $this->agent->environment->value ?? '';
        $this->editReasoningEffort = $this->agent->config['reasoning_effort'] ?? 'none';
        $this->editUseToolSearch = (bool) ($this->agent->config['use_tool_search'] ?? false);
        $this->editToolSearchTopK = (int) ($this->agent->config['tool_search_top_k'] ?? 5);
        $this->editCommandRules = implode("\n", array_map(
            fn (CommandRule $rule): string => $rule->toLine(),
            CommandRule::listFromConfig($this->agent->config),
        ));
        $this->reset('commandToTest', 'commandTestResult');
        $this->editKnowledgeBaseIds = $this->agent->knowledgeBases()->pluck('knowledge_bases.id')->map(fn ($id) => (string) $id)->toArray();
        $this->editEvaluationEnabled = (bool) $this->agent->evaluation_enabled;
        $this->editEvaluationSampleRate = $this->agent->evaluation_sample_rate;
        $this->editing = true;
    }

    public function cancelEdit(): void
    {
        $this->editing = false;
        $this->reset('commandToTest', 'commandTestResult');
        $this->resetValidation();
    }

    public function updatedEditCommandRules(): void
    {
        $this->commandTestResult = null;
    }

    public function updatedCommandToTest(): void
    {
        $this->commandTestResult = null;
    }

    /**
     * Show what the editor's (unsaved) rules and the agent's approvals decide
     * for a command. Nothing is run, stored or logged.
     */
    public function testCommand(): void
    {
        $this->authorize('edit-content');

        $this->commandTestResult = null;
        $this->resetValidation(['commandToTest', 'editCommandRules']);
        // Not validate(): it would clear the errors of a failed save on other fields.
        $this->validateOnly('commandToTest', ['commandToTest' => 'required|string|max:2000']);

        $rules = $this->parseCommandRules();
        if ($rules === null) {
            return;
        }

        if ($rules === []) {
            // A run without rules installs no command check, so not even a
            // hidden part is refused (ClaudeCodeSettingsBuilder).
            $this->commandTestResult = [
                'action' => CommandRuleAction::Allow->value,
                'label' => CommandRuleAction::Allow->label(),
                'matched' => [],
                'unverifiable' => false,
                'approvable' => false,
                'enforced' => false,
            ];

            return;
        }

        $config = $this->agent->config ?? [];
        $result = (new CommandRuleMatcher)->explain(
            $this->commandToTest,
            $rules,
            app(ClaudeCodeCommandRuleHook::class)->grantPrefixes($config),
        );

        // Same limits as CreatePermissionDenialProposalsAction: no approval
        // request for a sudo prefix, nor when the agent's shell is off.
        $approvable = $result['action'] === CommandRuleAction::Ask
            && ! $result['unverifiable']
            && ($config['allow_shell'] ?? true) !== false
            && array_all(
                $result['rules'],
                fn (string $prefix): bool => ClaudeCodeSettingsBuilder::isGrantableAllowRule("Bash({$prefix}:*)"),
            );

        $this->commandTestResult = [
            'action' => $result['action']->value,
            'label' => $result['action']->label(),
            'matched' => $result['matched'],
            'unverifiable' => $result['unverifiable'],
            'approvable' => $approvable,
            'enforced' => true,
        ];
    }

    /**
     * The rules typed in the editor, or null after adding the error.
     *
     * @return list<CommandRule>|null
     */
    private function parseCommandRules(): ?array
    {
        $commandRules = [];
        $lineNumber = 0;
        foreach (preg_split('/\r\n|\r|\n/', $this->editCommandRules) ?: [] as $line) {
            $lineNumber++;
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            try {
                $commandRules[] = CommandRule::fromLine($line);
            } catch (\InvalidArgumentException $e) {
                $this->addError('editCommandRules', "Line {$lineNumber}: ".$e->getMessage());

                return null;
            }
        }
        if (count($commandRules) > 100) {
            $this->addError('editCommandRules', 'At most 100 command rules are allowed.');

            return null;
        }

        return $commandRules;
    }

    public function addFallback(): void
    {
        $this->editFallbackChain[] = ['provider' => 'anthropic', 'model' => LlmDefaults::platformModel('anthropic')];
    }

    public function removeFallback(int $index): void
    {
        unset($this->editFallbackChain[$index]);
        $this->editFallbackChain = array_values($this->editFallbackChain);
    }

    public function toggleSkill(string $skillId): void
    {
        if (in_array($skillId, $this->editSkillIds)) {
            $this->editSkillIds = array_values(array_diff($this->editSkillIds, [$skillId]));
        } else {
            $this->editSkillIds[] = $skillId;
        }
    }

    public function toggleTool(string $toolId): void
    {
        if (in_array($toolId, $this->editToolIds)) {
            $this->editToolIds = array_values(array_diff($this->editToolIds, [$toolId]));
        } else {
            $this->editToolIds[] = $toolId;
        }
    }

    public function toggleGitRepository(string $repoId): void
    {
        if (in_array($repoId, $this->editGitRepositoryIds)) {
            $this->editGitRepositoryIds = array_values(array_diff($this->editGitRepositoryIds, [$repoId]));
        } else {
            $this->editGitRepositoryIds[] = $repoId;
        }
    }

    public function save(): void
    {
        $this->authorize('edit-content');

        $this->validate([
            'editName' => 'required|min:2|max:255',
            'editRole' => 'required|max:255',
            'editGoal' => 'required|max:1000',
            'editProvider' => 'required|string|max:255',
            'editModel' => 'required|max:255',
            'editEvaluationSampleRate' => 'nullable|numeric|min:0|max:1',
            'editEnvironment' => ['nullable', Rule::enum(AgentEnvironment::class)],
            'editReasoningEffort' => ['nullable', Rule::enum(ReasoningEffort::class)],
            'editUseToolSearch' => ['nullable', 'boolean'],
            'editToolJudge' => ['nullable', Rule::enum(ToolJudgeMode::class)],
            'editToolSearchTopK' => ['nullable', 'integer', 'min:1', 'max:20'],
            'editBudgetPeriod' => 'nullable|in:daily,monthly',
            'editRunCap' => 'nullable|integer|min:1|max:1000000',
            'editRunCapWindowHours' => ['required', 'integer', Rule::in(Agent::RUN_CAP_WINDOWS)],
            'editBudgetSaverProvider' => 'nullable|string|max:50|required_with:editBudgetSaverModel',
            'editBudgetSaverModel' => 'nullable|string|max:100|required_with:editBudgetSaverProvider',
            'editBudgetSaverThresholdPct' => 'nullable|integer|min:1|max:100',
        ]);

        // Spending limits: only the team owner or an admin may change them.
        $budgetChanged = $this->editBudgetCap !== $this->agent->budget_cap_credits
            || ($this->editBudgetPeriod ?: null) !== $this->agent->budget_period
            || $this->editRunCap !== $this->agent->run_cap
            || $this->editRunCapWindowHours !== $this->agent->runCapWindowHours();
        if ($budgetChanged && ! BudgetCapPermission::canChange(auth()->user(), $this->agent->team_id)) {
            // Shown on the run cap field when only the run cap or its window changed.
            $creditCapChanged = $this->editBudgetCap !== $this->agent->budget_cap_credits
                || ($this->editBudgetPeriod ?: null) !== $this->agent->budget_period;
            $this->addError($creditCapChanged ? 'editBudgetCap' : 'editRunCap', BudgetCapPermission::DENIED_MESSAGE);

            return;
        }

        $isTeamAgent = $this->agent->getAttribute('scope') === AgentScope::Team;
        // Only validate a changed owner: a former member kept as owner must not block unrelated edits.
        $ownerChanged = $this->editOwnerUserId !== (string) ($this->agent->owner_user_id ?? '');
        if ($isTeamAgent && $ownerChanged && $this->editOwnerUserId !== '' && ! $this->isTeamMember($this->editOwnerUserId)) {
            $this->addError('editOwnerUserId', 'Owner must be a member of this team.');

            return;
        }

        $commandRules = $this->parseCommandRules();
        if ($commandRules === null) {
            return;
        }

        $config = $this->agent->config ?? [];

        $ruleArrays = array_map(fn (CommandRule $rule): array => $rule->toArray(), $commandRules);
        $defaultArrays = array_map(fn (CommandRule $rule): array => $rule->toArray(), CommandRule::defaults());
        if ($ruleArrays === $defaultArrays) {
            unset($config['command_rules']);
        } else {
            $config['command_rules'] = $ruleArrays;
        }

        $filteredChain = array_filter(
            $this->editFallbackChain,
            fn ($entry) => ! empty($entry['provider']) && ! empty($entry['model']),
        );

        if (! empty($filteredChain)) {
            $config['fallback_chain'] = array_values($filteredChain);
        } else {
            unset($config['fallback_chain']);
        }

        $config['execution_tier'] = $this->editExecutionTier;

        if ($this->editUseFederation) {
            $config['use_tool_federation'] = true;
            if ($this->editFederationGroupId !== '') {
                $config['tool_federation_group_id'] = $this->editFederationGroupId;
            } else {
                unset($config['tool_federation_group_id']);
            }
        } else {
            unset($config['use_tool_federation'], $config['tool_federation_group_id']);
        }

        if ($this->editUseMemory) {
            $config['use_memory'] = true;
        } else {
            unset($config['use_memory']);
        }

        if ($this->editEnableScoutPhase) {
            $config['enable_scout_phase'] = true;
        } else {
            unset($config['enable_scout_phase']);
        }

        if ($this->editAskQuestions) {
            $config['clarification_detection_enabled'] = true;
        } else {
            unset($config['clarification_detection_enabled']);
        }

        if ($this->editToolJudge !== '') {
            $config[ToolJudgeMode::CONFIG_KEY] = $this->editToolJudge;
        } else {
            unset($config[ToolJudgeMode::CONFIG_KEY]);
        }

        $repoIds = array_values($this->editGitRepositoryIds);
        if (! empty($repoIds)) {
            // Filter to only repos belonging to the agent's team to prevent cross-tenant references
            $validRepoIds = GitRepository::where('team_id', $this->agent->team_id)
                ->whereIn('id', $repoIds)
                ->pluck('id')
                ->all();
            $config['git_repository_ids'] = $validRepoIds;
        } else {
            unset($config['git_repository_ids']);
        }

        if ($this->editReasoningEffort !== '' && $this->editReasoningEffort !== 'none') {
            $config['reasoning_effort'] = $this->editReasoningEffort;
        } else {
            unset($config['reasoning_effort']);
        }

        if ($this->editUseToolSearch) {
            $config['use_tool_search'] = true;
            $config['tool_search_top_k'] = max(1, min(20, $this->editToolSearchTopK));
        } else {
            unset($config['use_tool_search'], $config['tool_search_top_k']);
        }

        $pricing = app(CostCalculator::class)->pricing($this->editProvider, $this->editModel);

        // Build personality array
        $personality = array_filter([
            'tone' => $this->editPersonalityTone ?: null,
            'communication_style' => $this->editPersonalityCommunicationStyle ?: null,
            'traits' => $this->editPersonalityTraits
                ? array_map('trim', explode(',', $this->editPersonalityTraits))
                : null,
            'behavioral_rules' => $this->editPersonalityBehavioralRules
                ? array_filter(array_map('trim', explode("\n", $this->editPersonalityBehavioralRules)))
                : null,
            'response_format_preference' => $this->editPersonalityResponseFormat ?: null,
        ]);

        $newConfig = [
            'name' => $this->editName,
            'role' => $this->editRole,
            'goal' => $this->editGoal,
            'backstory' => $this->editBackstory ?: null,
            'taste' => $this->editTaste ?: null,
            'personality' => ! empty($personality) ? $personality : null,
            'provider' => $this->editProvider,
            'model' => $this->editModel,
            'budget_cap_credits' => $this->editBudgetCap,
            'budget_period' => $this->editBudgetPeriod ?: null,
            'run_cap' => $this->editRunCap,
            // An untouched default window stays null, so it records no revision.
            'run_cap_window_hours' => $this->editRunCapWindowHours === $this->agent->runCapWindowHours()
                ? $this->agent->run_cap_window_hours
                : $this->editRunCapWindowHours,
            'budget_saver_provider' => $this->editBudgetSaverProvider ?: null,
            'budget_saver_model' => $this->editBudgetSaverModel ?: null,
            'budget_saver_threshold_pct' => $this->editBudgetSaverThresholdPct,
            'tool_profile' => $this->editToolProfile ?: null,
            // max_credits_per_call only applied when the cloud column exists.
        ];

        if (Schema::hasColumn('agents', 'max_credits_per_call')) {
            $newConfig['max_credits_per_call'] = $this->editMaxCreditsPerCall;
        }

        // Personal agents keep their owner; only team agents get a responsible member.
        if ($isTeamAgent) {
            $newConfig['owner_user_id'] = $this->editOwnerUserId ?: null;
        }

        $newConfig = array_merge($newConfig, [
            'environment' => $this->editEnvironment ?: null,
            'evaluation_enabled' => $this->editEvaluationEnabled,
            'evaluation_sample_rate' => $this->editEvaluationEnabled ? ($this->editEvaluationSampleRate ?? 0.2) : 0.0,
            'config' => $config,
            'cost_per_1k_input' => $pricing['input'] ?? 0,
            'cost_per_1k_output' => $pricing['output'] ?? 0,
        ]);

        app(RecordAgentConfigRevisionAction::class)->execute(
            agent: $this->agent,
            newData: $newConfig,
            source: 'ui',
            userId: auth()->id(),
        );

        $this->agent->update($newConfig);

        // Sync skills
        $this->agent->skills()->sync($this->editSkillIds);

        // Sync tools
        $toolSyncData = [];
        foreach ($this->editToolIds as $index => $toolId) {
            $toolSyncData[$toolId] = ['priority' => $index];
        }
        $this->agent->tools()->sync($toolSyncData);

        // Sync knowledge bases
        $this->agent->knowledgeBases()->sync($this->editKnowledgeBaseIds);

        $this->agent->refresh();
        $this->editing = false;

        session()->flash('message', 'Agent updated successfully.');
    }

    private function isTeamMember(string $userId): bool
    {
        if (! Str::isUuid($userId)) {
            return false;
        }

        $team = Team::find($this->agent->team_id);

        return $team !== null && $team->users()->where('users.id', $userId)->exists();
    }

    public function submitFeedback(string $executionId, int $score, ?string $comment = null): void
    {
        $this->authorize('edit-content');

        $execution = AgentExecution::where('agent_id', $this->agent->id)
            ->findOrFail($executionId);

        $rating = FeedbackRating::from(max(-1, min(1, $score)));

        $output = $execution->output ? json_encode($execution->output) : null;
        $input = $execution->input ? json_encode($execution->input) : null;

        app(CreateAgentFeedbackAction::class)->execute(
            agent: $this->agent,
            teamId: $this->agent->team_id,
            rating: $rating,
            comment: $comment,
            outputSnapshot: $output ? mb_substr($output, 0, 2000) : null,
            inputSnapshot: $input ? mb_substr($input, 0, 1000) : null,
            userId: auth()->id(),
            agentExecutionId: $execution->id,
        );

        $this->dispatch('feedback-submitted', executionId: $executionId, score: $score);
        session()->flash('message', 'Feedback recorded.');
    }

    public function duplicateAgent(CloneAgentAction $action): void
    {
        $this->authorize('edit-content');

        abort_if($this->agent->team_id === null, 404);

        $clone = $action->execute($this->agent, userId: auth()->id());

        session()->flash('message', 'Agent duplicated. The copy is disabled and ready for review.');
        $this->redirect(route('agents.show', $clone));
    }

    public function deleteAgent(): void
    {
        $this->authorize('edit-content');

        $this->agent->delete();

        session()->flash('message', 'Agent deleted.');
        $this->redirect(route('agents.index'));
    }

    // ── Agent Chat Protocol tab actions ──────────────────────────────────────

    public function publishChatProtocol(string $visibility): void
    {
        $this->authorize('edit-content');

        $enum = AgentChatVisibility::tryFrom($visibility);
        if ($enum === null) {
            session()->flash('error', 'Invalid visibility value.');

            return;
        }

        app(PublishAgentManifestAction::class)
            ->execute(agent: $this->agent, visibility: $enum);

        $this->agent->refresh();
        session()->flash('message', 'Chat protocol published for this agent.');
    }

    public function revokeChatProtocol(): void
    {
        $this->authorize('edit-content');

        app(RevokeAgentManifestAction::class)
            ->execute($this->agent);

        $this->agent->refresh();
        session()->flash('message', 'Chat protocol disabled for this agent.');
    }

    public function rotateChatProtocolSecret(): void
    {
        $this->authorize('edit-content');

        $secret = app(RotateAgentChatSecretAction::class)
            ->execute($this->agent);

        $this->agent->refresh();
        session()->flash('chat_protocol_new_secret', $secret);
        session()->flash('message', 'New secret generated — copy it now; it is only shown once.');
    }

    /**
     * Switch the agent's own MCP endpoint (/mcp/agents/{agent}) on or off.
     */
    public function toggleMcpEndpoint(): void
    {
        $this->authorize('edit-content');

        $this->agent->mcp_endpoint_enabled = ! $this->agent->mcp_endpoint_enabled;
        $this->agent->save();
        $this->agent->refresh();

        session()->flash('message', $this->agent->mcp_endpoint_enabled
            ? 'MCP endpoint enabled for this agent.'
            : 'MCP endpoint disabled for this agent.');
    }

    /**
     * Toggle the enabled flag of the agent's heartbeat schedule without
     * changing the cron expression or prompt.
     */
    public function toggleHeartbeat(): void
    {
        $this->authorize('edit-content');

        $current = $this->agent->heartbeat_definition ?? [];
        $current['enabled'] = ! ($current['enabled'] ?? false);
        $this->agent->update(['heartbeat_definition' => $current]);
        $this->agent->refresh();
    }

    /**
     * Immediately dispatch the agent's heartbeat job outside the normal schedule.
     */
    public function runHeartbeatNow(): void
    {
        $this->authorize('edit-content');

        $definition = $this->agent->heartbeat_definition ?? [];

        if (empty($definition['prompt'])) {
            session()->flash('error', 'No heartbeat prompt configured.');

            return;
        }

        ExecuteAgentHeartbeatJob::dispatch(
            $this->agent->id,
            $this->agent->team_id,
            $definition['prompt'],
            auth()->id(),
        );

        session()->flash('message', 'Heartbeat dispatched.');
    }

    /**
     * Open the heartbeat schedule editor, prefilling from the current definition.
     */
    public function startEditHeartbeat(): void
    {
        $this->authorize('edit-content');

        $definition = $this->agent->heartbeat_definition ?? [];
        $this->heartbeatCron = $definition['cron'] ?? '0 * * * *';
        $this->heartbeatPrompt = $definition['prompt'] ?? '';
        $this->heartbeatEnabled = (bool) ($definition['enabled'] ?? false);
        $this->editingHeartbeat = true;
        $this->resetValidation();
    }

    public function cancelEditHeartbeat(): void
    {
        $this->editingHeartbeat = false;
        $this->resetValidation();
    }

    /**
     * Persist the agent's heartbeat schedule via the same path the
     * agent_heartbeat_update MCP tool uses: validate the cron expression,
     * enforce the 5-minute minimum interval, and store the AgentHeartbeatTask.
     */
    public function saveHeartbeat(): void
    {
        $this->authorize('edit-content');

        $this->validate([
            'heartbeatCron' => 'required|string|max:100',
            'heartbeatPrompt' => 'required|string|max:2000',
            'heartbeatEnabled' => 'boolean',
        ]);

        try {
            $expr = new CronExpression($this->heartbeatCron);
        } catch (\InvalidArgumentException $e) {
            $this->addError('heartbeatCron', 'Invalid cron expression: '.$e->getMessage());

            return;
        }

        // Mirror the MCP tool: refuse schedules firing more often than every 5 minutes.
        $now = new \DateTimeImmutable;
        $next = $expr->getNextRunDate($now);
        $afterNext = $expr->getNextRunDate($next);
        if ($afterNext->getTimestamp() - $next->getTimestamp() < 300) {
            $this->addError('heartbeatCron', 'Heartbeat schedule must fire no more than once every 5 minutes.');

            return;
        }

        $task = new AgentHeartbeatTask(
            enabled: $this->heartbeatEnabled,
            cron: $this->heartbeatCron,
            prompt: $this->heartbeatPrompt,
            nextRunAt: null, // reset so it fires on the next evaluation cycle
        );

        $this->agent->update(['heartbeat_definition' => $task->toArray()]);
        $this->agent->refresh();
        $this->editingHeartbeat = false;

        session()->flash('message', 'Heartbeat schedule saved.');
    }

    /**
     * Queue a real, recorded run of the agent with the typed task.
     */
    public function runTask(): void
    {
        $this->authorize('edit-content');
        abort_unless($this->agent->team_id === auth()->user()->current_team_id, 403);

        $this->runTaskInput = trim($this->runTaskInput);
        $this->validate(['runTaskInput' => 'required|string|max:10000']);

        $this->agent->refresh();
        $userId = (string) auth()->id();

        // Early feedback only: the job and ExecuteAgentAction check again.
        $refusal = $this->runTaskRefusal($userId);
        if ($refusal !== null) {
            $this->addError('runTaskInput', $refusal);

            return;
        }

        $lock = Cache::lock(RunAgentTaskJob::lockKey($this->agent->id, $userId), self::RUN_TASK_WAIT_SECONDS);
        if (! $lock->get()) {
            $this->addError('runTaskInput', 'A run you started for this agent is already in progress.');

            return;
        }

        $runId = (string) Str::uuid();

        try {
            RunAgentTaskJob::dispatch(
                $this->agent->id,
                $this->agent->team_id,
                $userId,
                $this->runTaskInput,
                $runId,
                $lock->owner(),
            );
        } catch (\Throwable $e) {
            $lock->release();

            throw $e;
        }

        $this->runTaskId = $runId;
        $this->runTaskStartedAt = (int) now()->timestamp;
        $this->runTaskResult = null;
        $this->runTaskInput = '';

        Cache::put(
            RunAgentTaskJob::latestRunKey($this->agent->id, $userId),
            ['run_id' => $runId, 'started_at' => $this->runTaskStartedAt],
            RunAgentTaskJob::RESULT_TTL_SECONDS,
        );
    }

    /**
     * Pick up the user's latest run after a reload: the Executions tab does not show outputs.
     */
    private function restoreLatestRunTask(): void
    {
        $latest = Cache::get(RunAgentTaskJob::latestRunKey($this->agent->id, (string) auth()->id()));

        if (is_array($latest)) {
            $this->runTaskId = $latest['run_id'];
            $this->runTaskStartedAt = $latest['started_at'];
        }
    }

    private function runTaskRefusal(string $userId): ?string
    {
        if (Team::isHaltedById($this->agent->team_id)) {
            return RunAgentTaskJob::HALTED_MESSAGE;
        }

        if ($this->agent->status === AgentStatus::Disabled) {
            return ExecuteAgentAction::DISABLED_ERROR;
        }

        if (! $this->agent->hasBudgetRemaining()) {
            $resetsAt = $this->agent->resetsAt();

            return 'Agent budget cap reached.'
                .($resetsAt ? ' It resets on '.$resetsAt->format('Y-m-d H:i').' UTC.' : '');
        }

        return app(MemberSpendLimit::class)->check($this->agent->team_id, $userId);
    }

    /**
     * State of the run started from this page, or null when there is none.
     *
     * @return array{status: string, text: string}|null
     */
    private function runTaskState(): ?array
    {
        if ($this->runTaskId === null) {
            return null;
        }

        $result = $this->runTaskResult ??= Cache::get(RunAgentTaskJob::resultKey($this->runTaskId));

        if ($result === null) {
            $waited = (int) now()->timestamp - (int) $this->runTaskStartedAt;

            return ['status' => $waited >= self::RUN_TASK_WAIT_SECONDS ? 'timed_out' : 'pending', 'text' => ''];
        }

        if (isset($result['message'])) {
            return ['status' => 'failed', 'text' => (string) $result['message']];
        }

        $execution = AgentExecution::withoutGlobalScopes()
            ->where('agent_id', $this->agent->id)
            ->where('team_id', $this->agent->team_id)
            ->find($result['execution_id'] ?? null);

        if (! $execution instanceof AgentExecution) {
            return ['status' => 'failed', 'text' => 'The run result is not available. Check the Executions tab.'];
        }

        // A degraded run holds a canned notice, not a model answer: the API and MCP report it as failed too.
        $degraded = data_get($execution->quality_details, 'degraded') !== null;

        return match ($execution->status) {
            'completed' => [
                'status' => $degraded ? 'failed' : 'completed',
                'text' => $this->replayOutputText($execution->output),
            ],
            'awaiting_clarification' => [
                'status' => 'awaiting_clarification',
                'text' => (string) ($execution->output['question'] ?? ''),
            ],
            default => ['status' => 'failed', 'text' => (string) $execution->error_message],
        };
    }

    /**
     * Run the agent through a single LLM completion without persisting any
     * execution record, artifact, or AiRun row (DryRunAgentAction).
     */
    public function dryRun(): void
    {
        $this->authorize('edit-content');

        $this->validate([
            'dryRunInput' => 'required|string|min:1|max:10000',
        ]);

        $this->dryRunResult = null;
        $this->dryRunError = null;
        $this->replayOriginal = null;

        try {
            $this->dryRunResult = app(DryRunAgentAction::class)->execute(
                agent: $this->agent,
                userMessage: $this->dryRunInput,
                userId: (string) auth()->id(),
            );
        } catch (\InvalidArgumentException $e) {
            $this->dryRunError = $e->getMessage();
        }
    }

    /**
     * Re-run a past execution's text input through a dry run with the agent's
     * current prompt, model and rules, and keep the original output next to it.
     * Nothing is persisted (DryRunAgentAction).
     */
    public function replayExecution(string $executionId): void
    {
        $this->authorize('edit-content');

        // Switch first so "not found" / "no text input" errors are visible:
        // dryRunError only renders in the Dry Run panel on the heartbeat tab.
        $this->activeTab = 'heartbeat';
        $this->dryRunResult = null;
        $this->dryRunError = null;
        $this->replayOriginal = null;

        // Non-UUID ids would make PostgreSQL throw on the uuid column.
        $execution = Str::isUuid($executionId)
            ? AgentExecution::withoutGlobalScopes()
                ->where('team_id', $this->agent->team_id)
                ->where('agent_id', $this->agent->id)
                ->find($executionId)
            : null;

        if (! $execution instanceof AgentExecution) {
            $this->dryRunError = 'Run not found for this agent.';

            return;
        }

        $text = $this->replayInputText($execution->input);
        if ($text === null) {
            $this->dryRunError = 'This run has no text input to replay.';

            return;
        }

        $this->dryRunInput = $text;

        $this->dryRun();

        if ($this->dryRunError === null && $this->dryRunResult !== null) {
            $this->replayOriginal = [
                'execution_id' => $execution->id,
                'status' => (string) $execution->status,
                'output' => $this->replayOutputText($execution->output),
                'cost_credits' => (int) $execution->cost_credits,
                'duration_ms' => (int) $execution->duration_ms,
                'created_at' => $execution->created_at?->toIso8601String(),
            ];
        }
    }

    /**
     * @param  array<string, mixed>|null  $input
     */
    private function replayInputText(?array $input): ?string
    {
        foreach (['task', 'message', 'prompt', 'content'] as $key) {
            $value = $input[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $output
     */
    private function replayOutputText(?array $output): string
    {
        if ($output === null) {
            return '';
        }

        if (isset($output['result']) && is_string($output['result'])) {
            return $output['result'];
        }

        if (isset($output['response']) && is_string($output['response'])) {
            return $output['response'];
        }

        return (string) json_encode($output, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /**
     * Input, output and error of one listed run, ready for display.
     *
     * @return array<string, array{text: string, truncated: bool}>
     */
    private function executionDetail(AgentExecution $execution): array
    {
        // Decoded JSON is not always an array; one odd row must not break the page.
        $input = $execution->getAttribute('input');
        $output = $execution->getAttribute('output');

        $texts = [
            'input' => match (true) {
                is_array($input) => $this->replayInputText($input)
                    ?? ($input === [] ? '' : (string) json_encode($input, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)),
                $input === null || is_string($input) => (string) $input,
                default => (string) json_encode($input),
            },
            'output' => match (true) {
                $output === null || is_array($output) => $this->replayOutputText($output),
                is_string($output) => $output,
                default => (string) json_encode($output),
            },
            'error' => $this->redactedError((string) $execution->error_message),
        ];

        return array_map(fn (string $text): array => [
            'text' => mb_substr($text, 0, self::RUN_DETAIL_LIMIT),
            'truncated' => mb_strlen($text) > self::RUN_DETAIL_LIMIT,
        ], $texts);
    }

    /** Redaction on save never covers error_message, so it is redacted here. */
    private function redactedError(string $error): string
    {
        try {
            return (string) app(SecretRedactor::class)->redact($error);
        } catch (\Throwable $e) {
            report($e);

            return SecretRedactor::FAILED;
        }
    }

    public function saveHook(): void
    {
        $this->authorize('edit-content');

        $this->validate([
            'hookName' => 'required|string|max:255',
            'hookPosition' => 'required|string',
            'hookType' => 'required|string',
            'hookPriority' => 'required|integer|min:0|max:999',
        ]);

        $config = json_decode($this->hookConfigJson, true) ?? [];

        $data = [
            'team_id' => auth()->user()->current_team_id,
            'agent_id' => $this->agent->id,
            'name' => $this->hookName,
            'position' => $this->hookPosition,
            'type' => $this->hookType,
            'config' => $config,
            'priority' => $this->hookPriority,
            'enabled' => true,
        ];

        if ($this->editingHookId) {
            AgentHook::where('id', $this->editingHookId)->update($data);
        } else {
            AgentHook::create($data);
        }

        $this->resetHookForm();
    }

    public function editHook(string $hookId): void
    {
        $hook = AgentHook::findOrFail($hookId);
        $this->editingHookId = $hook->id;
        $this->hookName = $hook->name;
        $this->hookPosition = $hook->position->value;
        $this->hookType = $hook->type->value;
        $this->hookConfigJson = json_encode($hook->config, JSON_PRETTY_PRINT);
        $this->hookPriority = $hook->priority;
        $this->showHookForm = true;
    }

    public function toggleHook(string $hookId): void
    {
        $this->authorize('edit-content');

        $hook = AgentHook::findOrFail($hookId);
        $hook->update(['enabled' => ! $hook->enabled]);
    }

    public function deleteHook(string $hookId): void
    {
        $this->authorize('edit-content');

        AgentHook::where('id', $hookId)->delete();
    }

    public function resetHookForm(): void
    {
        $this->showHookForm = false;
        $this->editingHookId = null;
        $this->hookName = '';
        $this->hookPosition = 'pre_execute';
        $this->hookType = 'prompt_injection';
        $this->hookConfigJson = '{}';
        $this->hookPriority = 100;
    }

    // ── System Prompt Template ──

    public function addRule(): void
    {
        if (trim($this->newRule) !== '') {
            $this->templateRules[] = trim($this->newRule);
            $this->newRule = '';
        }
    }

    public function removeRule(int $index): void
    {
        unset($this->templateRules[$index]);
        $this->templateRules = array_values($this->templateRules);
    }

    public function saveIdentityTemplate(): void
    {
        $this->authorize('edit-content');

        if (! $this->useStructuredTemplate) {
            $this->agent->update(['system_prompt_template' => null]);
            $this->dispatch('notify', message: 'Switched to classic mode', type: 'success');

            return;
        }

        $this->agent->update([
            'system_prompt_template' => [
                'personality' => $this->templatePersonality,
                'rules' => $this->templateRules,
                'context_injection' => $this->templateContextInjection,
                'output_format' => $this->templateOutputFormat,
            ],
        ]);
        $this->dispatch('notify', message: 'Identity template saved', type: 'success');
    }

    // ── Agent Memories ──

    /** @return Collection<int, Memory> */
    public function getAgentMemoriesProperty(): Collection
    {
        return Memory::withoutGlobalScopes()
            ->where('agent_id', $this->agent->id)
            ->where('team_id', $this->agent->team_id)
            ->latest()
            ->take(50)
            ->get();
    }

    // ── Tool Approval ──

    public function updateToolApproval(string $toolId, string $mode, int $timeout = 30, string $timeoutAction = 'deny'): void
    {
        $this->authorize('edit-content');

        if (! $this->agent->tools()->where('tools.id', $toolId)->exists()) {
            return;
        }

        $this->agent->tools()->updateExistingPivot($toolId, [
            'approval_mode' => ToolApprovalMode::from($mode),
            'approval_timeout_minutes' => $timeout,
            'approval_timeout_action' => ApprovalTimeoutAction::from($timeoutAction),
        ]);
        $this->dispatch('agent-tool-settings-changed');
        $this->dispatch('notify', message: 'Tool approval settings updated', type: 'success');
    }

    /** Re-renders the page after the argument rules card saved, so the log-only lines are current. */
    #[On('agent-tool-rules-saved')]
    public function refreshToolRules(): void {}

    public function downloadToolApprovalsYaml(): StreamedResponse
    {
        $this->authorize('edit-content');
        abort_unless($this->agent->team_id === auth()->user()->current_team_id, 403);

        $yaml = app(AgentToolApprovalYamlSerializer::class)->serialize($this->agent);
        $filename = (Str::slug((string) ($this->agent->slug ?: $this->agent->name)) ?: 'agent').'.tool-approvals.yaml';

        return response()->streamDownload(function () use ($yaml): void {
            echo $yaml;
        }, $filename, ['Content-Type' => 'application/yaml']);
    }

    public function importToolApprovalsYaml(): void
    {
        $this->authorize('edit-content');
        abort_unless($this->agent->team_id === auth()->user()->current_team_id, 403);

        $entries = app(AgentToolApprovalYamlSerializer::class)->parse($this->toolApprovalYamlImport);

        /** @var array<string, list<string>> $idsBySlug */
        $idsBySlug = [];
        foreach ($this->agent->tools()->get() as $tool) {
            $idsBySlug[(string) $tool->slug][] = (string) $tool->id;
        }

        $updates = [];
        foreach ($entries as $entry) {
            $ids = $idsBySlug[$entry['slug']] ?? [];
            if (count($ids) !== 1) {
                throw ValidationException::withMessages([
                    AgentToolApprovalYamlSerializer::ERROR_KEY => $ids === []
                        ? 'Tool "'.$entry['slug'].'" is not attached to this agent.'
                        : 'Tool "'.$entry['slug'].'" matches more than one attached tool.',
                ]);
            }
            $updates[$ids[0]] = $entry;
        }

        DB::transaction(function () use ($updates): void {
            foreach ($updates as $toolId => $entry) {
                $this->agent->tools()->updateExistingPivot($toolId, [
                    'approval_mode' => ToolApprovalMode::from($entry['approval_mode']),
                    'approval_timeout_minutes' => $entry['approval_timeout_minutes'],
                    'approval_timeout_action' => ApprovalTimeoutAction::from($entry['approval_timeout_action']),
                    'approval_conditions' => $entry['approval_conditions'],
                ]);
            }
        });

        $this->toolApprovalYamlImport = '';
        $this->dispatch('agent-tool-settings-changed');
        $this->dispatch('notify', message: 'Tool approval settings imported', type: 'success');
    }

    // ── Config history ──

    public function confirmRestoreRevision(string $revisionId): void
    {
        $this->authorize('edit-content');
        abort_unless($this->agent->team_id === auth()->user()->current_team_id, 403);

        $revision = $this->findRevision($revisionId);

        $this->agent->refresh();
        $this->resetValidation('restoreRevision');
        $this->restoringRevisionId = $revision->id;
        $this->restoreComparedHash = app(AgentConfigDiffPresenter::class)->hash($this->currentConfigValues($revision));
    }

    public function cancelRestoreRevision(): void
    {
        $this->restoringRevisionId = null;
        $this->restoreComparedHash = null;
        $this->resetValidation('restoreRevision');
    }

    /**
     * Put back the configuration from before the revision shown in the confirmation.
     */
    public function restoreRevision(): void
    {
        $this->authorize('edit-content');
        abort_unless($this->agent->team_id === auth()->user()->current_team_id, 403);

        if ($this->restoringRevisionId === null) {
            return;
        }

        $revision = $this->findRevision($this->restoringRevisionId);
        $this->agent->refresh();
        $this->resetValidation('restoreRevision');

        $presenter = app(AgentConfigDiffPresenter::class);
        $current = $this->currentConfigValues($revision);
        $changes = $presenter->diff($this->snapshotBefore($revision), $current);

        if ($changes === []) {
            $this->cancelRestoreRevision();
            session()->flash('message', 'Nothing to restore: the agent already has these values.');

            return;
        }

        $hash = $presenter->hash($current);
        if ($hash !== $this->restoreComparedHash) {
            $this->restoreComparedHash = $hash;
            $this->addError('restoreRevision', 'The agent changed since you opened this. Review the updated values and confirm again.');

            return;
        }

        $changedFields = array_column($changes, 'label');
        $limitChanged = array_intersect($changedFields, ['budget_cap_credits', 'budget_period', 'run_cap']) !== [];
        if (in_array('run_cap_window_hours', $changedFields, true)) {
            // An unset window means the default one, so null and 24 are the same limit, as in save().
            $restoredWindow = new Agent(['run_cap_window_hours' => $this->snapshotBefore($revision)['run_cap_window_hours']]);
            $limitChanged = $limitChanged || $restoredWindow->runCapWindowHours() !== $this->agent->runCapWindowHours();
        }
        if ($limitChanged && ! BudgetCapPermission::canChange(auth()->user(), $this->agent->team_id)) {
            $this->addError('restoreRevision', BudgetCapPermission::DENIED_MESSAGE);

            return;
        }

        app(RollbackAgentConfigAction::class)->execute($this->agent, $revision, auth()->id());

        $this->agent->refresh();
        // A stale edit form must not overwrite the restored values.
        $this->editing = false;
        $this->cancelRestoreRevision();
        session()->flash('message', 'Configuration restored.');
    }

    private function findRevision(string $revisionId): AgentConfigRevision
    {
        // A non-UUID would raise a PostgreSQL 22P02 (500), so check before querying.
        $revision = Str::isUuid($revisionId)
            ? AgentConfigRevision::withoutGlobalScopes()
                ->where('agent_id', $this->agent->id)
                ->where('team_id', $this->agent->team_id)
                ->find($revisionId)
            : null;

        abort_unless($revision instanceof AgentConfigRevision, 404);

        return $revision;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotBefore(AgentConfigRevision $revision): array
    {
        return (array) $revision->getAttribute('before_config');
    }

    /**
     * The agent's current values for the fields stored in a revision.
     *
     * @return array<string, mixed>
     */
    private function currentConfigValues(AgentConfigRevision $revision): array
    {
        $values = [];
        foreach (array_keys($this->snapshotBefore($revision)) as $key) {
            $values[$key] = $this->agent->getAttribute($key);
        }

        return $values;
    }

    // ── Export ──

    public function exportWorkspace(): StreamedResponse
    {
        $this->authorize('edit-content');

        $action = app(ExportAgentWorkspaceAction::class);
        $path = $action->execute($this->agent, $this->exportFormat, $this->exportIncludeMemories);

        return response()->download($path)->deleteFileAfterSend();
    }

    public function render()
    {
        $skills = $this->agent->skills()->get();
        $tools = $this->agent->tools()->get();

        $executions = AgentExecution::where('agent_id', $this->agent->id)
            ->with('triggeredBy:id,name')
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        // A linked run can be older than the listed ones: add it so the link still opens it.
        if ($this->openRunId !== null && ! $executions->contains('id', $this->openRunId)) {
            $linkedRun = AgentExecution::where('agent_id', $this->agent->id)
                ->with('triggeredBy:id,name')
                ->whereKey($this->openRunId)
                ->first();

            if ($linkedRun !== null) {
                $executions->push($linkedRun);
            }
        }

        $feedbackByExecution = AgentFeedback::where('agent_id', $this->agent->id)
            ->whereIn('agent_execution_id', $executions->pluck('id'))
            ->get()
            ->keyBy('agent_execution_id');

        $resolver = app(ProviderResolver::class);
        $team = auth()->user()->currentTeam;
        $resolvedProvider = $resolver->resolveWithSource(agent: $this->agent, team: $team);
        $providers = $resolver->availableProviders($team);

        // Append team's custom endpoints as selectable providers
        foreach ($resolver->customEndpointsForTeam($team) as $ep) {
            $models = [];
            foreach ($ep->credentials['models'] ?? [] as $m) {
                $models[$m] = ['label' => $m, 'input_cost' => 0, 'output_cost' => 0];
            }
            $providers["custom_endpoint:{$ep->name}"] = [
                'name' => $ep->name.' (Custom)',
                'models' => $models,
            ];
        }

        // Enrich local LLM providers with dynamically discovered models
        foreach ($providers as $key => &$providerData) {
            if (! empty($providerData['http_local'])) {
                $providerData['models'] = $resolver->modelsForProvider($key, $team);
            }
        }
        unset($providerData);

        $availableSkills = Skill::where('status', 'active')->orderBy('name')->get();
        $teamId = auth()->user()->current_team_id;
        $availableTools = Tool::where('status', 'active')
            ->where(function ($q) use ($teamId) {
                $q->where('is_platform', false)
                    ->orWhereHas('activations', function ($q2) use ($teamId) {
                        $q2->where('team_id', $teamId)->where('status', 'active');
                    });
            })
            ->orderBy('name')
            ->get();

        $revisions = AgentConfigRevision::withoutGlobalScopes()
            ->where('agent_id', $this->agent->id)
            ->where('team_id', $this->agent->team_id)
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        $revisionDiffs = [];
        $restoreRows = null;
        if ($this->activeTab === 'history') {
            $presenter = app(AgentConfigDiffPresenter::class);

            foreach ($revisions as $revision) {
                $revisionDiffs[$revision->id] = $presenter->diff(
                    $this->snapshotBefore($revision),
                    (array) $revision->getAttribute('after_config'),
                    array_values((array) $revision->getAttribute('changed_keys')),
                );
            }

            // The open revision may have dropped out of the listed 20, so look it up on its own.
            if ($this->restoringRevisionId !== null) {
                $restoring = $this->findRevision($this->restoringRevisionId);
                $restoreRows = $presenter->diff($this->snapshotBefore($restoring), $this->currentConfigValues($restoring));
            }
        }

        $runtimeState = AgentRuntimeState::withoutGlobalScopes()
            ->where('agent_id', $this->agent->id)
            ->first();

        // Compute average LLM steps over last 5 executions for tool loop warning badge.
        $avgSteps = AgentExecution::where('agent_id', $this->agent->id)
            ->where('status', 'completed')
            ->orderByDesc('created_at')
            ->limit(5)
            ->avg('llm_steps_count') ?? 0;

        $teamId = auth()->user()->current_team_id;

        $bridgeOffline = BridgeNotConnectedException::usesBridge($resolvedProvider['provider'])
            && app(BridgeRouter::class)->activeConnections((string) $teamId)->isEmpty();

        $availableGitRepositories = GitRepository::where('team_id', $teamId)
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        $availableKnowledgeBases = KnowledgeBase::where('team_id', $teamId)
            ->withCount('chunks')
            ->orderBy('name')
            ->get();

        $hooks = AgentHook::where('agent_id', $this->agent->id)
            ->orWhere(function ($q) {
                $q->whereNull('agent_id')
                    ->where('team_id', auth()->user()->current_team_id);
            })
            ->orderBy('position')
            ->orderBy('priority')
            ->get();

        $recentToolSearches = ($this->agent->config['use_tool_search'] ?? false)
            ? ToolSearchLog::where('agent_id', $this->agent->id)
                ->orderBy('created_at', 'desc')
                ->take(5)
                ->get()
            : collect();

        // log_only rule matches in the last 7 days: [tool_id][rule_key] => count.
        // Grouped in PHP so no JSON SQL is needed (Postgres and sqlite).
        $logOnlyMatchCounts = [];
        $observations = AuditEntry::withoutGlobalScopes()
            ->where('team_id', $this->agent->team_id)
            ->where('subject_type', Agent::class)
            ->where('subject_id', $this->agent->id)
            ->where('event', ToolApprovalGate::AUDIT_EVENT_OBSERVED)
            ->where('created_at', '>=', now()->subDays(7))
            ->limit(5000)
            ->pluck('properties');
        foreach ($observations as $properties) {
            $properties = is_array($properties) ? $properties : [];
            $toolId = $properties['tool_id'] ?? null;
            $ruleKey = $properties['rule_key'] ?? null;
            if (is_string($toolId) && is_string($ruleKey)) {
                $logOnlyMatchCounts[$toolId][$ruleKey] = ($logOnlyMatchCounts[$toolId][$ruleKey] ?? 0) + 1;
            }
        }

        // The owner picker only exists in the edit form of team-scope agents.
        $agentTeam = $this->editing && $this->agent->getAttribute('scope') === AgentScope::Team
            ? Team::find($this->agent->team_id)
            : null;

        return view('livewire.agents.agent-detail-page', [
            'skills' => $skills,
            'tools' => $tools,
            'executions' => $executions,
            'executionDetails' => $this->activeTab === 'executions'
                ? $executions->mapWithKeys(fn (AgentExecution $execution): array => [$execution->id => $this->executionDetail($execution)])->all()
                : [],
            'feedbackByExecution' => $feedbackByExecution,
            'providers' => $providers,
            'availableSkills' => $availableSkills,
            'availableTools' => $availableTools,
            'revisions' => $revisions,
            'revisionDiffs' => $revisionDiffs,
            'restoreRows' => $restoreRows,
            'runtimeState' => $runtimeState,
            'resolvedProvider' => $resolvedProvider,
            'avgSteps' => (float) $avgSteps,
            'availableGitRepositories' => $availableGitRepositories,
            'availableKnowledgeBases' => $availableKnowledgeBases,
            'hooks' => $hooks,
            'recentToolSearches' => $recentToolSearches,
            'bridgeOffline' => $bridgeOffline,
            'runTaskState' => $this->runTaskState(),
            'logOnlyMatchCounts' => $logOnlyMatchCounts,
            'bridgeDownloadUrl' => BridgeNotConnectedException::DOWNLOAD_URL,
            'teamMembers' => $agentTeam
                ? $agentTeam->users()->orderBy('name')->get(['users.id', 'users.name'])
                : collect(),
        ])->layout('layouts.app', ['header' => $this->agent->name]);
    }
}
