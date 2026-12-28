<?php

namespace App\Infrastructure\AI\Gateways;

use App\Domain\Agent\Models\Agent;
use App\Domain\Approval\Actions\CreatePermissionDenialProposalsAction;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Enums\ToolStatus;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\Exceptions\LocalAgentErrorResultException;
use App\Infrastructure\AI\Exceptions\LocalAgentModelUnavailableException;
use App\Infrastructure\AI\Exceptions\LocalAgentRateLimitException;
use App\Infrastructure\AI\Exceptions\VpsLocalAgentException;
use App\Infrastructure\AI\Services\AgentToolAllowlistContext;
use App\Infrastructure\AI\Services\ClaudeCodeCommandRuleHook;
use App\Infrastructure\AI\Services\ClaudeCodeMcpConfigBuilder;
use App\Infrastructure\AI\Services\ClaudeCodeUsageMeter;
use App\Infrastructure\AI\Services\ClaudeCodeVpsConcurrencyCap;
use App\Infrastructure\AI\Services\ClaudeCodeVpsGate;
use App\Infrastructure\AI\Services\ClaudeSessionContext;
use App\Infrastructure\AI\Services\LocalAgentDiscovery;
use App\Infrastructure\AI\Services\LocalRunWorkdirChanges;
use App\Infrastructure\AI\Services\RunSecretVault;
use App\Infrastructure\AI\Services\SecretProxyInjector;
use App\Infrastructure\AI\Services\TranscriptIngestor;
use App\Infrastructure\Sandbox\WriteJail;
use App\Models\User;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;

class LocalAgentGateway implements AiGatewayInterface
{
    public function __construct(
        private readonly LocalAgentDiscovery $discovery,
    ) {}

    public function complete(AiRequestDTO $request): AiResponseDTO
    {
        $agentKey = $this->resolveAgentKey($request->provider, $request->model);
        $config = $this->discovery->agentConfig($agentKey);

        if (! $config) {
            throw new RuntimeException("Unknown local agent: {$agentKey}");
        }

        if (! empty($config['vps_only'])) {
            return $this->executeVps($agentKey, $config, $request, null);
        }

        if ($this->discovery->isBridgeMode()) {
            return $this->executeViaBridge($agentKey, $config, $request);
        }

        $binaryPath = $this->discovery->binaryPath($agentKey);

        if (! $binaryPath) {
            throw new RuntimeException("Local agent '{$config['name']}' is not available on this system.");
        }

        $isAssistant = $request->purpose === 'platform_assistant';
        $timeout = config('local_agents.timeout', 300);
        $workdir = $this->resolveWorkingDirectory(
            $request->workingDirectory ?? config('local_agents.working_directory'),
        );

        // Build the agent's MCP config once — both branches need it so the
        // spawned Claude Code process can reach the agent's attached tools
        // instead of running with the empty default config.
        $mcpConfig = $agentKey === 'claude-code' ? $this->buildAgentMcpConfig($request) : null;

        // Claude Code runs in dontAsk mode: only the tools in this allow list
        // (scoped to the agent and its working directory) may be used.
        $permissionSettings = null;
        $permissionAgent = null;
        $refusalLog = null;
        if ($agentKey === 'claude-code') {
            // The command rule hook logs refused Ask rules here (0600 file).
            if (! $isAssistant && $request->agentId) {
                $refusalLog = tempnam(sys_get_temp_dir(), 'fleetq-refusals-') ?: null;
            }
            [$permissionSettings, $permissionAgent] = $this->permissionSettingsFor($request, $workdir, $mcpConfig, $refusalLog);
        }

        // Everything except the Claude Code assistant runs as a shell command.
        if ($agentKey !== 'claude-code' || ! $isAssistant) {
            $changesAgentId = $request->agentId;
            $gitBefore = ($changesAgentId !== null && $workdir !== base_path())
                ? $this->takeGitSnapshot($workdir)
                : null;

            try {
                return $this->completeShellCommand($agentKey, $config, $request, $binaryPath, $workdir, $timeout, $mcpConfig, $permissionSettings);
            } finally {
                if ($refusalLog !== null) {
                    $this->proposeRefusedCommands($permissionAgent, $refusalLog, $request);
                }
                if ($gitBefore !== null) {
                    app(LocalRunWorkdirChanges::class)->record(
                        $changesAgentId,
                        $this->diffGitSnapshot($gitBefore, $workdir),
                    );
                }
            }
        }

        // Claude Code assistant: use array-based Process for proper system prompt
        // separation via --system-prompt-file flag (avoids ARG_MAX when tool list is large).
        $systemPromptFile = $workdir.'/system-prompt.txt';
        file_put_contents($systemPromptFile, $request->systemPrompt);
        $args = LocalAgentPromptBuilder::buildClaudeCodeAssistantArgs($binaryPath, $request->systemPrompt, $request->model, $systemPromptFile, $mcpConfig, $permissionSettings);
        $prompt = $request->userPrompt;
        $env = getenv();
        unset($env['CLAUDECODE']);

        Log::debug("LocalAgentGateway: executing {$agentKey} (assistant mode)", [
            'model' => $request->model,
            'prompt_length' => strlen($prompt),
            'system_prompt_length' => strlen($request->systemPrompt),
            'timeout' => $timeout,
            'mcp_servers' => array_keys($mcpConfig['mcpServers'] ?? []),
        ]);

        $startTime = hrtime(true);
        $process = new Process($args, $workdir, $env, $prompt, $timeout);
        $process->run();

        $latencyMs = (int) ((hrtime(true) - $startTime) / 1_000_000);

        return $this->responseFromProcess($process, $agentKey, $request, $prompt, $latencyMs)
            ?? $this->throwProcessFailure($process, $agentKey, $config);
    }

    /**
     * Direct host execution of a non-assistant local agent via a shell command.
     *
     * For Claude Code crew-task runs (purpose agent.workflow_step with an active
     * ClaudeSessionContext for the agent) the session is persisted, and a stored
     * session is resumed when its hash (system prompt, working directory, model)
     * is unchanged. A failed resume falls back to one fresh persisted run.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>|null  $mcpConfig
     * @param  array<string, mixed>|null  $permissionSettings
     */
    private function completeShellCommand(
        string $agentKey,
        array $config,
        AiRequestDTO $request,
        string $binaryPath,
        string $workdir,
        mixed $timeout,
        ?array $mcpConfig,
        ?array $permissionSettings,
    ): AiResponseDTO {
        $sessionContext = app(ClaudeSessionContext::class);
        $sessionEligible = $agentKey === 'claude-code'
            && $request->purpose === 'agent.workflow_step'
            && $sessionContext->activeFor($request->agentId);

        if (! $sessionEligible) {
            [$response, $process] = $this->runShellCommand($agentKey, $binaryPath, $request, $workdir, $timeout, $mcpConfig, $permissionSettings);

            return $response ?? $this->throwProcessFailure($process, $agentKey, $config);
        }

        $hash = ClaudeSessionContext::hash($request->systemPrompt, $workdir, $request->model);
        $storedSessionId = $sessionContext->storedSessionId;
        $response = null;

        if ($storedSessionId !== null && $sessionContext->storedHash === $hash) {
            Log::debug('LocalAgentGateway: resuming Claude Code session', [
                'agent_id' => $request->agentId,
                'session_id' => $storedSessionId,
            ]);

            [$response, $process] = $this->runShellCommand(
                $agentKey, $binaryPath, $request, $workdir, $timeout, $mcpConfig, $permissionSettings,
                resumeSessionId: $storedSessionId,
            );

            if ($response === null) {
                Log::warning('LocalAgentGateway: resuming Claude Code session failed, starting a fresh session', [
                    'agent_id' => $request->agentId,
                    'session_id' => $storedSessionId,
                    'exit_code' => $process->getExitCode(),
                    'stderr' => substr($process->getErrorOutput(), 0, 500),
                ]);
            }
        } else {
            Log::debug('LocalAgentGateway: starting a fresh Claude Code session', [
                'agent_id' => $request->agentId,
                'reason' => $storedSessionId === null ? 'no_stored_session' : 'hash_mismatch',
            ]);
        }

        if ($response === null) {
            [$response, $process] = $this->runShellCommand(
                $agentKey, $binaryPath, $request, $workdir, $timeout, $mcpConfig, $permissionSettings,
                persistSession: true,
            );
            $response ??= $this->throwProcessFailure($process, $agentKey, $config);
        }

        $sessionId = LocalAgentOutputParser::sessionId($response->parsedOutput);
        if ($sessionId !== null) {
            $sessionContext->record($sessionId, $hash);
        }

        return $response;
    }

