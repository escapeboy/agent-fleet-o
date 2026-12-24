<?php

namespace App\Livewire\Teams;

use App\Domain\Bridge\Actions\TerminateBridgeConnection;
use App\Domain\Bridge\Enums\BridgeConnectionStatus;
use App\Domain\Bridge\Models\BridgeConnection;
use App\Domain\Budget\Services\TeamSpendLimit;
use App\Domain\Shared\Actions\TestProviderCredentialAction;
use App\Domain\Shared\Models\TeamProviderCredential;
use App\Domain\Shared\Services\SsrfGuard;
use App\Domain\Shared\Services\TeamFeatures;
use App\Domain\Telegram\Actions\RegisterTelegramBotAction;
use App\Domain\Telegram\Models\TelegramBot;
use App\Infrastructure\AI\Services\LocalLlmUrlValidator;
use App\Infrastructure\AI\Services\ManagedModelDiscovery;
use App\Infrastructure\AI\Services\ProviderKeyVerifier;
use App\Infrastructure\AI\Services\ProviderResolver;
use App\Infrastructure\Auth\SanctumTokenIssuer;
use App\Infrastructure\Telemetry\TenantTracerProviderFactory;
use App\Infrastructure\Telemetry\TenantTracerTester;
use App\Models\GlobalSetting;
use App\Support\LlmDefaults;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Component;

class TeamSettingsPage extends Component
{
    /**
     * First-party LLM providers available for BYOK credentials.
     * Shared between base and cloud — change here, both update automatically.
     * Free-tier providers listed first for better onboarding UX.
     */
    protected const BYOK_PROVIDERS = ['groq', 'openrouter', 'google', 'openai', 'anthropic'];

    protected const PROVIDER_LABELS = [
        'groq' => 'Groq',
        'openrouter' => 'OpenRouter',
        'google' => 'Google',
        'openai' => 'OpenAI',
        'anthropic' => 'Anthropic',
    ];

    public string $teamName = '';

    public string $teamSlug = '';

    // Provider credentials form
    public string $credProvider = 'openai';

    public string $credApiKey = '';

    // LLM services defaults
    public string $defaultProvider = '';

    public string $defaultModel = '';

    // Assistant LLM
    public string $assistantProvider = 'anthropic';

    public string $assistantModel = '';

    // Media analysis
    public bool $mediaAnalysisEnabled = false;

    // Format & brand guide — injected into content-generation prompts
    public string $formatGuide = '';

    // Chatbot feature toggle
    public bool $chatbotEnabled = false;

    // Approval settings
    public int $approvalTimeoutHours = 48;

    public bool $approvalChatLinks = false;

    // Billing & limits
    public string $maxCreditsPerCall = '';

    public string $creditMarginMultiplier = '';

    // Bridge routing
    public string $bridgeRoutingMode = 'auto';

    public ?string $preferredBridgeId = null;

    public array $agentRouting = [];

    // Bridge HTTP tunnel connect form
    public string $connectUrl = '';

    public string $connectLabel = '';

    public string $connectSecret = '';

    public string $connectTunnelProvider = 'cloudflare';

    public bool $showConnectForm = false;

    // AI Features
    public bool $autoSkillProposeEnabled = true;

    public int $autoSkillProposeMinStages = 5;

    public int $autoSkillProposeDailyCap = 5;

    public bool $contextCompressionEnabled = true;

    public int $contextCompressionThreshold = 30000;

    public bool $autonomousEvolutionEnabled = true;

    public bool $hybridRetrievalEnabled = true;

    public bool $scoutPhaseEnabled = false;

    public bool $contextCompactionEnabled = true;

    public int $experimentTtlMinutes = 120;

    // Model allowlist
    public string $allowedModelsInput = '';

    // Session TTL
    public int $maxSessionDurationMinutes = 0;

    // Team-wide AI spend limit (credits; empty = no limit)
    public string $teamSpendCapDaily = '';

    public string $teamSpendCapMonthly = '';

    public bool $teamSpendCapAllowUnpriced = false;

    // MCP tool preferences
    public string $mcpToolProfile = 'full';

    public array $mcpToolsEnabled = [];

    // Observability (per-team OTLP export)
    public bool $observabilityEnabled = false;

    public string $observabilityEndpoint = '';

    public string $observabilityToken = '';

    public bool $observabilityTokenIsSet = false;

    public float $observabilitySampleRate = 1.0;

    public string $observabilityServiceName = '';

    // Sprint 18 — last probe outcome surfaced as a badge
    public ?string $lastProbeAt = null;

    public ?string $lastProbeStatus = null;

    public ?bool $lastProbeOk = null;

    public ?string $lastProbeMessage = null;

    // Data privacy — mask PII before cloud provider calls
    public bool $piiRedactionEnabled = false;

    public string $toolInputScanMode = 'annotate';

    // API token form
    public string $tokenName = '';

    /** Token lifetime choice: '7', '30', '90', '365', 'custom' or 'never'. */
    public string $tokenLifetime = '30';

    public ?int $tokenCustomDays = null;

    public ?string $newToken = null;

    public function mount(): void
    {
        $team = auth()->user()->currentTeam;

        if (! $team) {
            $this->redirect(route('dashboard'), navigate: true);

            return;
        }

        $this->teamName = $team->name;
        $this->teamSlug = $team->slug;

        $settings = $team->settings ?? [];
        $this->defaultProvider = $settings['default_llm_provider'] ?? '';
        $this->defaultModel = $settings['default_llm_model'] ?? '';
        $this->assistantProvider = $settings['assistant_llm_provider'] ?? GlobalSetting::get('assistant_llm_provider', 'anthropic') ?? 'anthropic';
        $this->assistantModel = $settings['assistant_llm_model'] ?? GlobalSetting::get('assistant_llm_model') ?? LlmDefaults::platformModel();
        $this->mediaAnalysisEnabled = (bool) ($settings['media_analysis_enabled'] ?? GlobalSetting::get('media_analysis_enabled', false));
        $this->approvalTimeoutHours = (int) ($settings['approval_timeout_hours'] ?? GlobalSetting::get('approval_timeout_hours', 48));
        $this->chatbotEnabled = (bool) ($settings['chatbot_enabled'] ?? false);
        $this->approvalChatLinks = ($settings['approval_chat_links'] ?? false) === true;
        $this->formatGuide = (string) ($settings['format_guide'] ?? '');
        $this->piiRedactionEnabled = (bool) ($settings['pii_redaction_enabled'] ?? config('ai_safety.pii_redaction.default', false));
        $this->toolInputScanMode = (string) ($settings['tool_input_scan_mode'] ?? 'annotate');

        // Billing & limits — only meaningful in cloud builds (columns may not exist in community).
        if (Schema::hasColumn('teams', 'max_credits_per_call')) {
            $this->maxCreditsPerCall = $team->max_credits_per_call !== null
                ? (string) $team->max_credits_per_call
                : '';
        }
        if (Schema::hasColumn('teams', 'credit_margin_multiplier')) {
            $this->creditMarginMultiplier = $team->credit_margin_multiplier !== null
                ? (string) $team->credit_margin_multiplier
                : '';
        }

        // AI Features
        $this->autoSkillProposeEnabled = (bool) ($settings['auto_skill_propose_enabled'] ?? config('skills.auto_propose.enabled', true));
        $this->autoSkillProposeMinStages = (int) ($settings['auto_skill_propose_min_stages'] ?? config('skills.auto_propose.min_stages', 5));
        $this->autoSkillProposeDailyCap = (int) ($settings['auto_skill_propose_daily_cap'] ?? config('skills.auto_propose.daily_cap', 5));
        $this->contextCompressionEnabled = (bool) ($settings['context_compression_enabled'] ?? config('experiments.context_compression.enabled', true));
        $this->contextCompressionThreshold = (int) ($settings['context_compression_threshold'] ?? config('experiments.context_compression.threshold_tokens', 30000));
        $this->autonomousEvolutionEnabled = (bool) ($settings['autonomous_evolution_enabled'] ?? config('skills.autonomous_evolution.enabled', true));
        $this->hybridRetrievalEnabled = (bool) ($settings['hybrid_retrieval_enabled'] ?? config('skills.hybrid_retrieval.enabled', true));
        $this->scoutPhaseEnabled = (bool) ($settings['scout_phase_enabled'] ?? config('agent.scout_phase.enabled', false));
        $this->contextCompactionEnabled = (bool) ($settings['context_compaction_enabled'] ?? config('context_compaction.enabled', true));
        $this->experimentTtlMinutes = (int) ($settings['experiment_ttl_minutes'] ?? config('experiments.default_ttl_minutes', 120));
        $this->allowedModelsInput = implode("\n", $team->allowed_models ?? []);
        $this->maxSessionDurationMinutes = (int) ($settings['max_session_duration_minutes'] ?? 0);
        $this->teamSpendCapDaily = isset($settings['spend_cap_daily_credits']) ? (string) $settings['spend_cap_daily_credits'] : '';
        $this->teamSpendCapMonthly = isset($settings['spend_cap_monthly_credits']) ? (string) $settings['spend_cap_monthly_credits'] : '';
        $this->teamSpendCapAllowUnpriced = ($settings['spend_cap_allow_unpriced_models'] ?? false) === true;

        // Bridge routing preferences
        $bridgeSettings = $settings['bridge'] ?? [];
        $this->bridgeRoutingMode = $bridgeSettings['routing_mode'] ?? 'auto';
        $this->preferredBridgeId = $bridgeSettings['preferred_bridge_id'] ?? null;
        $this->agentRouting = $bridgeSettings['agent_routing'] ?? [];

        $portkey = TeamProviderCredential::where('team_id', $team->id)->where('provider', 'portkey')->first();
        $this->portkeyApiKey = $portkey?->credentials['api_key'] ?? '';
        $this->portkeyVirtualKey = $portkey?->credentials['virtual_key'] ?? '';

        // MCP tool preferences
        $mcpTools = $settings['mcp_tools'] ?? null;

        if ($mcpTools === null) {
            $this->mcpToolProfile = 'full';
            $this->mcpToolsEnabled = array_keys($this->getAllCatalogToolNames());
        } elseif (isset($mcpTools['enabled'])) {
            $this->mcpToolProfile = 'custom';
            $this->mcpToolsEnabled = $mcpTools['enabled'];
        } else {
            $this->mcpToolProfile = $mcpTools['profile'] ?? 'full';
            $profileTools = config("mcp_profiles.{$this->mcpToolProfile}");
            $this->mcpToolsEnabled = $profileTools ?? array_keys($this->getAllCatalogToolNames());
        }

        // Observability (per-team OTLP export)
        $observability = $settings['observability'] ?? [];
        $this->observabilityEnabled = (bool) ($observability['enabled'] ?? false);
        $this->observabilityEndpoint = (string) ($observability['endpoint'] ?? '');
        $this->observabilitySampleRate = (float) ($observability['sample_rate'] ?? 1.0);
        $this->observabilityServiceName = (string) ($observability['service_name'] ?? '');
        $this->observabilityTokenIsSet = ! empty($observability['otlp_token_encrypted']);
        $this->observabilityToken = '';
        $this->lastProbeAt = $observability['last_probe_at'] ?? null;
        $this->lastProbeStatus = $observability['last_probe_status'] ?? null;
        $this->lastProbeOk = isset($observability['last_probe_ok']) ? (bool) $observability['last_probe_ok'] : null;
        $this->lastProbeMessage = $observability['last_probe_message'] ?? null;
    }

    public function saveTeamSettings(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate([
            'teamName' => 'required|string|max:255',
            'teamSlug' => 'required|string|max:255|alpha_dash',
        ]);

        $team = auth()->user()->currentTeam;
        $team->update([
            'name' => $this->teamName,
            'slug' => $this->teamSlug,
        ]);

        session()->flash('message', 'Settings saved.');
    }