    /**
     * Build and run the shell command for a local agent. Returns the response,
     * or null when the process failed without recoverable output, together
     * with the process so the caller can report the failure.
     *
     * When resuming a Claude Code session only the user prompt is sent, since
     * the system prompt is already part of the resumed session.
     *
     * @param  array<string, mixed>|null  $mcpConfig
     * @param  array<string, mixed>|null  $permissionSettings
     * @return array{0: AiResponseDTO|null, 1: Process}
     */
    private function runShellCommand(
        string $agentKey,
        string $binaryPath,
        AiRequestDTO $request,
        string $workdir,
        mixed $timeout,
        ?array $mcpConfig,
        ?array $permissionSettings,
        bool $persistSession = false,
        ?string $resumeSessionId = null,
    ): array {
        $prompt = $resumeSessionId !== null
            ? $request->userPrompt
            : LocalAgentPromptBuilder::buildPrompt($request);
        $usesStdin = LocalAgentPromptBuilder::readsFromStdin($agentKey);
        $command = LocalAgentPromptBuilder::buildCommand(
            $agentKey, $binaryPath, $request->model, $request->purpose,
            $usesStdin ? null : $prompt,
            $mcpConfig,
            $permissionSettings,
            $persistSession,
            $resumeSessionId,
        );

        Log::debug("LocalAgentGateway: executing {$agentKey}", [
            'command' => $command,
            'model' => $request->model,
            'prompt_length' => strlen($prompt),
            'timeout' => $timeout,
            'stdin' => $usesStdin,
        ]);

        $startTime = hrtime(true);
        $process = Process::fromShellCommandline(
            $command, $workdir, null,
            $usesStdin ? $prompt : null,
            $timeout,
        );
        $process->run();

        $latencyMs = (int) ((hrtime(true) - $startTime) / 1_000_000);

        return [$this->responseFromProcess($process, $agentKey, $request, $prompt, $latencyMs), $process];
    }

    /**
     * Turn a finished process into a response. Returns null when the process
     * failed and its stdout holds no recoverable content.
     */
    private function responseFromProcess(Process $process, string $agentKey, AiRequestDTO $request, string $prompt, int $latencyMs): ?AiResponseDTO
    {
        if (! $process->isSuccessful()) {
            $stdout = $process->getOutput();
            $exitCode = $process->getExitCode();

            // Claude Code may exit code 1 but still produce valid output on stdout
            if ($stdout !== '' && $exitCode <= 1) {
                Log::warning("LocalAgentGateway: {$agentKey} exited {$exitCode} but has stdout, attempting recovery", [
                    'exit_code' => $exitCode,
                    'stdout_length' => strlen($stdout),
                ]);

                $this->assertNoAgentError($agentKey, $this->discovery->agentConfig($agentKey) ?? [], $stdout, $request->model);

                try {
                    $parsed = LocalAgentOutputParser::parseOutput($agentKey, $stdout);
                    if ($parsed['content'] !== '') {
                        if ($agentKey === 'claude-code') {
                            $this->maybeProposePermissionGrants($parsed['structured'], $request);
                        }

                        return new AiResponseDTO(
                            content: $parsed['content'],
                            parsedOutput: $parsed['structured'],
                            usage: LocalAgentOutputParser::usage($agentKey, $parsed['structured'], $prompt, $parsed['content']),
                            provider: $request->provider,
                            model: $request->model,
                            latencyMs: $latencyMs,
                        );
                    }
                } catch (\Throwable $parseErr) {
                    Log::debug('LocalAgentGateway: recovery parse failed', ['error' => $parseErr->getMessage()]);
                }
            }

            return null;
        }

        $output = $process->getOutput();
        $this->assertNoAgentError($agentKey, $this->discovery->agentConfig($agentKey) ?? [], $output, $request->model);
        $parsed = LocalAgentOutputParser::parseOutput($agentKey, $output);

        if ($agentKey === 'claude-code') {
            $this->maybeProposePermissionGrants($parsed['structured'], $request);
        }

        return new AiResponseDTO(
            content: $parsed['content'],
            parsedOutput: $parsed['structured'],
            usage: LocalAgentOutputParser::usage($agentKey, $parsed['structured'], $prompt, $parsed['content']),
            provider: $request->provider,
            model: $request->model,
            latencyMs: $latencyMs,
        );
    }

    /**
     * Throw when a Claude Code result reports an error (is_error, an error_*
     * subtype or a reached usage limit), so the error text is never returned
     * as the agent's answer. An unavailable model throws
     * LocalAgentModelUnavailableException naming $model. Other agents are not
     * checked.
     *
     * @param  array<string, mixed>  $config
     */
    private function assertNoAgentError(string $agentKey, array $config, string $output, ?string $model = null): void
    {
        if (! str_starts_with($agentKey, 'claude-code')) {
            return;
        }

        $this->recordUsage($agentKey, $output);

        $error = LocalAgentOutputParser::detectError($output);
        if ($error === null) {
            return;
        }

        $name = (string) ($config['name'] ?? $agentKey);

        if ($error['rate_limited']) {
            $resetsAt = $error['resets_at'] !== null ? CarbonImmutable::createFromTimestampUTC($error['resets_at']) : null;

            Log::warning("LocalAgentGateway: {$agentKey} hit its usage limit", [
                'agent_key' => $agentKey,
                'limit_type' => $error['rate_limit_type'],
                'resets_at' => $resetsAt?->toIso8601String(),
            ]);

            $this->recordRateLimit($agentKey, $resetsAt);

            throw new LocalAgentRateLimitException($name, $error['subtype'], $error['message'], $resetsAt, $error['rate_limit_type']);
        }

        if ($error['model_unavailable']) {
            Log::warning("LocalAgentGateway: {$agentKey} cannot use the selected model", [
                'agent_key' => $agentKey,
                'model' => $model,
            ]);

            throw new LocalAgentModelUnavailableException($name, $error['subtype'], $error['message'], $model);
        }

        throw new LocalAgentErrorResultException($name, $error['subtype'], $error['message']);
    }