    public function saveFormatGuide(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate([
            'formatGuide' => 'nullable|string|max:8000',
        ]);

        $team = auth()->user()->currentTeam;
        $settings = $team->settings ?? [];
        $settings['format_guide'] = trim($this->formatGuide);
        $team->update(['settings' => $settings]);

        session()->flash('message', 'Format & brand guide saved.');
    }

    public function saveLlmDefaults(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $team = auth()->user()->currentTeam;
        $settings = $team->settings ?? [];

        $settings['default_llm_provider'] = $this->defaultProvider ?: null;
        $settings['default_llm_model'] = $this->defaultModel ?: null;

        $team->update(['settings' => $settings]);

        session()->flash('message', 'Default LLM provider saved.');
    }

    /**
     * Re-fetch the live model catalog for a managed multi-model provider
     * (OpenRouter, …) by busting its discovery cache. The dropdown repopulates
     * on the next render via ProviderResolver::availableProviders().
     */
    public function refreshManagedModels(string $provider): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        if (! config('model_catalog.enabled') || empty(config("llm_providers.{$provider}.dynamic_catalog"))) {
            session()->flash('message', "Catalog refresh is not available for {$provider}.");

            return;
        }

        app(ManagedModelDiscovery::class)->bustCache($provider);

        session()->flash('message', "Refreshed model catalog for {$provider}.");
    }

    public function saveObservability(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate([
            'observabilityEnabled' => 'boolean',
            'observabilityEndpoint' => 'nullable|string|url:http,https|max:512',
            'observabilityToken' => 'nullable|string|max:2048',
            'observabilitySampleRate' => 'numeric|min:0|max:1',
            'observabilityServiceName' => 'nullable|string|max:64|regex:/^[a-z0-9_\-\.]*$/i',
        ]);

        $endpoint = trim($this->observabilityEndpoint);
        if ($this->observabilityEnabled && $endpoint !== '') {
            try {
                app(SsrfGuard::class)->assertPublicUrl($endpoint);
            } catch (\InvalidArgumentException $e) {
                $this->addError('observabilityEndpoint', 'Endpoint rejected: '.$e->getMessage());

                return;
            }
        }

        $team = auth()->user()->currentTeam;
        $settings = $team->settings ?? [];
        $current = $settings['observability'] ?? [];

        $next = [
            'enabled' => $this->observabilityEnabled,
            'endpoint' => $endpoint,
            'sample_rate' => $this->observabilitySampleRate,
            'service_name' => trim($this->observabilityServiceName),
            // Keep existing encrypted token unless user supplied a new one.
            'otlp_token_encrypted' => $current['otlp_token_encrypted'] ?? '',
        ];

        if ($this->observabilityToken !== '') {
            $next['otlp_token_encrypted'] = Crypt::encryptString($this->observabilityToken);
        }

        $settings['observability'] = $next;
        $team->update(['settings' => $settings]);

        // Drop the in-process tracer cache so the next request picks up the
        // new endpoint/token without a process restart.
        app(TenantTracerProviderFactory::class)->forget($team->id);

        $this->observabilityTokenIsSet = $next['otlp_token_encrypted'] !== '';
        $this->observabilityToken = '';

        session()->flash('message', 'Observability settings saved.');
    }

    /**
     * "Test connection" button handler. Uses either the already-saved config
     * OR the currently-typed form values (if a new token is in the input),
     * so users can verify a token BEFORE saving it.
     */
    public function testObservability(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $team = auth()->user()->currentTeam;
        $saved = $team->settings['observability'] ?? [];

        $candidate = [
            'endpoint' => trim($this->observabilityEndpoint) ?: ($saved['endpoint'] ?? ''),
            'otlp_token_encrypted' => $this->observabilityToken !== ''
                ? Crypt::encryptString($this->observabilityToken)
                : ($saved['otlp_token_encrypted'] ?? ''),
        ];

        $result = app(TenantTracerTester::class)->test($candidate);

        // Sprint 18: persist probe result so the UI can show a stable
        // "Last tested N min ago" badge between sessions.
        $settings = $team->settings ?? [];
        $settings['observability'] = array_merge($settings['observability'] ?? [], [
            'last_probe_at' => now()->toIso8601String(),
            'last_probe_status' => $result['status'],
            'last_probe_ok' => (bool) $result['ok'],
            'last_probe_message' => $result['message'],
            'last_probe_latency_ms' => $result['latency_ms'],
        ]);
        $team->update(['settings' => $settings]);

        $key = $result['ok'] ? 'message' : 'error';
        session()->flash($key, 'Observability test: '.$result['message']);
    }

    public function clearObservabilityToken(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $team = auth()->user()->currentTeam;
        $settings = $team->settings ?? [];
        if (isset($settings['observability'])) {
            $settings['observability']['otlp_token_encrypted'] = '';
            $team->update(['settings' => $settings]);
            app(TenantTracerProviderFactory::class)->forget($team->id);
        }

        $this->observabilityTokenIsSet = false;
        $this->observabilityToken = '';

        session()->flash('message', 'Observability token cleared.');
    }

    public function saveAssistantLlm(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate([
            'assistantProvider' => 'required|string',
            'assistantModel' => 'required|string',
        ]);

        $team = auth()->user()->currentTeam;
        $settings = $team->settings ?? [];
        $settings['assistant_llm_provider'] = $this->assistantProvider;
        $settings['assistant_llm_model'] = $this->assistantModel;
        $team->update(['settings' => $settings]);

        session()->flash('message', 'Assistant LLM saved.');
    }

    public function saveMediaAnalysis(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $team = auth()->user()->currentTeam;
        $settings = $team->settings ?? [];
        $settings['media_analysis_enabled'] = $this->mediaAnalysisEnabled;
        $team->update(['settings' => $settings]);

        session()->flash('message', 'Media analysis settings saved.');
    }

    public function saveChatbotSettings(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $team = auth()->user()->currentTeam;
        $settings = $team->settings ?? [];
        $settings['chatbot_enabled'] = $this->chatbotEnabled;
        $team->update(['settings' => $settings]);

        session()->flash('message', 'Chatbot settings saved.');
    }

    public function saveApprovalChatLinks(): void
    {
        $team = auth()->user()->currentTeam;
        $this->authorize('manage-team', $team);
        abort_unless(auth()->user()->teamRole($team)?->canEdit() === true, 403);

        $settings = $team->settings ?? [];
        $settings['approval_chat_links'] = $this->approvalChatLinks;
        $team->update(['settings' => $settings]);

        session()->flash('message', 'Chat approval settings saved.');
    }

    public function savePrivacySettings(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate(['toolInputScanMode' => 'required|in:annotate,block,off']);

        $team = auth()->user()->currentTeam;
        $settings = $team->settings ?? [];
        $settings['pii_redaction_enabled'] = $this->piiRedactionEnabled;
        $settings['tool_input_scan_mode'] = $this->toolInputScanMode;
        $team->update(['settings' => $settings]);

        session()->flash('message', 'Data privacy settings saved.');
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function teamFeatureRows(): array
    {
        $team = auth()->user()->currentTeam;

        return $team ? app(TeamFeatures::class)->overview($team) : [];
    }

    public function toggleTeamFeature(string $key): void
    {
        $team = auth()->user()->currentTeam;
        $this->authorize('manage-team', $team);

        $features = app(TeamFeatures::class);
        abort_unless($features->exists($key), 404);

        if (! $features->platformEnabled($key)) {
            session()->flash('error', 'This feature is turned off for the whole platform.');

            return;
        }

        $enabled = ! $features->enabled($key, $team);
        $features->set($team, $key, $enabled);

        if ($key === 'chatbot') {
            $this->chatbotEnabled = $enabled;
        }

        unset($this->teamFeatureRows);
        session()->flash('message', 'Feature '.($enabled ? 'enabled' : 'disabled').' for your team.');
    }

    public function saveAiFeatures(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate([
            'autoSkillProposeMinStages' => 'integer|min:1|max:50',
            'autoSkillProposeDailyCap' => 'integer|min:0|max:100',
            'contextCompressionThreshold' => 'integer|min:5000|max:200000',
            'experimentTtlMinutes' => 'integer|min:5|max:1440',
        ]);

        $team = auth()->user()->currentTeam;
        $settings = $team->settings ?? [];

        $settings['auto_skill_propose_enabled'] = $this->autoSkillProposeEnabled;
        $settings['auto_skill_propose_min_stages'] = $this->autoSkillProposeMinStages;
        $settings['auto_skill_propose_daily_cap'] = $this->autoSkillProposeDailyCap;
        $settings['context_compression_enabled'] = $this->contextCompressionEnabled;
        $settings['context_compression_threshold'] = $this->contextCompressionThreshold;
        $settings['autonomous_evolution_enabled'] = $this->autonomousEvolutionEnabled;
        $settings['hybrid_retrieval_enabled'] = $this->hybridRetrievalEnabled;
        $settings['scout_phase_enabled'] = $this->scoutPhaseEnabled;
        $settings['context_compaction_enabled'] = $this->contextCompactionEnabled;
        $settings['experiment_ttl_minutes'] = $this->experimentTtlMinutes;

        $team->update(['settings' => $settings]);

        session()->flash('message', 'AI features saved.');
    }

    public function saveModelAllowlist(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $team = auth()->user()->currentTeam;

        $models = array_values(array_filter(
            array_map('trim', explode("\n", $this->allowedModelsInput)),
        ));

        $team->update(['allowed_models' => empty($models) ? null : $models]);

        session()->flash('message', 'Model allowlist saved.');
    }

    public function saveSessionTtl(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate(['maxSessionDurationMinutes' => 'integer|min:0|max:10080']);

        $team = auth()->user()->currentTeam;
        $settings = $team->settings ?? [];
        $settings['max_session_duration_minutes'] = $this->maxSessionDurationMinutes > 0
            ? $this->maxSessionDurationMinutes
            : null;
        $team->update(['settings' => $settings]);

        session()->flash('message', 'Session TTL saved.');
    }

    public function saveTeamSpendCap(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $values = [];
        foreach (['teamSpendCapDaily', 'teamSpendCapMonthly'] as $property) {
            $raw = trim($this->{$property});

            if ($raw === '') {
                $values[$property] = null;

                continue;
            }

            if (! ctype_digit($raw) || (int) $raw < 1 || (int) $raw > 10_000_000) {
                $this->addError($property, 'Enter a whole number of credits from 1 to 10,000,000, or leave empty for no limit.');

                return;
            }

            $values[$property] = (int) $raw;
        }

        $team = auth()->user()->currentTeam;
        $settings = $team->settings ?? [];
        $settings['spend_cap_daily_credits'] = $values['teamSpendCapDaily'];
        $settings['spend_cap_monthly_credits'] = $values['teamSpendCapMonthly'];
        $settings['spend_cap_allow_unpriced_models'] = (bool) $this->teamSpendCapAllowUnpriced;
        $team->update(['settings' => $settings]);
        Cache::forget("dashboard.team_spend:{$team->id}");

        session()->flash('message', 'Team spend limit saved.');
    }

    public function saveCreditsLimits(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        if (! Schema::hasColumn('teams', 'max_credits_per_call')) {
            session()->flash('error', 'Per-call credit limits are not available in this build.');

            return;
        }

        $this->validate([
            'maxCreditsPerCall' => 'nullable|string',
        ]);

        $value = trim($this->maxCreditsPerCall);
        $intValue = $value === '' ? null : (int) $value;

        if ($intValue !== null && ($intValue < 1 || $intValue > 100_000)) {
            $this->addError('maxCreditsPerCall', 'Must be between 1 and 100,000 (or empty for unlimited).');

            return;
        }

        auth()->user()->currentTeam->update([
            'max_credits_per_call' => $intValue,
        ]);

        session()->flash('message', 'Per-call credit limit saved.');
    }

    public function saveCreditMargin(): void
    {
        Gate::authorize('access-admin');

        $user = auth()->user();
        if (! $user || ! ($user->is_super_admin ?? false)) {
            abort(403, 'Super-admin role required to change margin multiplier.');
        }

        if (! Schema::hasColumn('teams', 'credit_margin_multiplier')) {
            session()->flash('error', 'Margin override is not available in this build.');

            return;
        }

        $this->validate([
            'creditMarginMultiplier' => 'nullable|string',
        ]);

        $value = trim($this->creditMarginMultiplier);
        $floatValue = $value === '' ? null : (float) $value;

        if ($floatValue !== null && ($floatValue < 0.5 || $floatValue > 3.0)) {
            $this->addError('creditMarginMultiplier', 'Must be between 0.5 and 3.0 (or empty for default).');

            return;
        }

        $user->currentTeam->update([
            'credit_margin_multiplier' => $floatValue,
        ]);

        session()->flash('message', 'Credit margin multiplier saved.');
    }

    public function saveApprovalSettings(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate([
            'approvalTimeoutHours' => 'required|integer|min:1',
        ]);

        $team = auth()->user()->currentTeam;
        $settings = $team->settings ?? [];
        $settings['approval_timeout_hours'] = $this->approvalTimeoutHours;
        $team->update(['settings' => $settings]);

        session()->flash('message', 'Approval settings saved.');
    }

    public function saveMcpToolPreferences(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $team = auth()->user()->currentTeam;
        $settings = $team->settings ?? [];

        if ($this->mcpToolProfile === 'full') {
            // Full = no restrictions, remove mcp_tools key entirely
            unset($settings['mcp_tools']);
        } elseif ($this->mcpToolProfile === 'custom') {
            $settings['mcp_tools'] = ['enabled' => array_values($this->mcpToolsEnabled)];
        } else {
            $settings['mcp_tools'] = ['profile' => $this->mcpToolProfile];
        }

        $team->update(['settings' => $settings]);

        session()->flash('message', 'MCP tool preferences saved. Changes take effect on next MCP request.');
    }

    public function applyMcpProfile(string $profile): void
    {
        $this->mcpToolProfile = $profile;
        $profileTools = config("mcp_profiles.{$profile}");
        $this->mcpToolsEnabled = $profileTools ?? array_keys($this->getAllCatalogToolNames());
    }

    private function getAllCatalogToolNames(): array
    {
        $catalog = config('mcp_tool_catalog.groups', []);
        $names = [];

        foreach ($catalog as $group) {
            foreach ($group['tools'] as $toolName => $description) {
                $names[$toolName] = $description;
            }
        }

        return $names;
    }

    public function addProviderCredential(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate([
            'credProvider' => 'required|in:'.implode(',', static::BYOK_PROVIDERS),
            'credApiKey' => 'required|string|min:10',
        ]);

        $result = app(ProviderKeyVerifier::class)->verify($this->credProvider, $this->credApiKey);

        if ($result['status'] === ProviderKeyVerifier::STATUS_INVALID) {
            $this->addError('credApiKey', $result['message']);

            return;
        }

        $team = auth()->user()->currentTeam;

        TeamProviderCredential::updateOrCreate(
            ['team_id' => $team->id, 'provider' => $this->credProvider],
            ['credentials' => ['api_key' => $this->credApiKey], 'is_active' => true],
        );

        $this->credApiKey = '';

        $providerLabel = static::PROVIDER_LABELS[$this->credProvider] ?? ucfirst($this->credProvider);

        session()->flash('message', $result['status'] === ProviderKeyVerifier::STATUS_VALID
            ? 'Provider credential saved and verified.'
            : "Provider credential saved, but we could not reach {$providerLabel} to check it. It will be used on the next run.");
    }

    public function removeProviderCredential(string $id): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        TeamProviderCredential::where('id', $id)
            ->where('team_id', auth()->user()->current_team_id)
            ->delete();

        session()->flash('message', 'Provider credential removed.');
    }

    public function testProviderCredential(string $id): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $credential = TeamProviderCredential::where('team_id', auth()->user()->current_team_id)
            ->whereIn('provider', static::BYOK_PROVIDERS)
            ->findOrFail($id);

        $result = app(TestProviderCredentialAction::class)->execute($credential);

        $label = static::PROVIDER_LABELS[$credential->provider] ?? ucfirst($credential->provider);
        $key = $result['status'] === ProviderKeyVerifier::STATUS_INVALID ? 'error' : 'message';
        session()->flash($key, $label.' key test: '.$result['message']);
    }

    public function createApiToken(): void
    {
        $this->authorize('update-self');

        $this->validate([
            'tokenName' => 'required|string|max:255',
            'tokenLifetime' => 'required|in:7,30,90,365,custom,never',
            'tokenCustomDays' => 'required_if:tokenLifetime,custom|nullable|integer|min:1|max:'.SanctumTokenIssuer::MAX_TTL_DAYS,
        ]);

        $user = auth()->user();
        $team = $user->currentTeam;

        $expiresAt = match ($this->tokenLifetime) {
            'never' => null,
            'custom' => SanctumTokenIssuer::expiresAtFromDays((int) $this->tokenCustomDays),
            default => SanctumTokenIssuer::expiresAtFromDays((int) $this->tokenLifetime),
        };

        $token = SanctumTokenIssuer::create($user, $this->tokenName, ['team:'.$team->id], $expiresAt);
        $this->newToken = $token->plainTextToken;
        $this->tokenName = '';
        $this->tokenLifetime = '30';
        $this->tokenCustomDays = null;

        session()->flash('message', 'API token created. Copy it now — it won\'t be shown again.');
    }

    public function revokeApiToken(int $tokenId): void
    {
        $this->authorize('update-self');

        $user = auth()->user();
        $user->sanctumTokens()->where('id', $tokenId)->delete();

        session()->flash('message', 'API token revoked.');
    }

    public function rotateApiToken(int $tokenId): void
    {
        $this->authorize('update-self');

        $user = auth()->user();
        $old = $user->sanctumTokens()->whereKey($tokenId)->first();

        if ($old === null) {
            session()->flash('error', 'API token not found.');

            return;
        }

        if (! SanctumTokenIssuer::canRotate($user, $old)) {
            session()->flash('error', 'Only team owners and admins can rotate this token.');

            return;
        }

        $this->newToken = SanctumTokenIssuer::rotate($user, $old)->plainTextToken;

        session()->flash('message', 'API token rotated. Copy it now — it won\'t be shown again.');
    }

    // GPU Compute provider credentials
    public string $runpodApiKey = '';

    public string $replicateApiKey = '';

    public string $falApiKey = '';

    public string $vastApiKey = '';

    // Portkey AI Gateway
    public string $portkeyApiKey = '';

    public string $portkeyVirtualKey = '';

    public function saveRunPodCredential(): void
    {
        $this->validate(['runpodApiKey' => 'required|string|min:20']);
        $this->saveComputeCredential('runpod', $this->runpodApiKey);
        $this->runpodApiKey = '';
        session()->flash('message', 'RunPod API key saved.');
    }

    public function removeRunPodCredential(): void
    {
        $this->removeComputeCredential('runpod');
        session()->flash('message', 'RunPod API key removed.');
    }

    public function saveReplicateCredential(): void
    {
        $this->validate(['replicateApiKey' => 'required|string|min:20']);
        $this->saveComputeCredential('replicate', $this->replicateApiKey);
        $this->replicateApiKey = '';
        session()->flash('message', 'Replicate API key saved.');
    }

    public function removeReplicateCredential(): void
    {
        $this->removeComputeCredential('replicate');
        session()->flash('message', 'Replicate API key removed.');
    }

    public function saveFalCredential(): void
    {
        $this->validate(['falApiKey' => 'required|string|min:10']);
        $this->saveComputeCredential('fal', $this->falApiKey);
        $this->falApiKey = '';
        session()->flash('message', 'Fal.ai API key saved.');
    }

    public function removeFalCredential(): void
    {
        $this->removeComputeCredential('fal');
        session()->flash('message', 'Fal.ai API key removed.');
    }

    public function saveVastCredential(): void
    {
        $this->validate(['vastApiKey' => 'required|string|min:10']);
        $this->saveComputeCredential('vast', $this->vastApiKey);
        $this->vastApiKey = '';
        session()->flash('message', 'Vast.ai API key saved.');
    }

    public function removeVastCredential(): void
    {
        $this->removeComputeCredential('vast');
        session()->flash('message', 'Vast.ai API key removed.');
    }

    public function savePortkeyConfig(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate([
            'portkeyApiKey' => 'required|string',
            'portkeyVirtualKey' => 'nullable|string',
        ]);

        TeamProviderCredential::updateOrCreate(
            ['team_id' => auth()->user()->current_team_id, 'provider' => 'portkey'],
            ['credentials' => [
                'api_key' => $this->portkeyApiKey,
                'virtual_key' => $this->portkeyVirtualKey ?: null,
            ], 'is_active' => true],
        );

        session()->flash('message', 'Portkey gateway configured.');
    }

    public function removePortkeyConfig(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        TeamProviderCredential::where('team_id', auth()->user()->current_team_id)
            ->where('provider', 'portkey')
            ->delete();

        $this->portkeyApiKey = '';
        $this->portkeyVirtualKey = '';
        session()->flash('message', 'Portkey gateway removed.');
    }

    private function saveComputeCredential(string $provider, string $apiKey): void
    {
        $team = auth()->user()->currentTeam;

        TeamProviderCredential::updateOrCreate(
            ['team_id' => $team->id, 'provider' => $provider],
            ['credentials' => ['api_key' => $apiKey], 'is_active' => true],
        );
    }

    private function removeComputeCredential(string $provider): void
    {
        TeamProviderCredential::where('team_id', auth()->user()->current_team_id)
            ->where('provider', $provider)
            ->delete();
    }

    // Local LLM HTTP endpoints (Ollama, OpenAI-compatible)
    public string $ollamaBaseUrl = '';

    public string $ollamaApiKey = '';

    public string $openaiCompatibleBaseUrl = '';

    public string $openaiCompatibleApiKey = '';

    public string $openaiCompatibleModels = '';

    public ?string $localLlmTestResult = null;

    public function saveOllamaCredential(LocalLlmUrlValidator $validator): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate([
            'ollamaBaseUrl' => 'required|url|max:255',
        ]);

        try {
            $validator->validate($this->ollamaBaseUrl);
        } catch (\InvalidArgumentException $e) {
            $this->addError('ollamaBaseUrl', $e->getMessage());

            return;
        }

        $team = auth()->user()->currentTeam;

        TeamProviderCredential::updateOrCreate(
            ['team_id' => $team->id, 'provider' => 'ollama'],
            ['credentials' => [
                'base_url' => rtrim($this->ollamaBaseUrl, '/'),
                'api_key' => $this->ollamaApiKey ?: '',
            ], 'is_active' => true],
        );

        $this->ollamaBaseUrl = '';
        $this->ollamaApiKey = '';
        session()->flash('message', 'Ollama endpoint saved.');
    }

    public function removeOllamaCredential(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        TeamProviderCredential::where('team_id', auth()->user()->current_team_id)
            ->where('provider', 'ollama')
            ->delete();

        session()->flash('message', 'Ollama endpoint removed.');
    }

    public function saveOpenaiCompatibleCredential(LocalLlmUrlValidator $validator): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate([
            'openaiCompatibleBaseUrl' => 'required|url|max:255',
            'openaiCompatibleApiKey' => 'nullable|string|max:255',
            'openaiCompatibleModels' => 'nullable|string|max:1000',
        ]);

        try {
            $validator->validate($this->openaiCompatibleBaseUrl);
        } catch (\InvalidArgumentException $e) {
            $this->addError('openaiCompatibleBaseUrl', $e->getMessage());

            return;
        }

        $models = array_filter(array_map('trim', explode(',', $this->openaiCompatibleModels)));

        $team = auth()->user()->currentTeam;

        TeamProviderCredential::updateOrCreate(
            ['team_id' => $team->id, 'provider' => 'openai_compatible'],
            ['credentials' => [
                'base_url' => rtrim($this->openaiCompatibleBaseUrl, '/'),
                'api_key' => $this->openaiCompatibleApiKey ?: '',
                'models' => $models,
            ], 'is_active' => true],
        );

        $this->openaiCompatibleBaseUrl = '';
        $this->openaiCompatibleApiKey = '';
        $this->openaiCompatibleModels = '';
        session()->flash('message', 'OpenAI-compatible endpoint saved.');
    }

    public function removeOpenaiCompatibleCredential(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        TeamProviderCredential::where('team_id', auth()->user()->current_team_id)
            ->where('provider', 'openai_compatible')
            ->delete();

        session()->flash('message', 'OpenAI-compatible endpoint removed.');
    }

    // Custom AI Endpoints
    public string $customEndpointName = '';

    public string $customEndpointBaseUrl = '';

    public string $customEndpointApiKey = '';

    public string $customEndpointModels = '';

    public function addCustomEndpoint(SsrfGuard $ssrfGuard): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate([
            'customEndpointName' => 'required|string|max:255|regex:/^[a-z0-9_-]+$/',
            'customEndpointBaseUrl' => 'required|url|max:500',
            'customEndpointApiKey' => 'nullable|string|max:500',
            'customEndpointModels' => 'required|string|max:1000',
        ], [
            'customEndpointName.regex' => 'Name must be lowercase letters, numbers, hyphens, and underscores only.',
        ]);

        try {
            $ssrfGuard->assertPublicUrl($this->customEndpointBaseUrl);
        } catch (\InvalidArgumentException $e) {
            $this->addError('customEndpointBaseUrl', $e->getMessage());

            return;
        }

        $team = auth()->user()->currentTeam;
        $models = array_filter(array_map('trim', explode(',', $this->customEndpointModels)));

        TeamProviderCredential::updateOrCreate(
            ['team_id' => $team->id, 'provider' => 'custom_endpoint', 'name' => $this->customEndpointName],
            [
                'credentials' => [
                    'base_url' => rtrim($this->customEndpointBaseUrl, '/'),
                    'api_key' => $this->customEndpointApiKey ?: '',
                    'models' => $models,
                ],
                'is_active' => true,
            ],
        );

        $this->customEndpointName = '';
        $this->customEndpointBaseUrl = '';
        $this->customEndpointApiKey = '';
        $this->customEndpointModels = '';

        session()->flash('message', 'Custom AI endpoint saved.');
    }

    public function removeCustomEndpoint(string $id): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        TeamProviderCredential::where('id', $id)
            ->where('team_id', auth()->user()->current_team_id)
            ->where('provider', 'custom_endpoint')
            ->delete();

        session()->flash('message', 'Custom endpoint removed.');
    }

    public function toggleCustomEndpoint(string $id): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $cred = TeamProviderCredential::where('id', $id)
            ->where('team_id', auth()->user()->current_team_id)
            ->where('provider', 'custom_endpoint')
            ->first();

        if ($cred) {
            $cred->update(['is_active' => ! $cred->is_active]);
            session()->flash('message', $cred->is_active ? 'Endpoint activated.' : 'Endpoint deactivated.');
        }
    }

    // Telegram bot settings
    public string $telegramBotToken = '';

    public string $telegramRoutingMode = 'assistant';

    public function saveTelegramBot(RegisterTelegramBotAction $action): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate([
            'telegramBotToken' => 'required|string|min:20',
            'telegramRoutingMode' => 'required|in:assistant,project,trigger_rules',
        ]);

        $team = auth()->user()->currentTeam;

        $action->execute(
            teamId: $team->id,
            botToken: $this->telegramBotToken,
            routingMode: $this->telegramRoutingMode,
        );

        $this->telegramBotToken = '';
        session()->flash('message', 'Telegram bot connected successfully.');
    }

    public function removeTelegramBot(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $team = auth()->user()->currentTeam;
        TelegramBot::where('team_id', $team->id)->delete();

        session()->flash('message', 'Telegram bot disconnected.');
    }

    // ── Bridge management ──────────────────────────────────────────────

    public function disconnectBridge(string $id): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $team = auth()->user()->currentTeam;
        $connection = BridgeConnection::where('team_id', $team->id)
            ->where('id', $id)
            ->active()
            ->first();

        if ($connection) {
            app(TerminateBridgeConnection::class)->execute($connection);
            session()->flash('message', 'Bridge disconnected.');
        }
    }

    public function disconnectAllBridges(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $team = auth()->user()->currentTeam;
        BridgeConnection::where('team_id', $team->id)
            ->active()
            ->get()
            ->each(fn ($c) => app(TerminateBridgeConnection::class)->execute($c));

        session()->flash('message', 'All bridges disconnected.');
    }

    public function renameBridge(string $id, string $name): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $team = auth()->user()->currentTeam;
        BridgeConnection::where('team_id', $team->id)
            ->where('id', $id)
            ->update(['label' => mb_substr(trim($name), 0, 100)]);
    }

    public function connectViaUrl(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate([
            'connectUrl' => 'required|url|max:500',
            'connectLabel' => 'nullable|string|max:100',
            'connectSecret' => 'nullable|string|max:255',
            'connectTunnelProvider' => 'nullable|string|max:50',
        ]);

        $team = auth()->user()->currentTeam;
        $url = rtrim($this->connectUrl, '/');

        try {
            $headers = $this->connectSecret ? ['Authorization' => 'Bearer '.$this->connectSecret] : [];
            $response = Http::timeout(15)->withHeaders($headers)->get($url.'/discover');

            if (! $response->successful()) {
                $this->addError('connectUrl', 'Bridge server unreachable: HTTP '.$response->status());

                return;
            }
        } catch (\Exception $e) {
            $this->addError('connectUrl', 'Could not reach bridge server: '.$e->getMessage());

            return;
        }

        $data = $response->json();

        BridgeConnection::updateOrCreate(
            ['team_id' => $team->id, 'endpoint_url' => $url],
            [
                'label' => $this->connectLabel ?: null,
                'endpoint_secret' => $this->connectSecret ?: null,
                'tunnel_provider' => $this->connectTunnelProvider ?: null,
                'status' => BridgeConnectionStatus::Connected,
                'endpoints' => [
                    'agents' => $data['agents'] ?? [],
                    'llm_endpoints' => $data['llm_endpoints'] ?? [],
                    'mcp_servers' => $data['mcp_servers'] ?? [],
                ],
                'connected_at' => now(),
                'last_seen_at' => now(),
            ],
        );

        $this->connectUrl = '';
        $this->connectLabel = '';
        $this->connectSecret = '';
        $this->showConnectForm = false;

        session()->flash('message', 'Bridge connected via HTTP tunnel.');
    }

    public function pingBridge(string $id): void
    {
        $team = auth()->user()->currentTeam;
        $connection = BridgeConnection::where('team_id', $team->id)
            ->where('id', $id)
            ->whereNotNull('endpoint_url')
            ->first();

        if (! $connection) {
            return;
        }

        try {
            $headers = $connection->endpoint_secret ? ['Authorization' => 'Bearer '.$connection->endpoint_secret] : [];
            $response = Http::timeout(10)->withHeaders($headers)
                ->get(rtrim($connection->endpoint_url, '/').'/health');

            if ($response->successful()) {
                $connection->update([
                    'status' => BridgeConnectionStatus::Connected,
                    'last_seen_at' => now(),
                ]);
                session()->flash('message', 'Bridge is online.');
            } else {
                $connection->update(['status' => BridgeConnectionStatus::Disconnected]);
                session()->flash('message', 'Bridge is unreachable (HTTP '.$response->status().').');
            }
        } catch (\Exception $e) {
            $connection->update(['status' => BridgeConnectionStatus::Disconnected]);
            session()->flash('message', 'Ping failed: '.$e->getMessage());
        }
    }

    public function saveBridgeRouting(): void
    {
        $this->authorize('manage-team', auth()->user()->currentTeam);

        $this->validate([
            'bridgeRoutingMode' => 'required|in:auto,prefer,per_agent',
            'preferredBridgeId' => 'nullable|string|uuid',
        ]);

        $team = auth()->user()->currentTeam;
        $settings = $team->settings ?? [];

        $bridgeSettings = [
            'routing_mode' => $this->bridgeRoutingMode,
        ];

        if ($this->bridgeRoutingMode === 'prefer' && $this->preferredBridgeId) {
            $bridgeSettings['preferred_bridge_id'] = $this->preferredBridgeId;
        }

        if ($this->bridgeRoutingMode === 'per_agent' && ! empty($this->agentRouting)) {
            $bridgeSettings['agent_routing'] = array_filter($this->agentRouting, fn ($v) => $v && $v !== 'auto');
        }

        $settings['bridge'] = $bridgeSettings;
        $team->update(['settings' => $settings]);

        session()->flash('message', 'Bridge routing saved.');
    }

    public function rotateWidgetKey(): void
    {
        $this->authorize('manage-team');

        auth()->user()->currentTeam->update([
            'widget_public_key' => 'wk_'.Str::random(40),
        ]);

        session()->flash('message', 'Widget public key rotated.');
    }

    public function render()
    {
        $team = auth()->user()->currentTeam;

        $apiTokens = auth()->user()->sanctumTokens()
            ->where('name', 'not like', '%sanctum%')
            ->latest()
            ->get();

        return view('livewire.teams.team-settings-page', [
            'team' => $team,
            'teamSpendUsage' => $team ? app(TeamSpendLimit::class)->usage($team) : [],
            'credentials' => $team ? TeamProviderCredential::where('team_id', $team->id)->whereIn('provider', static::BYOK_PROVIDERS)->get() : collect(),
            'providers' => static::BYOK_PROVIDERS,
            'providerLabels' => static::PROVIDER_LABELS,
            'llmProviders' => app(ProviderResolver::class)->availableProviders($team),
            'apiTokens' => $apiTokens,
            'telegramBot' => $team ? TelegramBot::where('team_id', $team->id)->first() : null,
            'computeCredentials' => $team
                ? TeamProviderCredential::where('team_id', $team->id)
                    ->whereIn('provider', ['runpod', 'replicate', 'fal', 'vast'])
                    ->get()
                    ->keyBy('provider')
                : collect(),
            'localLlmEnabled' => config('local_llm.enabled', false),
            'localLlmCredentials' => $team
                ? TeamProviderCredential::where('team_id', $team->id)
                    ->whereIn('provider', ['ollama', 'openai_compatible'])
                    ->get()
                    ->keyBy('provider')
                : collect(),
            'customEndpoints' => $team
                ? TeamProviderCredential::where('team_id', $team->id)
                    ->where('provider', 'custom_endpoint')
                    ->latest()
                    ->get()
                : collect(),
            'bridgeConnections' => $bridgeConnections = (function () {
                // HTTP-mode connections (endpoint_url set) are always shown
                $http = BridgeConnection::whereNotNull('endpoint_url')
                    ->orderByDesc('connected_at')
                    ->get();

                // Relay-mode connections (no endpoint_url) only shown when relay is enabled
                $relay = config('bridge.relay_enabled')
                    ? BridgeConnection::whereNull('endpoint_url')
                        ->active()
                        ->orderByDesc('priority')
                        ->orderByDesc('connected_at')
                        ->get()
                    : collect();

                return $http->merge($relay);
            })(),
            'allBridgeAgents' => $bridgeConnections->flatMap(
                fn ($c) => collect($c->agents())->filter(fn ($a) => $a['found'] ?? false),
            )->unique('key')->values(),
            'mcpToolCatalog' => config('mcp_tool_catalog.groups', []),
            'mcpProfiles' => config('mcp_profiles', []),
        ])->layout('layouts.app', ['header' => 'Settings']);
    }
}