    /**
     * Store the last rate_limit_event per limit window of a Claude Code
     * output in the usage meter. Never breaks a run.
     */
    private function recordUsage(string $agentKey, string $output): void
    {
        try {
            $windows = LocalAgentOutputParser::rateLimitInfo($output);
            if ($windows !== []) {
                app(ClaudeCodeUsageMeter::class)->record($agentKey, $windows);
            }
        } catch (\Throwable $e) {
            Log::warning('LocalAgentGateway: could not record usage', [
                'agent_key' => $agentKey,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Tell a running crew task job (an active ClaudeSessionContext) that the
     * usage limit was hit, so it can wait for the reset. Never breaks a run.
     */
    private function recordRateLimit(string $agentKey, ?CarbonImmutable $resetsAt): void
    {
        try {
            $context = app(ClaudeSessionContext::class);
            if ($context->agentId !== null) {
                $context->recordRateLimit($resetsAt);
            }
        } catch (\Throwable $e) {
            Log::warning('LocalAgentGateway: could not record usage limit', [
                'agent_key' => $agentKey,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Log a failed local agent process and throw.
     *
     * @param  array<string, mixed>  $config
     */
    private function throwProcessFailure(Process $process, string $agentKey, array $config): never
    {
        $stderr = $process->getErrorOutput();
        $stdout = $process->getOutput();
        $exitCode = $process->getExitCode();

        Log::error("LocalAgentGateway: {$agentKey} failed", [
            'exit_code' => $exitCode,
            'stderr' => substr($stderr, 0, 1000),
            'stdout_preview' => substr($stdout, 0, 500),
        ]);

        $diagnosticMsg = $stderr ?: 'No error output';
        if (empty($stderr) && $stdout !== '') {
            $diagnosticMsg = 'stdout: '.substr($stdout, 0, 300);
        }

        throw new RuntimeException(
            "Local agent '{$config['name']}' failed (exit code {$exitCode}): "
            .substr($diagnosticMsg, 0, 500),
        );
    }

    public function stream(AiRequestDTO $request, ?callable $onChunk = null): AiResponseDTO
    {
        $agentKey = $this->resolveAgentKey($request->provider, $request->model);
        $config = $this->discovery->agentConfig($agentKey);

        if (! $config) {
            throw new RuntimeException("Unknown local agent: {$agentKey}");
        }

        // VPS-only agents run on the server itself via executeVps — they must
        // never be routed through the host bridge, even in bridge mode. Mirror
        // the vps_only guard from complete() so the tool-loop streaming path
        // (LocalToolLoopExecutor → gateway->stream) reaches the right handler.
        // Pass the onChunk callback through so executeVps can emit progressive
        // chunks by parsing stream-json events from stdout incrementally
        // instead of dumping the whole response at the end.
        if (! empty($config['vps_only'])) {
            return $this->executeVps($agentKey, $config, $request, $onChunk);
        }

        // Bridge mode: use NDJSON streaming for real-time output
        if ($this->discovery->isBridgeMode()) {
            return $this->streamViaBridge($agentKey, $config, $request, $onChunk);
        }

        // Direct execution: no real streaming for CLI processes.
        // Execute normally and deliver the full output as a single chunk.
        $response = $this->complete($request);

        if ($onChunk && $response->content) {
            $onChunk($response->content);
        }

        return $response;
    }

    public function estimateCost(AiRequestDTO $request): int
    {
        return 0;
    }

    /**
     * Replay a local-agent run's stream-json stdout into Phoenix as a trace, so
     * the per-turn tool calls + token usage the cloud gateway never sees become
     * observable. No-op unless transcript ingest + Phoenix export are enabled
     * (gated inside TranscriptIngestor); fire-and-forget — observability must
     * never break the run it observes.
     */
    private function maybeIngestTranscript(string $rawOutput, AiRequestDTO $request, string $source): void
    {
        if ($rawOutput === '') {
            return;
        }

        try {
            app(TranscriptIngestor::class)->ingest($rawOutput, [
                'source' => $source,
                'agent_id' => $request->agentId,
                'experiment_id' => $request->experimentId,
                'team_id' => $request->teamId,
            ]);
        } catch (\Throwable $e) {
            Log::warning('LocalAgentGateway: transcript ingest failed, swallowing', [
                'source' => $source,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Turn the tool calls Claude Code denied in dontAsk mode into approval
     * proposals, so a person can grant them to the agent. Fire-and-forget: the
     * agent's response never fails because of this.
     *
     * @param  array<mixed>|null  $structured
     */
    private function maybeProposePermissionGrants(?array $structured, AiRequestDTO $request): void
    {
        $agentId = $request->agentId;
        $teamId = $request->teamId;
        if ($agentId === null || $agentId === '' || $teamId === null || $teamId === '') {
            return;
        }

        $denials = LocalAgentOutputParser::permissionDenials($structured);
        if ($denials === []) {
            return;
        }

        try {
            app(CreatePermissionDenialProposalsAction::class)->execute(
                $teamId,
                $agentId,
                $denials,
                $request->experimentId,
            );
        } catch (\Throwable $e) {
            Log::warning('LocalAgentGateway: creating permission grant proposals failed, swallowing', [
                'agent_id' => $request->agentId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The --settings of a Claude Code run and the agent they were built for.
     * When the agent cannot be looked up its command rules are unknown, so the
     * shell is denied.
     *
     * @param  array<string, mixed>|null  $mcpConfig
     * @return array{0: array<string, mixed>, 1: Agent|null}
     */
    private function permissionSettingsFor(AiRequestDTO $request, string $workdir, ?array $mcpConfig, ?string $refusalLog): array
    {
        try {
            $agent = $request->agentId ? Agent::withoutGlobalScopes()->find($request->agentId) : null;
        } catch (\Throwable $e) {
            Log::warning('LocalAgentGateway: agent lookup for permissions failed, shell denied', [
                'agent_id' => $request->agentId,
                'error' => $e->getMessage(),
            ]);

            return [ClaudeCodeSettingsBuilder::withShellDenied(ClaudeCodeSettingsBuilder::build($workdir, $mcpConfig)), null];
        }

        $agent = $agent instanceof Agent ? $agent : null;

        return [app(ClaudeCodeSettingsBuilder::class)->forAgent($agent, $workdir, $mcpConfig, $refusalLog), $agent];
    }

    /**
     * Turn the Ask rules the command rule hook refused into approval
     * proposals and delete the log. Never fails the run.
     */
    private function proposeRefusedCommands(?Agent $agent, string $logPath, AiRequestDTO $request): void
    {
        try {
            if ($agent === null || $request->teamId === null || $request->teamId === '') {
                return;
            }

            $refused = app(ClaudeCodeCommandRuleHook::class)->readRefusals($agent, $logPath);
            if ($refused !== []) {
                app(CreatePermissionDenialProposalsAction::class)->execute(
                    $request->teamId,
                    $agent->id,
                    [],
                    $request->experimentId,
                    $refused,
                );
            }
        } catch (\Throwable $e) {
            Log::warning('LocalAgentGateway: creating command rule proposals failed, swallowing', [
                'agent_id' => $request->agentId,
                'error' => $e->getMessage(),
            ]);
        } finally {
            if (is_file($logPath)) {
                @unlink($logPath);
            }
        }
    }

    /**
     * Execute an agent via the host bridge HTTP server.
     */
    /**
     * Execute the VPS-installed Claude Code with a pre-provisioned Max OAuth token.
     *
     * This path is super-admin gated and completely self-contained: no bridge, no
     * relay, no shared working directory. Each call runs in an ephemeral tmpdir,
     * inherits only a scrubbed environment, and is bounded by a per-team
     * concurrency cap. All invocations are written to the audit log.
     *
     * Non-assistant runs use --permission-mode dontAsk with the agent's
     * --settings allow/deny list (ClaudeCodeSettingsBuilder::forAgent); tool
     * calls the CLI denied become claude_code_permission approval proposals.
     */
    private function executeVps(string $agentKey, array $config, AiRequestDTO $request, ?callable $onChunk = null): AiResponseDTO
    {
        $gate = app(ClaudeCodeVpsGate::class);
        $cap = app(ClaudeCodeVpsConcurrencyCap::class);

        $user = $request->userId ? User::find($request->userId) : null;
        $team = $request->teamId ? Team::withoutGlobalScopes()->find($request->teamId) : null;

        $gate->assertAllowed($user, $team);

        $binaryPath = $this->discovery->vpsBinaryPath();
        if (! $binaryPath) {
            throw VpsLocalAgentException::binaryMissing(
                (string) config('local_agents.vps.binary_path'),
            );
        }

        $teamId = $request->teamId ?? 'platform';
        $slotToken = $cap->acquire($teamId);
        if ($slotToken === false) {
            throw VpsLocalAgentException::concurrencyCapReached($cap->cap());
        }

        $workdir = $this->makeEphemeralWorkdir();

        // For in-repo builds the caller passes a checked-out worktree as the
        // working directory: run the CLI THERE so its file edits land in the repo,
        // while HOME stays on the ephemeral dir so the agent's config/caches never
        // pollute the checkout. Such runs also get a longer timeout than a normal
        // one-shot completion (a real fix takes minutes, not seconds).
        $cwd = $workdir;
        $isRepoBuild = $request->workingDirectory !== null && is_dir($request->workingDirectory);
        if ($isRepoBuild) {
            $cwd = $request->workingDirectory;
        }

        $timeout = $isRepoBuild
            ? (int) config('local_agents.vps.build_timeout_seconds', 1800)
            : (int) config('local_agents.vps.timeout_seconds', 300);
        $oauthToken = (string) config('local_agents.vps.oauth_token');

        // Assistant mode uses the same --system-prompt / --tools "" separation as
        // the regular claude-code assistant path. That's what lets our text-based
        // <tool_call> loop work reliably — tool instructions live in system_prompt,
        // user input goes on stdin, and --tools "" disables the CLI's own
        // filesystem/bash tools so the agent has to emit our tag format.
        //
        // When an $onChunk callback is provided we use stream-json output so
        // we can emit progressive assistant text chunks by reading stdout
        // incrementally instead of waiting for the final JSON payload.
        $isAssistant = $request->purpose === 'platform_assistant';
        $useStreaming = $isAssistant && $onChunk !== null;
        $mcpConfig = null;
        $permissionAgent = null;
        $refusalLog = null;

        if ($isAssistant) {
            // Write system prompt to a file in the ephemeral workdir to avoid ARG_MAX
            // when the tool list is large (230+ tools → system prompt can exceed 128KB).
            // The file is cleaned up automatically with the workdir in finally{}.
            $systemPromptFile = $workdir.'/system-prompt.txt';
            file_put_contents($systemPromptFile, $request->systemPrompt);
            $args = $useStreaming
                ? LocalAgentPromptBuilder::buildClaudeCodeAssistantStreamArgs($binaryPath, $request->systemPrompt, $request->model, $systemPromptFile)
                : LocalAgentPromptBuilder::buildClaudeCodeAssistantArgs($binaryPath, $request->systemPrompt, $request->model, $systemPromptFile);
            $prompt = $request->userPrompt;
        } else {
            $prompt = LocalAgentPromptBuilder::buildPrompt($request);

            // Bridge any MCP tools the agent has attached so Claude Code can
            // reach them via its own MCP protocol. The actual .claude.json write
            // happens just below (after $env is built) so the secret-proxy path
            // can rewrite both env and .claude.json from a single place.
            $mcpConfig = $this->buildAgentMcpConfig($request);

            // dontAsk mode: only the tools in the agent's allow list may be used.
            // Edit/Write are scoped to $cwd (the repo worktree for in-repo builds,
            // the ephemeral workdir otherwise).
            // Inside the ephemeral dir, so the write jail lets the hook write it.
            $refusalLog = $workdir.'/refused-commands.log';
            [$permissionSettings, $permissionAgent] = $this->permissionSettingsFor($request, $cwd, $mcpConfig, $refusalLog);
            $args = LocalAgentPromptBuilder::buildClaudeCodeVpsArgs(
                $binaryPath,
                $config['execute_flags'] ?? ['-p', '--output-format', 'stream-json', '--verbose'],
                $request->model,
                $permissionSettings,
            );
        }

        $env = [
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'HOME' => $workdir,
            'CLAUDE_CODE_OAUTH_TOKEN' => $oauthToken,
            // Runs use --permission-mode dontAsk, not skip-permissions, so this is no
            // longer needed to run as root. It stays as a harmless marker: the
            // surrounding container + ephemeral HOME + cleaned env form the sandbox.
            'IS_SANDBOX' => '1',
        ];

        // Secret-proxy injection: when enabled, the agent receives only an opaque
        // run token; the secret-proxy daemon swaps it for the real OAuth token /
        // MCP bearer at request time. Flag off = real creds injected directly
        // (legacy behaviour), preserving the exact pre-feature codepath.
        $proxyToken = null;
        if (SecretProxyInjector::enabled()) {
            $proxyToken = app(SecretProxyInjector::class)->apply(
                $request, $workdir, $env, $oauthToken, $timeout, $mcpConfig,
            );
        } elseif (! $isAssistant) {
            $this->writeAgentMcpConfig($request, $workdir, $mcpConfig);
        }

        Log::info('LocalAgentGateway: executing claude-code-vps', [
            'team_id' => $teamId,
            'user_id' => $request->userId,
            'model' => $request->model,
            'prompt_length' => strlen($prompt),
            'workdir' => $workdir,
            'timeout' => $timeout,
            'streaming' => $useStreaming,
        ]);

        // Write-jail (Shepherd borrow #2): for an in-repo build, restrict the agent
        // process to writing only under the run's writable-roots (+ ephemeral HOME).
        // Inert no-op unless the Landlock launcher is enabled and available.
        if ($isRepoBuild) {
            $args = app(WriteJail::class)->wrap(
                $args,
                array_values(array_filter(array_merge($request->writableRoots ?? [], [$workdir]))),
            );
        }

        // Read-only git snapshot of the checkout so the audit entry can list
        // the files/commits the run changed. Null when not a git repo.
        $gitBefore = ($isRepoBuild && ! $isAssistant) ? $this->takeGitSnapshot($cwd) : null;

        $startTime = hrtime(true);
        $exitCode = null;
        $stderr = '';
        $stdout = '';

        try {
            $process = new Process($args, $cwd, $env, $prompt, $timeout);

            if ($useStreaming) {
                $this->runVpsProcessStreaming($process, $onChunk);
            } else {
                $process->run();
            }

            $exitCode = $process->getExitCode();
            $stderr = (string) $process->getErrorOutput();
            $stdout = (string) $process->getOutput();

            $latencyMs = (int) ((hrtime(true) - $startTime) / 1_000_000);

            if (! $process->isSuccessful() && $stdout === '') {
                throw new RuntimeException(
                    "Claude Code (VPS) failed (exit {$exitCode}): ".substr($stderr ?: 'no error output', 0, 500),
                );
            }

            $parsed = LocalAgentOutputParser::parseOutput($agentKey, $stdout);

            // Non-assistant VPS runs use --output-format stream-json, so $stdout
            // IS the transcript. Assistant chat doesn't, so skip it there.
            if (! $isAssistant) {
                $this->maybeIngestTranscript($stdout, $request, 'claude-code-vps');
            }

            $this->assertNoAgentError($agentKey, $config, $stdout, $request->model);

            if (! $isAssistant) {
                $this->maybeProposePermissionGrants($parsed['structured'], $request);
            }

            return new AiResponseDTO(
                content: $parsed['content'],
                parsedOutput: $parsed['structured'],
                usage: LocalAgentOutputParser::usage($agentKey, $parsed['structured'], $prompt, $parsed['content']),
                provider: $request->provider,
                model: $request->model,
                latencyMs: $latencyMs,
            );
        } finally {
            if ($proxyToken !== null) {
                app(RunSecretVault::class)->revoke($proxyToken);
            }
            $cap->release($teamId, $slotToken);
            if ($refusalLog !== null) {
                $this->proposeRefusedCommands($permissionAgent, $refusalLog, $request);
            }
            $this->removeEphemeralWorkdir($workdir);
            $gitChanges = $gitBefore !== null ? $this->diffGitSnapshot($gitBefore, $cwd) : [];
            $this->recordVpsAudit($request, $user, $team, $exitCode, $startTime, $stderr, $isAssistant ? null : $stdout, $gitChanges);
        }
    }

    /**
     * @return array{head: string, dirty: list<string>}|null
     */
    private function takeGitSnapshot(string $dir): ?array
    {
        try {
            return app(GitWorkdirSnapshot::class)->take($dir);
        } catch (\Throwable $e) {
            Log::warning('LocalAgentGateway: git snapshot before run failed', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array{head: string, dirty: list<string>}  $before
     * @return array<string, mixed>
     */
    private function diffGitSnapshot(array $before, string $dir): array
    {
        try {
            return app(GitWorkdirSnapshot::class)->diff($before, $dir);
        } catch (\Throwable $e) {
            Log::warning('LocalAgentGateway: git snapshot diff after run failed', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Run the claude-code-vps process with incremental stdout reading and
     * emit progressive text chunks via $onChunk as the CLI streams JSONL
     * events. Strips <tool_call> blocks from the visible stream so the UI
     * never flashes raw tag markup.
     */
    private function runVpsProcessStreaming(Process $process, callable $onChunk): void
    {
        $buffer = '';
        $accumulatedText = '';
        $lastEmittedLength = 0;

        $process->start();

        $process->wait(function (string $type, string $data) use (
            &$buffer,
            &$accumulatedText,
            &$lastEmittedLength,
            $onChunk
        ): void {
            if ($type !== Process::OUT) {
                return;
            }

            $buffer .= $data;

            // Parse every complete JSONL line that arrived in this read.
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $pos));
                $buffer = substr($buffer, $pos + 1);

                if ($line === '') {
                    continue;
                }

                $event = json_decode($line, true);
                if (! is_array($event)) {
                    continue;
                }

                // Claude Code stream-json: assistant events carry progressive
                // text blocks in message.content[].
                if (($event['type'] ?? '') !== 'assistant') {
                    continue;
                }
                $contentBlocks = $event['message']['content'] ?? null;
                if (! is_array($contentBlocks)) {
                    continue;
                }
                foreach ($contentBlocks as $block) {
                    if (($block['type'] ?? '') !== 'text') {
                        continue;
                    }
                    $text = $block['text'] ?? '';
                    if (! is_string($text) || $text === '') {
                        continue;
                    }
                    $accumulatedText .= $text;

                    // Hide in-progress <tool_call> markup + anything after the
                    // Gap 2 artifact delimiter so the UI never renders raw JSON.
                    $visible = preg_replace('/<tool_call>.*?<\/tool_call>/s', '', $accumulatedText);
                    $visible = preg_replace('/<tool_call>[\s\S]*$/', '', $visible);
                    $artifactStart = strpos($visible, '<<<FLEETQ_ARTIFACTS>>>');
                    if ($artifactStart !== false) {
                        $visible = substr($visible, 0, $artifactStart);
                    }
                    $visible = rtrim($visible);

                    if ($visible !== '' && strlen($visible) > $lastEmittedLength) {
                        $onChunk($visible);
                        $lastEmittedLength = strlen($visible);
                    }
                }
            }
        });
    }

    private function makeEphemeralWorkdir(): string
    {
        $base = sys_get_temp_dir().'/claude-vps';
        if (! is_dir($base)) {
            @mkdir($base, 0700, true);
        }

        $path = $base.'/'.bin2hex(random_bytes(8));
        mkdir($path, 0700, true);

        return $path;
    }

    private function removeEphemeralWorkdir(string $path): void
    {
        if (! str_starts_with($path, sys_get_temp_dir().'/claude-vps/')) {
            return;
        }

        $items = @scandir($path) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $target = $path.'/'.$item;
            if (is_dir($target)) {
                $this->removeEphemeralWorkdir($target);
            } else {
                @unlink($target);
            }
        }

        @rmdir($path);
    }

    /**
     * Write `<workdir>/.claude.json` with `mcpServers` translated from
     * the agent's attached tools. Claude Code picks the file up because
     * HOME is set to the workdir. The file is wiped along with the
     * workdir in the surrounding finally block.
     *
     * Silent on failure — a missing config file just means the agent runs
     * without MCP access (same as before this method existed).
     *
     * @param  array<string, mixed>|null  $config  output of buildAgentMcpConfig(); null writes nothing
     */
    private function writeAgentMcpConfig(AiRequestDTO $request, string $workdir, ?array $config): void
    {
        if ($config === null) {
            return;
        }

        try {
            $path = $workdir.'/.claude.json';
            $bytes = @file_put_contents($path, json_encode($config, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            if ($bytes === false) {
                Log::warning('LocalAgentGateway: failed to write Claude Code MCP config file', [
                    'agent_id' => $request->agentId,
                    'path' => $path,
                ]);

                return;
            }
            @chmod($path, 0600);

            Log::info('LocalAgentGateway: wrote Claude Code MCP config for agent run', [
                'agent_id' => $request->agentId,
                'team_id' => $request->teamId,
                'tool_count' => count($config['mcpServers'] ?? []),
                'tool_slugs' => array_keys($config['mcpServers'] ?? []),
            ]);
        } catch (\Throwable $e) {
            Log::warning('LocalAgentGateway: failed to write Claude Code MCP config', [
                'agent_id' => $request->agentId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Build the Claude Code `--mcp-config` envelope for the agent attached to
     * the request. Used by:
     *   - `executeVps()` (writes to `.claude.json` in HOME)
     *   - `complete()` non-bridge local-direct path (passes inline via flag)
     *   - `executeViaBridge()` (forwards in the POST body for the bridge to
     *     materialize on the host where the CLI actually runs)
     *
     * When a crew member tool_allowlist is set for the agent in
     * AgentToolAllowlistContext, only the allowlisted tools are included.
     *
     * Returns null when the agent has no attached MCP tools (or none left
     * after the crew allowlist) — callers should
     * leave the empty default in place so behavior matches the pre-MCP
     * codepath.
     *
     * @return array{mcpServers: array<string, array<string, mixed>>}|null
     */
    private function buildAgentMcpConfig(AiRequestDTO $request): ?array
    {
        if (! $request->agentId) {
            return null;
        }

        try {
            $agent = Agent::withoutGlobalScopes()->find($request->agentId);
            if (! $agent) {
                return null;
            }

            // Bypass TeamScope on the relationship — VPS / queue / MCP contexts
            // can resolve the scope to a different team than the agent's,
            // silently dropping tools.
            $tools = $agent->tools()
                ->withoutGlobalScopes()
                ->where('tools.team_id', $agent->team_id)
                ->where('tools.status', ToolStatus::Active->value)
                ->get();

            // Crew member tool_allowlist: keep only the allowlisted tools.
            $allowed = app(AgentToolAllowlistContext::class)->allowedToolIdsFor($request->agentId);
            if ($allowed !== null) {
                $before = $tools->count();
                $tools = $tools->filter(fn ($t) => in_array($t->id, $allowed, true))->values();

                Log::debug('LocalAgentGateway: crew tool allowlist applied to Claude Code MCP config', [
                    'agent_id' => $request->agentId,
                    'removed' => $before - $tools->count(),
                ]);
            }

            if ($tools->isEmpty()) {
                return null;
            }

            $config = app(ClaudeCodeMcpConfigBuilder::class)->build($tools);

            return $config === [] ? null : $config;
        } catch (\Throwable $e) {
            Log::warning('LocalAgentGateway: failed to build Claude Code MCP config', [
                'agent_id' => $request->agentId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $gitChanges
     */
    private function recordVpsAudit(
        AiRequestDTO $request,
        ?User $user,
        ?Team $team,
        ?int $exitCode,
        int $startTime,
        string $stderr,
        ?string $streamJson = null,
        array $gitChanges = [],
    ): void {
        // audit_entries.team_id is NOT NULL (multi-tenancy invariant). When the
        // VPS invocation happened outside any team context (super-admin shell,
        // background job without a tenant) we have nowhere to attribute the
        // entry — skip and log the gap instead of poisoning every webhook with
        // a 23502 violation. Caller still gets a successful response.
        if (! $team) {
            Log::info('LocalAgentGateway: skipping VPS audit entry — no team context', [
                'model' => $request->model,
                'user_id' => $user?->id,
                'exit_code' => $exitCode,
            ]);

            return;
        }

        try {
            $properties = [
                'model' => $request->model,
                'prompt_length' => strlen($request->userPrompt),
                'duration_ms' => (int) ((hrtime(true) - $startTime) / 1_000_000),
                'exit_code' => $exitCode,
                'stderr_preview' => $stderr !== '' ? substr($stderr, 0, 200) : null,
            ];

            // Built-in (non-MCP) tool calls, names only. Present only when a
            // stream-json transcript was available; consumed by Poligon.
            if ($streamJson !== null && $streamJson !== '') {
                try {
                    $calls = LocalAgentOutputParser::builtinToolCalls($streamJson);
                    $properties['builtin_tool_calls'] = $calls['names'];
                    if ($calls['truncated']) {
                        $properties['builtin_tool_calls_truncated'] = true;
                    }
                    // Program name of each Bash call only; never arguments.
                    $properties['bash_programs'] = $calls['bash_programs'];
                    if ($calls['bash_truncated']) {
                        $properties['bash_programs_truncated'] = true;
                    }
                } catch (\Throwable $e) {
                    Log::warning('LocalAgentGateway: failed to parse built-in tool calls', [
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Repo builds only: changed_files [{path, source: worktree|commit}],
            // new_commits [sha] and *_truncated flags from GitWorkdirSnapshot.
            // Paths and shas only — never file contents or diffs. A file that
            // was already dirty before the run and edited again without a
            // commit is not reported.
            $properties = array_merge($properties, $gitChanges);

            AuditEntry::create([
                'team_id' => $team->id,
                'user_id' => $user?->id,
                'event' => 'claude_code_vps.invoke',
                'subject_type' => Team::class,
                'subject_id' => $team->id,
                'properties' => $properties,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('LocalAgentGateway: failed to write VPS audit entry', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function executeViaBridge(string $agentKey, array $config, AiRequestDTO $request): AiResponseDTO
    {
        $prompt = LocalAgentPromptBuilder::buildPrompt($request);
        $bridgeTimeout = config('local_agents.timeout', 300);  // Time the bridge gives the CLI process
        $httpTimeout = $bridgeTimeout + 60;                     // HTTP timeout = bridge timeout + buffer
        $bridgeUrl = $this->discovery->bridgeUrl();
        $bridgeSecret = $this->discovery->bridgeSecret();

        // Forward the agent's attached MCP tools so the bridge can write them
        // into the spawned Claude Code's --mcp-config (the bridge can't see the
        // agent → tool wiring). Empty / non-Claude agents skip this entirely.
        $mcpConfig = $agentKey === 'claude-code' ? $this->buildAgentMcpConfig($request) : null;
        $mcpServers = $mcpConfig['mcpServers'] ?? [];

        Log::info("LocalAgentGateway: executing {$agentKey} via bridge", [
            'bridge_url' => $bridgeUrl,
            'prompt_length' => strlen($prompt),
            'bridge_timeout' => $bridgeTimeout,
            'http_timeout' => $httpTimeout,
            'mcp_servers' => array_keys($mcpServers),
        ]);

        $startTime = hrtime(true);

        try {
            // CURLOPT_NOSIGNAL=1 is critical: without it, cURL uses alarm() for timeouts,
            // which conflicts with pcntl_alarm() used by Horizon's job timeout handler.
            // The conflict can cause the cURL timeout to silently not fire.
            $response = Http::timeout($httpTimeout)
                ->connectTimeout(30)
                ->withOptions([
                    'curl' => [
                        CURLOPT_NOSIGNAL => 1,           // Prevent SIGALRM conflict with Horizon
                        CURLOPT_TCP_KEEPALIVE => 1,      // Keep TCP connection alive
                        CURLOPT_TCP_KEEPIDLE => 60,      // Start keepalive after 60s idle
                        CURLOPT_TCP_KEEPINTVL => 30,     // Keepalive interval
                    ],
                ])
                ->withToken($bridgeSecret)
                ->post($bridgeUrl.'/execute', [
                    'agent_key' => $agentKey,
                    'prompt' => $prompt,
                    'system_prompt' => $request->systemPrompt,
                    'user_prompt' => $request->userPrompt,
                    'model' => $request->model,
                    'timeout' => $bridgeTimeout,
                    'working_directory' => $request->workingDirectory ?? config('local_agents.working_directory'),
                    'purpose' => $request->purpose,
                    // Backward-compatible: bridges that don't know this field
                    // ignore it (Go's encoding/json silently drops unknowns).
                    // Newer bridges write it into the spawned process's
                    // --mcp-config JSON file before exec.
                    'mcp_servers' => (object) $mcpServers,
                ]);
        } catch (\Throwable $e) {
            $elapsedMs = (int) ((hrtime(true) - $startTime) / 1_000_000);

            Log::error("LocalAgentGateway: bridge HTTP failed for {$agentKey}", [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'elapsed_ms' => $elapsedMs,
                'http_timeout' => $httpTimeout,
            ]);

            throw new RuntimeException(
                "Bridge connection failed for '{$config['name']}' after {$elapsedMs}ms: ".$e->getMessage(),
            );
        }

        $latencyMs = (int) ((hrtime(true) - $startTime) / 1_000_000);

        $data = $response->json();

        if (! $response->successful() || ! ($data['success'] ?? false)) {
            $exitCode = $data['exit_code'] ?? $response->status();
            $stdout = $data['output'] ?? '';
            $stderr = $data['stderr'] ?? '';
            $error = $data['error'] ?? $stderr ?: 'Unknown bridge error';

            // Claude Code may exit with code 1 but still produce valid output on stdout.
            // Attempt to recover the output before giving up.
            if ($stdout !== '' && $exitCode <= 1) {
                Log::warning("LocalAgentGateway: {$agentKey} exited {$exitCode} but has stdout, attempting recovery", [
                    'exit_code' => $exitCode,
                    'stdout_length' => strlen($stdout),
                    'stderr' => substr($stderr, 0, 500),
                ]);

                $this->assertNoAgentError($agentKey, $config, $stdout, $request->model);

                try {
                    $parsed = LocalAgentOutputParser::parseOutput($agentKey, $stdout);
                    if ($parsed['content'] !== '') {
                        return new AiResponseDTO(
                            content: $parsed['content'],
                            parsedOutput: $parsed['structured'],
                            usage: LocalAgentOutputParser::usage($agentKey, $parsed['structured'], $prompt, $parsed['content']),
                            provider: $request->provider,
                            model: $request->model,
                            latencyMs: $data['execution_time_ms'] ?? $latencyMs,
                        );
                    }
                } catch (\Throwable $parseErr) {
                    Log::debug('LocalAgentGateway: recovery parse failed', [
                        'error' => $parseErr->getMessage(),
                    ]);
                }
            }

            // Build a diagnostic error message including stdout snippet if stderr was empty
            $diagnosticError = $error;
            if ($error === 'Process exited with non-zero code' && $stdout !== '') {
                $diagnosticError .= ' | stdout: '.substr($stdout, 0, 300);
            }

            Log::error("LocalAgentGateway: bridge execution failed for {$agentKey}", [
                'exit_code' => $exitCode,
                'error' => substr($error, 0, 1000),
                'stdout_preview' => substr($stdout, 0, 500),
            ]);

            throw new RuntimeException(
                "Local agent '{$config['name']}' failed via bridge (code {$exitCode}): "
                .substr($diagnosticError, 0, 500),
            );
        }

        $output = $data['output'] ?? '';

        $this->maybeIngestTranscript($output, $request, 'bridge_agent');

        $this->assertNoAgentError($agentKey, $config, $output, $request->model);

        $parsed = LocalAgentOutputParser::parseOutput($agentKey, $output);

        return new AiResponseDTO(
            content: $parsed['content'],
            parsedOutput: $parsed['structured'],
            usage: LocalAgentOutputParser::usage($agentKey, $parsed['structured'], $prompt, $parsed['content']),
            provider: $request->provider,
            model: $request->model,
            latencyMs: $data['execution_time_ms'] ?? $latencyMs,
        );
    }

    /**
     * Stream an agent execution via the host bridge using NDJSON events.
     *
     * The bridge spawns the CLI with stream-json output format and forwards
     * each stdout line as an NDJSON event. We read events incrementally,
     * extract text content, and call $onChunk for real-time UI updates.
     */
    private function streamViaBridge(string $agentKey, array $config, AiRequestDTO $request, ?callable $onChunk): AiResponseDTO
    {
        $prompt = LocalAgentPromptBuilder::buildPrompt($request);
        $bridgeTimeout = config('local_agents.timeout', 300);
        $bridgeUrl = $this->discovery->bridgeUrl();
        $bridgeSecret = $this->discovery->bridgeSecret();

        $mcpConfig = $agentKey === 'claude-code' ? $this->buildAgentMcpConfig($request) : null;
        $mcpServers = $mcpConfig['mcpServers'] ?? [];

        Log::info("LocalAgentGateway: streaming {$agentKey} via bridge", [
            'bridge_url' => $bridgeUrl,
            'prompt_length' => strlen($prompt),
            'bridge_timeout' => $bridgeTimeout,
            'mcp_servers' => array_keys($mcpServers),
        ]);

        $startTime = hrtime(true);

        try {
            $client = new GuzzleClient;
            $response = $client->post($bridgeUrl.'/execute', [
                'json' => [
                    'agent_key' => $agentKey,
                    'prompt' => $prompt,
                    'system_prompt' => $request->systemPrompt,
                    'user_prompt' => $request->userPrompt,
                    'model' => $request->model,
                    'timeout' => $bridgeTimeout,
                    'stream' => true,
                    'working_directory' => $request->workingDirectory ?? config('local_agents.working_directory'),
                    'purpose' => $request->purpose,
                    // See executeViaBridge() — backward-compatible per-request MCP injection.
                    'mcp_servers' => (object) $mcpServers,
                ],
                'headers' => [
                    'Authorization' => 'Bearer '.$bridgeSecret,
                ],
                'stream' => true,
                'connect_timeout' => 30,
                'timeout' => 0, // No total timeout — bridge manages its own timeout
                'curl' => [
                    CURLOPT_NOSIGNAL => 1,
                    CURLOPT_TCP_KEEPALIVE => 1,
                    CURLOPT_TCP_KEEPIDLE => 30,       // Start keepalive probes after 30s
                    CURLOPT_TCP_KEEPINTVL => 15,      // Keepalive probe interval
                    CURLOPT_LOW_SPEED_LIMIT => 1,     // At least 1 byte/s...
                    CURLOPT_LOW_SPEED_TIME => 30,     // ...or drop connection after 30s of silence
                ],
            ]);
        } catch (\Throwable $e) {
            $elapsedMs = (int) ((hrtime(true) - $startTime) / 1_000_000);

            Log::error("LocalAgentGateway: bridge stream connection failed for {$agentKey}", [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'elapsed_ms' => $elapsedMs,
            ]);

            throw new RuntimeException(
                "Bridge stream failed for '{$config['name']}' after {$elapsedMs}ms: ".$e->getMessage(),
            );
        }

        $body = $response->getBody();
        $fullOutput = '';
        $doneEvent = null;
        $buffer = '';

        while (! $body->eof()) {
            $chunk = $body->read(8192);

            if ($chunk === '' || $chunk === false) {
                usleep(10_000); // 10ms wait for more data

                continue;
            }

            $buffer .= $chunk;

            // Process complete NDJSON lines
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $pos));
                $buffer = substr($buffer, $pos + 1);

                if ($line === '') {
                    continue;
                }

                $event = json_decode($line, true);
                if (! is_array($event)) {
                    continue;
                }

                $eventType = $event['type'] ?? '';

                if ($eventType === 'output') {
                    $data = $event['data'] ?? '';
                    $fullOutput .= $data."\n";

                    // Extract human-readable text from stream-json events
                    if ($onChunk) {
                        $text = LocalAgentOutputParser::extractTextFromStreamEvent($data);
                        if ($text !== null) {
                            $onChunk($text);
                        }
                    }
                }

                // Heartbeat/started events keep the connection alive — just skip them
                if ($eventType === 'heartbeat' || $eventType === 'started') {
                    continue;
                }

                if ($eventType === 'done') {
                    $doneEvent = $event;
                }

                if ($eventType === 'error') {
                    throw new RuntimeException(
                        "Local agent '{$config['name']}' stream error: ".($event['error'] ?? 'Unknown'),
                    );
                }
            }
        }

        $latencyMs = (int) ((hrtime(true) - $startTime) / 1_000_000);

        // If no done event, try to parse whatever output we have
        if (! $doneEvent) {
            Log::warning("LocalAgentGateway: stream ended without done event for {$agentKey}", [
                'output_length' => strlen($fullOutput),
            ]);

            if ($fullOutput !== '') {
                $this->assertNoAgentError($agentKey, $config, $fullOutput, $request->model);
                $parsed = LocalAgentOutputParser::parseOutput($agentKey, $fullOutput);
                if ($parsed['content'] !== '') {
                    return new AiResponseDTO(
                        content: $parsed['content'],
                        parsedOutput: $parsed['structured'],
                        usage: LocalAgentOutputParser::usage($agentKey, $parsed['structured'], $prompt, $parsed['content']),
                        provider: $request->provider,
                        model: $request->model,
                        latencyMs: $latencyMs,
                    );
                }
            }

            throw new RuntimeException("Bridge stream ended without result for '{$config['name']}'");
        }

        $exitCode = $doneEvent['exit_code'] ?? -1;
        $stdout = $doneEvent['output'] ?? '';
        $stderr = $doneEvent['stderr'] ?? '';
        $success = $doneEvent['success'] ?? ($exitCode === 0);

        Log::debug("LocalAgentGateway: stream done event for {$agentKey}", [
            'exit_code' => $exitCode,
            'success' => $success,
            'stdout_length' => strlen($stdout),
            'stderr_length' => strlen($stderr),
            'streamed_output_length' => strlen($fullOutput),
        ]);

        if (! $success) {
            // Use either the done event's stdout or the accumulated streamed output
            $recoveryOutput = $stdout !== '' ? $stdout : trim($fullOutput);

            // Attempt recovery from exit code 0 or 1 with stdout content
            if ($recoveryOutput !== '' && $exitCode <= 1) {
                Log::warning("LocalAgentGateway: stream {$agentKey} exited {$exitCode} but has output, attempting recovery", [
                    'output_length' => strlen($recoveryOutput),
                ]);

                $this->assertNoAgentError($agentKey, $config, $recoveryOutput, $request->model);

                try {
                    $parsed = LocalAgentOutputParser::parseOutput($agentKey, $recoveryOutput);
                    if ($parsed['content'] !== '') {
                        return new AiResponseDTO(
                            content: $parsed['content'],
                            parsedOutput: $parsed['structured'],
                            usage: LocalAgentOutputParser::usage($agentKey, $parsed['structured'], $prompt, $parsed['content']),
                            provider: $request->provider,
                            model: $request->model,
                            latencyMs: $doneEvent['execution_time_ms'] ?? $latencyMs,
                        );
                    }
                } catch (\Throwable $parseErr) {
                    Log::debug('LocalAgentGateway: stream recovery parse failed', [
                        'error' => $parseErr->getMessage(),
                    ]);
                }
            }

            // Build diagnostic error message
            $error = $doneEvent['error'] ?? null;
            if (! $error) {
                $error = $stderr ?: 'Process exited with non-zero code';
                if (empty($stderr) && $recoveryOutput !== '') {
                    $error .= ' | stdout: '.substr($recoveryOutput, 0, 300);
                }
            }

            throw new RuntimeException(
                "Local agent '{$config['name']}' failed via bridge stream (code {$exitCode}): "
                .substr($error, 0, 500),
            );
        }

        // Use the done event's output (complete), fall back to streamed output
        $finalOutput = $stdout !== '' ? $stdout : trim($fullOutput);

        $this->maybeIngestTranscript($finalOutput, $request, 'bridge_agent');

        $this->assertNoAgentError($agentKey, $config, $finalOutput, $request->model);

        $parsed = LocalAgentOutputParser::parseOutput($agentKey, $finalOutput);

        return new AiResponseDTO(
            content: $parsed['content'],
            parsedOutput: $parsed['structured'],
            usage: LocalAgentOutputParser::usage($agentKey, $parsed['structured'], $prompt, $parsed['content']),
            provider: $request->provider,
            model: $request->model,
            latencyMs: $doneEvent['execution_time_ms'] ?? $latencyMs,
        );
    }

    /**
     * Resolve the local_agents.php agent key from the llm_providers config.
     * If the generic "local" provider is used, resolve to the first available local agent.
     */
    private function resolveAgentKey(string $provider, ?string $model = null): string
    {
        if ($provider === 'local') {
            // Any registered agent (built-in or operator-registered custom) is routable
            // directly by its key — without calling detect(), which can block on a
            // single-threaded bridge. agentConfig() is a cheap config + settings lookup.
            if ($model !== null && $model !== '' && $this->discovery->agentConfig($model) !== null) {
                return $model;
            }

            $detected = $this->discovery->detect();
            if (empty($detected)) {
                throw new RuntimeException(
                    'No local agents detected. Install Codex or Claude Code CLI.',
                );
            }

            return array_key_first($detected);
        }

        return config("llm_providers.{$provider}.agent_key", $provider);
    }

    /**
     * Resolve and validate a working directory path.
     *
     * Prevents path traversal by canonicalising the path with realpath() and
     * verifying the result is a readable directory. Falls back to base_path()
     * when the supplied value is null, empty, or does not resolve to a real
     * directory, so callers can always rely on a valid cwd being returned.
     */
    private function resolveWorkingDirectory(?string $path): string
    {
        if ($path === null || $path === '') {
            return base_path();
        }

        $resolved = realpath($path);

        if ($resolved === false || ! is_dir($resolved)) {
            Log::warning('LocalAgentGateway: invalid working_directory, falling back to base_path', [
                'requested' => $path,
            ]);

            return base_path();
        }

        return $resolved;
    }
}
