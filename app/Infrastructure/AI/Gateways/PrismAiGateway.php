<?php

namespace App\Infrastructure\AI\Gateways;

use App\Domain\Budget\Services\CostCalculator;
use App\Domain\Shared\Actions\MarkProviderCredentialRejectedAction;
use App\Domain\Shared\Exceptions\AiAccessUnavailableException;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\TeamProviderCredential;
use App\Domain\Shared\Services\SsrfGuard;
use App\Domain\Tool\Services\GeminiToolSchema;
use App\Domain\Tool\Services\ToolErrorGuard;
use App\Domain\Tool\Services\ToolLoopGuard;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\Contracts\AiMiddlewareInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Infrastructure\AI\Enums\ReasoningEffort;
use App\Infrastructure\AI\Exceptions\ProviderKeyRejectedException;
use App\Infrastructure\AI\Services\UsageNormalizer;
use App\Infrastructure\Encryption\CredentialEncryption;
use App\Infrastructure\Telemetry\TracerProvider as FleetTracerProvider;
use Closure;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Enums\ToolChoice;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Usage;
use RuntimeException;

class PrismAiGateway implements AiGatewayInterface
{
    /** @var list<AiMiddlewareInterface> */
    private array $middleware = [];

    /** Team key to use on the current call (set while rotating through the key pool). */
    private ?string $keyOverride = null;

    /** Team key actually sent on the latest attempt (set by applyTeamCredentials). */
    private ?string $lastAppliedKey = null;

    public function __construct(
        private readonly CostCalculator $costCalculator,
    ) {}

    /** @param  list<AiMiddlewareInterface>  $middleware */
    public function withMiddleware(array $middleware): static
    {
        $clone = clone $this;
        $clone->middleware = $middleware;

        return $clone;
    }

    public function complete(AiRequestDTO $request): AiResponseDTO
    {
        $request = $this->normalizeCustomEndpoint($request);
        $request = $this->normalizeOpenRouterModel($request);

        if ($request->teamId) {
            app()->instance('ai.current_team_id', $request->teamId);
        }

        if ($request->experimentId) {
            app()->instance('ai.current_experiment_id', $request->experimentId);
        }

        if ($request->agentId) {
            app()->instance('ai.current_agent_id', $request->agentId);
        }

        $tracer = app(FleetTracerProvider::class)->tracer('fleetq.llm');
        $span = $tracer->spanBuilder('llm.provider.'.$request->provider)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute('llm.provider', $request->provider)
            ->setAttribute('llm.model', $request->model)
            ->setAttribute('llm.operation', 'complete')
            ->setAttribute('llm.max_tokens', $request->maxTokens)
            ->setAttribute('llm.has_tools', $request->hasTools())
            ->startSpan();
        $scope = $span->activate();

        $this->keyOverride = null;
        $pipeline = $this->buildPipeline($this->withKeyPool(fn (AiRequestDTO $req) => $this->executeRequest($req)));

        try {
            $response = $pipeline($request);

            $span->setAttribute('llm.usage.input_tokens', $response->usage->promptTokens);
            $span->setAttribute('llm.usage.output_tokens', $response->usage->completionTokens);
            $span->setAttribute('llm.usage.total_tokens', $response->usage->totalTokens()); // method, not property
            $span->setAttribute('llm.latency_ms', $response->latencyMs);
            $span->setStatus(StatusCode::STATUS_OK);

            return $response;
        } catch (\Throwable $e) {
            $e = $this->translateRejectedKey($request, $e);
            $span->recordException($e);
            $span->setStatus(StatusCode::STATUS_ERROR, $e->getMessage());
            throw $e;
        } finally {
            $scope->detach();
            $span->end();
            $this->keyOverride = null;

            // Clear per-call context bindings so stale values don't leak across
            // Horizon jobs that share the same worker process/container instance.
            app()->forgetInstance('ai.current_experiment_id');
            app()->forgetInstance('ai.current_agent_id');
        }
    }

    public function stream(AiRequestDTO $request, ?callable $onChunk = null): AiResponseDTO
    {
        $request = $this->normalizeCustomEndpoint($request);
        $request = $this->normalizeOpenRouterModel($request);

        // Structured output doesn't support streaming — fall back
        if ($request->isStructured()) {
            return $this->complete($request);
        }

        if ($request->teamId) {
            app()->instance('ai.current_team_id', $request->teamId);
        }

        $tracer = app(FleetTracerProvider::class)->tracer('fleetq.llm');
        $span = $tracer->spanBuilder('llm.provider.'.$request->provider)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute('llm.provider', $request->provider)
            ->setAttribute('llm.model', $request->model)
            ->setAttribute('llm.operation', 'stream')
            ->setAttribute('llm.max_tokens', $request->maxTokens)
            ->setAttribute('llm.has_tools', $request->hasTools())
            ->startSpan();
        $scope = $span->activate();

        $this->keyOverride = null;

        try {
            // Tool calling: run tool loop via complete(), then stream the final text.
            // This gives progressive visibility into tool calls while streaming the answer.
            if ($request->hasTools()) {
                $pipeline = $this->buildPipeline($this->withKeyPool(fn (AiRequestDTO $req) => $this->executeToolThenStreamRequest($req, $onChunk)));
                $response = $pipeline($request);
            } else {
                $pipeline = $this->buildPipeline($this->withKeyPool(fn (AiRequestDTO $req) => $this->executeStreamRequest($req, $onChunk)));
                $response = $pipeline($request);
            }

            $span->setAttribute('llm.usage.input_tokens', $response->usage->promptTokens);
            $span->setAttribute('llm.usage.output_tokens', $response->usage->completionTokens);
            $span->setAttribute('llm.usage.total_tokens', $response->usage->totalTokens()); // method, not property
            $span->setAttribute('llm.latency_ms', $response->latencyMs);
            $span->setStatus(StatusCode::STATUS_OK);

            return $response;
        } catch (\Throwable $e) {
            $e = $this->translateRejectedKey($request, $e);
            $span->recordException($e);
            $span->setStatus(StatusCode::STATUS_ERROR, $e->getMessage());
            throw $e;
        } finally {
            $scope->detach();
            $span->end();
            $this->keyOverride = null;
        }
    }

    /**
     * A 401 on the team's own anthropic/openai/google key: mark the key rejected,
     * alert the team once and throw a specific exception. Anything else (platform
     * key, request override, other providers, non-auth errors) is returned as is.
     * Errors while marking/notifying are logged and the original error is kept.
     */
    private function translateRejectedKey(AiRequestDTO $request, \Throwable $e): \Throwable
    {
        if ($e instanceof ProviderKeyRejectedException) {
            return $e;
        }

        $source = app()->bound('ai.byok_source') ? app('ai.byok_source') : null;
        $credentialId = app()->bound('ai.byok_credential_id') ? app('ai.byok_credential_id') : null;

        if ($source !== 'team'
            || ! is_string($credentialId) || $credentialId === ''
            || ! in_array($request->provider, ['anthropic', 'openai', 'google'], true)
            || ! $this->isUnauthorized($e)) {
            return $e;
        }

        try {
            app(MarkProviderCredentialRejectedAction::class)->execute($credentialId, $request->provider);
        } catch (\Throwable $markError) {
            Log::warning('PrismAiGateway: failed to mark provider key rejected', [
                'credential_id' => $credentialId,
                'provider' => $request->provider,
                'error' => $markError->getMessage(),
            ]);

            return $e;
        }

        return new ProviderKeyRejectedException($request->provider, $e);
    }

    /**
     * Wrap the inner handler so a 429/401 on the team's own key switches to a
     * backup key from the credential's pool instead of failing the call.
     * 429: retry with the next untried key, nothing is saved.
     * 401 on the main key: promote the first backup to main key (dropping the rejected one) and retry.
     * 401 on a backup key: remove that backup and try the next key.
     * The 401 reaches translateRejectedKey (mark-and-alert) only when the main key
     * itself was rejected and no backup is left; otherwise the first 429 is rethrown.
     */
    private function withKeyPool(Closure $handler): Closure
    {
        return function (AiRequestDTO $req) use ($handler) {
            try {
                return $handler($req);
            } catch (\Throwable $first) {
                $credentialId = $this->poolCredentialId($req, $first);
                if ($credentialId === null) {
                    throw $first;
                }

                $error = $first;
                $firstRateLimit = null;
                $tried = [];

                // Each retry uses a key not tried yet, so the calls are capped at pool size (max 6).
                for ($attempt = 1; ; $attempt++) {
                    $credential = TeamProviderCredential::find($credentialId);
                    $pool = $credential?->apiKeyPool() ?? [];
                    if ($credential === null || $pool === []) {
                        throw $error;
                    }

                    // The key actually sent, not the freshly read main key: another
                    // worker may have rotated the credential since this call started.
                    $failedKey = $this->lastAppliedKey ?? $this->keyOverride ?? $pool[0];
                    $failedIsMain = $failedKey === $pool[0];
                    $unauthorized = $this->isUnauthorized($error);
                    $tried[] = $failedKey;

                    if (! $unauthorized) {
                        // 429: try the next key, save nothing.
                        $firstRateLimit ??= $error;
                        $next = $this->nextUntriedKey($pool, $tried);
                        $this->keyOverride = $next;
                    } elseif ($failedIsMain) {
                        // Main key rejected: promote a backup (saved), retry with the new main key.
                        $next = $this->promoteBackupKey($credentialId, $failedKey);
                        if ($next !== null && in_array($next, $tried, true)) {
                            $next = null;
                        }
                        $this->keyOverride = null;
                    } else {
                        // A backup key rejected: drop it from the pool, try the next key.
                        $this->dropBackupKey($credentialId, $failedKey);
                        $next = $this->nextUntriedKey($pool, $tried);
                        $this->keyOverride = $next;
                    }

                    if ($next === null || $attempt >= 6) {
                        // Only a 401 on the current main key with no backup left may reach
                        // translateRejectedKey's mark-and-alert path. Otherwise the main key
                        // may still work (only rate-limited), so rethrow the first 429.
                        throw ($unauthorized && $failedIsMain && $next === null) || $firstRateLimit === null
                            ? $error
                            : $firstRateLimit;
                    }

                    Log::info('PrismAiGateway: switching to backup provider key', [
                        'credential_id' => $credentialId,
                        'provider' => $req->provider,
                    ]);

                    try {
                        return $handler($req);
                    } catch (\Throwable $e) {
                        if ($this->poolCredentialId($req, $e) === null) {
                            throw $e;
                        }
                        $error = $e;
                    }
                }
            }
        };
    }

    /** Remove a backup key the provider rejected (never the main key). */
    private function dropBackupKey(string $credentialId, string $failedKey): void
    {
        DB::transaction(function () use ($credentialId, $failedKey): void {
            $credential = TeamProviderCredential::whereKey($credentialId)->lockForUpdate()->first();
            if ($credential === null) {
                return;
            }

            $pool = $credential->apiKeyPool();
            if ($pool === [] || $pool[0] === $failedKey || ! in_array($failedKey, $pool, true)) {
                return;
            }

            $credentials = $credential->credentialData();
            $credentials['backup_api_keys'] = array_values(array_diff(array_slice($pool, 1), [$failedKey]));
            $credential->setAttribute('credentials', $credentials);
            $credential->save();
        });

        Log::info('PrismAiGateway: removed rejected backup provider key', [
            'credential_id' => $credentialId,
        ]);
    }

    /** Credential id when this error may be handled by switching keys, else null. */
    private function poolCredentialId(AiRequestDTO $request, \Throwable $e): ?string
    {
        $source = app()->bound('ai.byok_source') ? app('ai.byok_source') : null;
        $credentialId = app()->bound('ai.byok_credential_id') ? app('ai.byok_credential_id') : null;

        if ($source !== 'team'
            || ! is_string($credentialId) || $credentialId === ''
            || ! in_array($request->provider, ['anthropic', 'openai', 'google'], true)
            || ! ($this->isUnauthorized($e) || $this->isRateLimited($e))) {
            return null;
        }

        return $credentialId;
    }

    /**
     * @param  list<string>  $pool
     * @param  list<string>  $tried
     */
    private function nextUntriedKey(array $pool, array $tried): ?string
    {
        foreach ($pool as $key) {
            if (! in_array($key, $tried, true)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Make the first backup the main key and drop the rejected one. Returns the
     * key to retry with, or null when there is no backup. If another worker already
     * rotated the key, the fresh main key is returned and nothing is saved.
     */
    private function promoteBackupKey(string $credentialId, string $failedKey): ?string
    {
        return DB::transaction(function () use ($credentialId, $failedKey): ?string {
            $credential = TeamProviderCredential::whereKey($credentialId)->lockForUpdate()->first();
            if ($credential === null) {
                return null;
            }

            $pool = $credential->apiKeyPool();
            if ($pool === []) {
                return null;
            }

            if ($pool[0] !== $failedKey) {
                return $pool[0];
            }

            $backups = array_slice($pool, 1);
            if ($backups === []) {
                return null;
            }

            $credentials = $credential->credentialData();
            $credentials['api_key'] = array_shift($backups);
            $credentials['backup_api_keys'] = $backups;
            $credential->setAttribute('credentials', $credentials);
            $credential->save();

            return $credentials['api_key'];
        });
    }

    private function isRateLimited(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $status = match (true) {
                $current instanceof PrismRateLimitedException => 429,
                $current instanceof RequestException => $current->response->status(),
                $current instanceof PrismException => $current->getCode(),
                default => 0,
            };

            if ($status === 429) {
                return true;
            }
        }

        return false;
    }

    private function isUnauthorized(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $status = match (true) {
                $current instanceof RequestException => $current->response->status(),
                $current instanceof PrismException => $current->getCode(),
                default => 0,
            };

            if ($status === 401) {
                return true;
            }
        }

        // Same patterns as FallbackAiGateway::isAuthError.
        $msg = $e->getMessage();

        return str_contains($msg, 'authentication_error')
            || str_contains($msg, 'x-api-key header is required')
            || str_contains($msg, 'Incorrect API key')
            || str_contains($msg, 'Invalid API Key')
            || str_contains($msg, 'API key not valid')
            || (str_contains($msg, '[401]') && str_contains($msg, 'Anthropic'))
            || str_contains($msg, 'status code 401');
    }

    public function estimateCost(AiRequestDTO $request): int
    {
        return $this->costCalculator->estimateCost(
            provider: $request->provider,
            model: $request->model,
            maxTokens: $request->maxTokens,
        );
    }

    private function executeStreamRequest(AiRequestDTO $request, ?callable $onChunk): AiResponseDTO
    {
        $provider = $this->resolveProvider($request->provider);
        $this->applyTeamCredentials($request);
        $localConfig = $this->getPerRequestProviderConfig($request);
        $startTime = hrtime(true);

        // Same cache_control as complete(): without it a caching request was billed
        // for 5m cache writes that Anthropic never made.
        $systemPromptArg = ($request->enablePromptCaching && $request->provider === 'anthropic')
            ? (new SystemMessage($request->systemPrompt))->withProviderOptions(['cacheType' => 'ephemeral'])
            : $request->systemPrompt;

        $builder = Prism::text()
            ->using($provider, $request->model, $localConfig)
            ->withSystemPrompt($systemPromptArg)
            ->withPrompt($request->userPrompt)
            ->withMaxTokens($request->maxTokens)
            ->usingTemperature($this->temperatureFor($request))
            ->withClientOptions(['timeout' => 120]);

        if (($effort = $this->anthropicEffortFor($request)) !== null) {
            $builder->withProviderOptions(['effort' => $effort]);
        }

        $generator = $builder->asStream();

        $accumulated = '';
        $usage = new Usage(0, 0);

        foreach ($generator as $event) {
            if ($event instanceof TextDeltaEvent) {
                $accumulated .= $event->delta;

                if ($onChunk) {
                    $onChunk($event->delta);
                }
            } elseif ($event instanceof StreamEndEvent && $event->usage) {
                // Keep the whole Usage: it carries the cache read/write counts
                // (Anthropic: cache_read_input_tokens / cache_creation_input_tokens).
                $usage = $event->usage;
            }
        }

        $latencyMs = (int) ((hrtime(true) - $startTime) / 1_000_000);

        // Estimate tokens if usage wasn't reported by the stream
        if ($usage->completionTokens === 0 && $accumulated !== '') {
            $usage = new Usage(
                promptTokens: $usage->promptTokens,
                completionTokens: (int) ceil(strlen($accumulated) / 4),
                cacheWriteInputTokens: $usage->cacheWriteInputTokens,
                cacheReadInputTokens: $usage->cacheReadInputTokens,
                thoughtTokens: $usage->thoughtTokens,
            );
        }

        return new AiResponseDTO(
            content: $accumulated,
            parsedOutput: null,
            usage: $this->buildUsageDTO($usage, $request, streamed: true),
            provider: $request->provider,
            model: $request->model,
            latencyMs: $latencyMs,
            streamed: true,
        );
    }

    /**
     * Hybrid tool+stream: wraps tool closures to emit progress on each tool call,
     * then uses PrismPHP's internal multi-step loop. Final text is chunked to onChunk.
     *
     * PrismPHP handles multi-step tool calling internally (recursive handle() calls).
     * We can't hook between steps, but we CAN wrap each tool's callable to emit
     * a progress event the moment PrismPHP invokes the tool — giving real-time
     * visibility into which tools are being called.
     */
    private function executeToolThenStreamRequest(AiRequestDTO $request, ?callable $onChunk): AiResponseDTO
    {
        $provider = $this->resolveProvider($request->provider);
        $this->applyTeamCredentials($request);
        $localConfig = $this->getPerRequestProviderConfig($request);
        $startTime = hrtime(true);

        $systemPromptArg = ($request->enablePromptCaching && $request->provider === 'anthropic')
            ? (new SystemMessage($request->systemPrompt))->withProviderOptions(['cacheType' => 'ephemeral'])
            : $request->systemPrompt;

        $tools = ToolErrorGuard::apply($request->tools);
        if ($request->provider === 'google') {
            $tools = GeminiToolSchema::apply($tools);
        }
        if ($request->enablePromptCaching && $request->provider === 'anthropic' && count($tools) > 0) {
            $lastIndex = count($tools) - 1;
            $tools[$lastIndex] = (clone $tools[$lastIndex])->withProviderOptions(['cacheType' => 'ephemeral']);
        }

        $builder = Prism::text()
            ->using($provider, $request->model, $localConfig)
            ->withSystemPrompt($systemPromptArg)
            ->withPrompt($request->userPrompt)
            ->withMaxTokens($request->maxTokens)
            ->usingTemperature($this->temperatureFor($request))
            ->withClientOptions(['timeout' => 120])
            ->withClientRetry(2, 500)
            ->withTools($tools)
            ->withMaxSteps($request->maxSteps);

        if (($effort = $this->anthropicEffortFor($request)) !== null) {
            $builder->withProviderOptions(['effort' => $effort]);
        }

        if ($request->toolChoice !== null) {
            $builder->withToolChoice($this->resolveToolChoice($request));
        }

        $response = $builder->asText();

        // Extract tool results from completed steps
        $toolResults = null;
        $toolCallsCount = 0;
        $stepsCount = 0;
        $reasoningChain = null;

        if ($response->steps->isNotEmpty()) {
            $stepsCount = $response->steps->count();
            $toolResultsList = [];
            $reasoningSteps = [];

            foreach ($response->steps as $stepIndex => $step) {
                foreach ($step->toolCalls as $toolCall) {
                    $toolResultsList[] = [
                        'toolName' => $toolCall->name,
                        'args' => $toolCall->arguments(),
                    ];
                    $reasoningSteps[] = [
                        'step' => $stepIndex + 1,
                        'thought' => "Calling tool: {$toolCall->name}",
                        'action' => $toolCall->name,
                        'result' => $toolCall->arguments(),
                    ];
                }
            }

            $toolCallsCount = count($toolResultsList);
            $toolResults = $toolCallsCount > 0 ? $toolResultsList : null;

            if (! empty($reasoningSteps)) {
                $reasoningChain = $reasoningSteps;
            }
        }

        $text = $response->text;

        // Unwrap OpenRouter/OpenAI JSON wrapping
        if ($text !== '' && str_starts_with(ltrim($text), '{')) {
            $decoded = json_decode($text, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded) && isset($decoded['text']) && count($decoded) === 1) {
                $text = $decoded['text'];
            }
        }

        // Emit the final text via onChunk in chunks for progressive display
        if ($onChunk && $text !== '') {
            $chunks = str_split($text, 80);
            foreach ($chunks as $chunk) {
                $onChunk($chunk, 'text_delta');
            }
        }

        $latencyMs = (int) ((hrtime(true) - $startTime) / 1_000_000);

        return new AiResponseDTO(
            content: $text,
            parsedOutput: null,
            usage: $this->buildUsageDTO($response->usage, $request),
            provider: $request->provider,
            model: $request->model,
            latencyMs: $latencyMs,
            toolResults: $toolResults,
            toolCallsCount: $toolCallsCount,
            stepsCount: $stepsCount,
            reasoningChain: $reasoningChain,
        );
    }

    private function executeRequest(AiRequestDTO $request): AiResponseDTO
    {
        $provider = $this->resolveProvider($request->provider);
        $this->applyTeamCredentials($request);
        $localConfig = $this->getPerRequestProviderConfig($request);
        $startTime = hrtime(true);

        if ($request->isStructured()) {
            $response = Prism::structured()
                ->using($provider, $request->model, $localConfig)
                ->withSystemPrompt($request->systemPrompt)
                ->withPrompt($request->userPrompt)
                ->withMaxTokens($request->maxTokens)
                ->usingTemperature($this->temperatureFor($request))
                ->withSchema($request->outputSchema)
                ->withClientOptions(['timeout' => 120])
                ->withClientRetry(2, 500)
                ->asStructured();

            $latencyMs = (int) ((hrtime(true) - $startTime) / 1_000_000);

            return new AiResponseDTO(
                content: json_encode($response->structured),
                parsedOutput: $response->structured,
                usage: $this->buildUsageDTO($response->usage, $request),
                provider: $request->provider,
                model: $request->model,
                latencyMs: $latencyMs,
                schemaValid: true,
            );
        }

        // Build system prompt — wrap in SystemMessage with cache_control when caching is enabled (Anthropic only)
        $systemPromptArg = ($request->enablePromptCaching && $request->provider === 'anthropic')
            ? (new SystemMessage($request->systemPrompt))->withProviderOptions(['cacheType' => 'ephemeral'])
            : $request->systemPrompt;

        $builder = Prism::text()
            ->using($provider, $request->model, $localConfig)
            ->withSystemPrompt($systemPromptArg)
            ->withPrompt($request->userPrompt)
            ->withMaxTokens($request->maxTokens)
            ->usingTemperature($this->temperatureFor($request))
            ->withClientOptions(['timeout' => 120])
            ->withClientRetry(2, 500);

        // Extended thinking (Anthropic-only): explicit budget takes precedence; otherwise derive from effort level.
        // Cap at High effort maximum (32K) to prevent runaway costs from uncapped caller-supplied values.
        $effectiveBudget = $request->thinkingBudget
            ?? ($request->effort !== null ? $request->effort->toBudgetTokens() : null);

        if ($effectiveBudget !== null) {
            $effectiveBudget = min($effectiveBudget, 32_000);
        }

        // Opus 4.7+, Sonnet 5.x, Haiku 5.5, Fable and Mythos reject budget_tokens with a
        // 400. Those models get no thinking option (the 5.x models run adaptive thinking
        // when it is omitted, Opus 4.7/4.8 run without); their depth is set by effort.
        if ($effectiveBudget !== null && $effectiveBudget > 0 && $request->provider === 'anthropic'
            && ! $this->isAdaptiveOnlyAnthropicModel($request->model)) {
            $builder->withProviderOptions([
                'thinking' => [
                    'enabled' => true,
                    'budgetTokens' => $effectiveBudget,
                ],
            ]);
        } elseif (($effort = $this->anthropicEffortFor($request)) !== null) {
            $builder->withProviderOptions(['effort' => $effort]);
        }

        // Add tool support when tools are provided
        $loopGuard = null;
        if ($request->hasTools()) {
            $tools = ToolErrorGuard::apply($request->tools);
            if ($request->provider === 'google') {
                $tools = GeminiToolSchema::apply($tools);
            }

            // Agent runs stop repeating tool calls while the loop is still running.
            if ($request->agentId !== null) {
                $loopGuard = new ToolLoopGuard(
                    (int) config('agent.tool_loop.semantic_critical_threshold', 5),
                    (int) config('agent.tool_loop.repeated_error_threshold', 5),
                );
                $tools = $loopGuard->wrap($tools);
            }

            // Mark the last tool with cache_control so Anthropic caches the entire tools block (Anthropic only)
            if ($request->enablePromptCaching && $request->provider === 'anthropic' && count($tools) > 0) {
                $lastIndex = count($tools) - 1;
                $tools[$lastIndex] = (clone $tools[$lastIndex])->withProviderOptions(['cacheType' => 'ephemeral']);
            }

            $builder->withTools($tools)
                ->withMaxSteps($request->maxSteps);

            if ($request->toolChoice !== null) {
                $builder->withToolChoice($this->resolveToolChoice($request));
            }
        }

        $response = $builder->asText();

        $latencyMs = (int) ((hrtime(true) - $startTime) / 1_000_000);

        // Extract tool results from multi-step response
        $toolResults = null;
        $stepsData = null;
        $toolCallsCount = 0;
        $stepsCount = 0;

        $reasoningChain = null;

        if ($request->hasTools() && $response->steps->isNotEmpty()) {
            $stepsCount = $response->steps->count();
            $toolResultsList = [];
            $reasoningSteps = [];

            foreach ($response->steps as $stepIndex => $step) {
                foreach ($step->toolCalls as $toolCall) {
                    $toolResultsList[] = [
                        'toolName' => $toolCall->name,
                        'args' => $toolCall->arguments(),
                    ];
                    $reasoningSteps[] = [
                        'step' => $stepIndex + 1,
                        'thought' => "Calling tool: {$toolCall->name}",
                        'action' => $toolCall->name,
                        'result' => $toolCall->arguments(),
                    ];
                }
            }

            $toolCallsCount = count($toolResultsList);
            $toolResults = $toolCallsCount > 0 ? $toolResultsList : null;

            if (! empty($reasoningSteps)) {
                $reasoningChain = $reasoningSteps;
            }
        }

        // Analyse tool call sequences for semantic repetition (DeerFlow-inspired).
        // Detects when the agent calls the same set of tools with the same arguments
        // across multiple steps — a sign it's stuck in a loop rather than making progress.
        $loopAnalysis = $request->hasTools() && $response->steps->count() > 2
            ? $this->analyseToolCallRepetition($response->steps)
            : null;

        // Reported on the response, not thrown, so usage and cost are still recorded.
        $tripped = $loopGuard?->tripped();
        if ($tripped !== null) {
            $loopAnalysis = ($loopAnalysis ?? ['max_repeat' => 0, 'distribution' => []]) + ['tripped' => $tripped];
        }

        // Some OpenRouter/OpenAI-compatible models wrap plain text in {"text": "..."}
        // when they detect tool schemas in the prompt. Unwrap to get clean content.
        $text = $response->text;
        if ($text !== '' && str_starts_with(ltrim($text), '{')) {
            $decoded = json_decode($text, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded) && isset($decoded['text']) && count($decoded) === 1) {
                $text = $decoded['text'];
            }
        }
        if (str_contains($text, '<thinking>')) {
            preg_match_all('/<thinking>(.*?)<\/thinking>/s', $text, $matches);
            if (! empty($matches[1])) {
                $existingSteps = $reasoningChain ?? [];
                $thinkingSteps = array_map(fn ($thought, $i) => [
                    'step' => count($existingSteps) + $i + 1,
                    'thought' => trim($thought),
                    'action' => 'thinking',
                    'result' => null,
                ], $matches[1], array_keys($matches[1]));
                $reasoningChain = array_merge($thinkingSteps, $existingSteps);
            }
        }

        return new AiResponseDTO(
            content: $text,
            parsedOutput: null,
            usage: $this->buildUsageDTO($response->usage, $request),
            provider: $request->provider,
            model: $request->model,
            latencyMs: $latencyMs,
            toolResults: $toolResults,
            toolCallsCount: $toolCallsCount,
            stepsCount: $stepsCount,
            reasoningChain: $reasoningChain,
            loopAnalysis: $loopAnalysis,
        );
    }

    /**
     * Detect repeated identical tool call sequences across steps.
     *
     * Build the usage DTO with cache info extracted from Prism's Usage value object.
     *
     * cacheReadInputTokens is exposed by Anthropic, OpenAI, Gemini, and OpenRouter
     * provider handlers when prompt caching is engaged. cacheStrategy is derived
     * from the request flag — Anthropic uses ephemeral_5m by default in our code path.
     */
    private function buildUsageDTO(Usage $usage, AiRequestDTO $request, bool $streamed = false): AiUsageDTO
    {
        $breakdown = UsageNormalizer::fromPrism($request->provider, $usage, $streamed);
        $cacheStrategy = $this->resolveCacheStrategy($request);
        $accurateCost = $this->costCalculator->calculateCost(
            provider: $request->provider,
            model: $request->model,
            inputTokens: $breakdown->uncachedInputTokens,
            outputTokens: $breakdown->outputTokens,
            cachedInputTokens: $breakdown->cacheReadInputTokens,
            cacheStrategy: $cacheStrategy,
            cacheWriteInputTokens: $breakdown->cacheWriteInputTokens,
        );

        if (config('llm_pricing.accurate_usage_cost')) {
            return new AiUsageDTO(
                promptTokens: $breakdown->uncachedInputTokens,
                completionTokens: $breakdown->outputTokens,
                costCredits: $accurateCost,
                cachedInputTokens: $breakdown->cacheReadInputTokens,
                cacheStrategy: null,
                cacheWriteInputTokens: $breakdown->cacheWriteInputTokens,
                accurateCostCredits: $accurateCost,
            );
        }

        $cachedInputTokens = (int) ($usage->cacheReadInputTokens ?? 0);

        // Legacy treats inputTokens as the prompt total including cache reads. Prism's
        // OpenAI text handler already subtracts cached tokens and its stream handler
        // does not, so take the total from the normalised breakdown for OpenAI.
        $legacyInputTokens = $request->provider === 'openai'
            ? $breakdown->uncachedInputTokens + $breakdown->cacheReadInputTokens
            : $usage->promptTokens;

        return new AiUsageDTO(
            promptTokens: $usage->promptTokens,
            completionTokens: $usage->completionTokens,
            costCredits: $this->costCalculator->calculateCost(
                provider: $request->provider,
                model: $request->model,
                inputTokens: $legacyInputTokens,
                outputTokens: $usage->completionTokens,
                cachedInputTokens: $cachedInputTokens,
                cacheStrategy: $cacheStrategy,
                promptTokens: $breakdown->uncachedInputTokens + $breakdown->cacheReadInputTokens + $breakdown->cacheWriteInputTokens,
            ),
            cachedInputTokens: $cachedInputTokens,
            cacheStrategy: $cacheStrategy,
            cacheWriteInputTokens: $breakdown->cacheWriteInputTokens,
            accurateCostCredits: $accurateCost,
        );
    }

    /**
     * Map the request's prompt-caching flag + provider to a CostCalculator cache strategy.
     * Returns null when caching is disabled or the provider doesn't engage write surcharges
     * in our current code path (gateway only injects cache_control for Anthropic).
     */
    private function resolveCacheStrategy(AiRequestDTO $request): ?string
    {
        if (! $request->enablePromptCaching) {
            return null;
        }

        // Today the gateway injects cacheType=ephemeral on Anthropic system prompts + last tool.
        // Other providers consume the cached_tokens value but don't incur write surcharge here.
        if ($request->provider === 'anthropic') {
            return CostCalculator::CACHE_STRATEGY_5M;
        }

        return null;
    }

    /**
     * Each step's tool calls are serialised (sorted name+args) and hashed with MD5.
     * Returns the maximum repeat count for any single hash and the full distribution.
     *
     * @param  Collection<int, AssistantMessage>  $steps
     * @return array{max_repeat: int, distribution: array<string, int>}
     */
    private function analyseToolCallRepetition(Collection $steps): array
    {
        $hashCounts = [];

        foreach ($steps as $step) {
            if (empty($step->toolCalls)) {
                continue;
            }

            $calls = collect($step->toolCalls)
                ->map(function ($tc) {
                    $args = $tc->arguments();
                    ksort($args);
                    $encoded = json_encode($args);
                    // Bound per-call serialization to prevent DoS via oversized payloads
                    if (strlen($encoded) > 4096) {
                        $encoded = substr($encoded, 0, 4096);
                    }

                    return $tc->name.':'.$encoded;
                })
                ->sort()
                ->values()
                ->implode('|');

            $hash = md5($calls);
            $hashCounts[$hash] = ($hashCounts[$hash] ?? 0) + 1;
        }

        if (empty($hashCounts)) {
            return ['max_repeat' => 0, 'distribution' => []];
        }

        return [
            'max_repeat' => max($hashCounts),
            'distribution' => $hashCounts,
        ];
    }

    /**
     * If the request has a teamId, look up team-specific API credentials
     * and inject them into Prism's runtime config. Falls back to platform config.
     * Local HTTP providers (ollama, openai_compatible) use per-request config instead.
     *
     * IMPORTANT: Horizon workers are long-lived processes. config() mutations persist
     * across jobs. This method ALWAYS explicitly sets the config key — to the team key
     * when a BYOK credential exists, or to the platform key otherwise — to prevent
     * a team's API key from leaking into subsequent jobs that use platform fallback.
     *
     * A team anthropic/openai/google key marked rejected (rejected_at set) throws
     * ProviderKeyRejectedException before any HTTP call. Replacing the key clears
     * rejected_at (TeamProviderCredential::booted), which unblocks calls again.
     */
    private function applyTeamCredentials(AiRequestDTO $request): void
    {
        // Only the team-key branch below sets a credential id; reset it so an id
        // bound by an earlier Horizon job never leaks into this call.
        app()->instance('ai.byok_credential_id', null);
        $this->lastAppliedKey = null;

        if (in_array($request->provider, ['ollama', 'openai_compatible', 'litellm_proxy', 'custom_endpoint'], true)) {
            app()->instance('ai.byok_source', null);

            return; // Handled via getPerRequestProviderConfig()
        }

        $configKey = match ($request->provider) {
            'anthropic' => 'prism.providers.anthropic.api_key',
            'openai' => 'prism.providers.openai.api_key',
            'google' => 'prism.providers.gemini.api_key',
            'groq' => 'prism.providers.groq.api_key',
            'openrouter' => 'prism.providers.openrouter.api_key',
            'mistral' => 'prism.providers.mistral.api_key',
            'deepseek' => 'prism.providers.deepseek.api_key',
            'xai' => 'prism.providers.xai.api_key',
            'perplexity' => 'prism.providers.perplexity.api_key',
            'fireworks' => 'prism.providers.fireworks.api_key',
            default => null,
        };

        // Per-request BYOK override — used by Partner Program / finance sub-program flows.
        // Wins over TeamProviderCredential lookup. Override key is NEVER persisted.
        if ($request->providerCredentialOverride !== null && $request->providerCredentialOverride !== '' && $configKey) {
            config([$configKey => $request->providerCredentialOverride]);
            app()->instance('ai.byok_source', 'request_override');

            return;
        }

        if (! $request->teamId) {
            app()->instance('ai.byok_source', $configKey ? 'platform' : null);

            return;
        }

        $credential = TeamProviderCredential::where('team_id', $request->teamId)
            ->where('provider', $request->provider)
            ->where('is_active', true)
            ->first();

        if ($credential && $configKey && isset($credential->credentials['api_key'])) {
            // The provider already rejected this key: fail fast instead of sending
            // it again, and never fall through to the platform key.
            if (in_array($request->provider, ['anthropic', 'openai', 'google'], true) && $credential->isRejected()) {
                throw new ProviderKeyRejectedException($request->provider);
            }

            CredentialEncryption::logAccess(
                $request->teamId,
                'team_provider_credential',
                $credential->id,
                'ai_gateway_call',
                extra: ['provider' => $request->provider, 'model' => $request->model],
            );

            $teamKey = $credential->credentials['api_key'];
            if ($this->keyOverride !== null && in_array($this->keyOverride, $credential->apiKeyPool(), true)) {
                $teamKey = $this->keyOverride;
            }

            config([$configKey => $teamKey]);
            $this->lastAppliedKey = is_string($teamKey) ? $teamKey : null;
            app()->instance('ai.byok_source', 'team');
            app()->instance('ai.byok_credential_id', $credential->id);

            return;
        }

        // No team credential — check if team's plan allows platform fallback.
        // Throw the purpose-built exception (not a raw RuntimeException) so it is
        // recognised as expected backpressure and excluded from Sentry. (#875/#848)
        $team = Team::find($request->teamId);
        if ($team && ! $team->hasFeature('platform_llm_fallback')) {
            throw AiAccessUnavailableException::forTeam();
        }

        // Restore the platform API key, clearing any BYOK key set by a prior
        // Horizon job. Sub-program teams (finance, etc.) resolve from a
        // dedicated key so their LLM spend stays isolated from — and is never
        // billed against — the main platform key; they fall back to the
        // platform key per-provider when the sub-program key is unset.
        if ($configKey) {
            $isSubProgram = $team && ($team->sub_program_slug ?? 'cloud') !== 'cloud';
            $platformKey = $isSubProgram
                ? (config("services.sub_program_api_keys.{$request->provider}")
                    ?: config("services.platform_api_keys.{$request->provider}"))
                : config("services.platform_api_keys.{$request->provider}");
            config([$configKey => $platformKey]);
        }

        app()->instance('ai.byok_source', $configKey ? 'platform' : null);
    }

    private function resolveProvider(string $provider): Provider|string
    {
        return match ($provider) {
            'anthropic' => Provider::Anthropic,
            'openai' => Provider::OpenAI,
            'google' => Provider::Gemini,
            'groq' => Provider::Groq,
            'openrouter' => Provider::OpenRouter,
            'ollama' => Provider::Ollama,
            'mistral' => Provider::Mistral,
            'deepseek' => Provider::DeepSeek,
            'xai' => Provider::XAI,
            'perplexity' => 'perplexity',
            'fireworks' => 'fireworks',
            'openai_compatible' => 'openai_compatible',
            'custom_endpoint' => 'custom_endpoint',
            'litellm_proxy' => 'litellm_proxy',
            default => throw new PrismException("Unsupported provider: {$provider}"),
        };
    }

    /**
     * For providers that use per-request config (ollama, openai_compatible,
     * custom_endpoint), resolve the base URL and optional API key from
     * team credentials and return as per-request config array.
     *
     * @return array<string, string>
     */
    private function getPerRequestProviderConfig(AiRequestDTO $request): array
    {
        // Custom AI endpoints — resolve by team + provider + name
        if ($request->provider === 'custom_endpoint') {
            if (! $request->teamId || ! $request->providerName) {
                throw new RuntimeException(
                    'Custom endpoint requires both teamId and providerName.',
                );
            }

            $credential = TeamProviderCredential::where('team_id', $request->teamId)
                ->where('provider', 'custom_endpoint')
                ->where('name', $request->providerName)
                ->where('is_active', true)
                ->first();

            if (! $credential) {
                throw new RuntimeException(
                    "Custom endpoint '{$request->providerName}' not found or inactive.",
                );
            }

            $creds = $credential->credentials;
            $baseUrl = rtrim($creds['base_url'] ?? '', '/').'/v1/';

            // SSRF protection: block private/internal IPs in cloud mode
            app(SsrfGuard::class)->assertPublicUrl($baseUrl);

            return [
                'url' => $baseUrl,
                'api_key' => $creds['api_key'] ?? '',
            ];
        }

        // Anthropic Fast Mode — per-request beta header. Merged as the provider
        // config 3rd arg to Prism::text()->using() → PrismManager forwards it to
        // the Anthropic provider constructor which sets the anthropic-beta header.
        // CRLF is stripped to prevent HTTP response splitting if the env value is
        // ever misconfigured with stray line terminators.
        if ($request->provider === 'anthropic' && $this->isEffectiveFastMode($request)) {
            $betaId = preg_replace('/[\r\n]/', '', (string) config('ai_routing.fast_mode.beta_identifier'));

            return ['anthropic_beta' => $betaId];
        }

        // Local HTTP providers (ollama, openai_compatible, litellm_proxy)
        if (! in_array($request->provider, ['ollama', 'openai_compatible', 'litellm_proxy'], true)) {
            return [];
        }

        $defaultUrl = config("llm_providers.{$request->provider}.default_url", 'http://localhost:11434');

        $defaults = [
            'url' => $defaultUrl,
            'api_key' => '',
        ];

        if (! $request->teamId) {
            return $defaults;
        }

        $credential = TeamProviderCredential::where('team_id', $request->teamId)
            ->where('provider', $request->provider)
            ->where('is_active', true)
            ->first();

        if (! $credential) {
            return $defaults;
        }

        $creds = $credential->credentials;

        return [
            'url' => $creds['base_url'] ?? $defaultUrl,
            'api_key' => $creds['api_key'] ?? '',
        ];
    }

    /**
     * If provider is a compound key like "custom_endpoint:my-proxy",
     * split it into provider='custom_endpoint' and providerName='my-proxy'.
     * This allows agents/skills to store a single provider string.
     */
    /**
     * Translate a canonical model id (claude-sonnet-4-5) to its OpenRouter
     * vendor-prefixed id (anthropic/claude-sonnet-4.5). OpenRouter rejects bare
     * ids with "not a valid model ID", which trips the per-agent circuit breaker.
     * Ids already containing "/" are left untouched so a raw OpenRouter id still
     * works; unknown bare ids pass through with a warning rather than guessing.
     */
    private function normalizeOpenRouterModel(AiRequestDTO $request): AiRequestDTO
    {
        if (! str_starts_with($request->provider, 'openrouter')) {
            return $request;
        }

        if (str_contains($request->model, '/')) {
            return $request;
        }

        // Array lookup, not dot notation: a bare model id may contain a dot (gpt-4.1).
        $alias = config('ai.providers.openrouter.model_aliases', [])[$request->model] ?? null;

        if (is_string($alias) && $alias !== '') {
            return $request->withModel($alias);
        }

        Log::warning('OpenRouter model has no vendor prefix and no alias — sending as-is; configure ai.providers.openrouter.model_aliases', [
            'model' => $request->model,
        ]);

        return $request;
    }

    private function normalizeCustomEndpoint(AiRequestDTO $request): AiRequestDTO
    {
        // Validate early so the middleware pipeline never runs with null teamId
        if ($request->provider === 'custom_endpoint' && (! $request->teamId || ! $request->providerName)) {
            throw new RuntimeException('Custom endpoint requires both teamId and providerName.');
        }

        if (! str_starts_with($request->provider, 'custom_endpoint:')) {
            return $request;
        }

        $name = substr($request->provider, strlen('custom_endpoint:'));

        return new AiRequestDTO(
            provider: 'custom_endpoint',
            model: $request->model,
            systemPrompt: $request->systemPrompt,
            userPrompt: $request->userPrompt,
            maxTokens: $request->maxTokens,
            outputSchema: $request->outputSchema,
            userId: $request->userId,
            teamId: $request->teamId,
            experimentId: $request->experimentId,
            experimentStageId: $request->experimentStageId,
            agentId: $request->agentId,
            purpose: $request->purpose,
            idempotencyKey: $request->idempotencyKey,
            temperature: $request->temperature,
            fallbackChain: $request->fallbackChain,
            tools: $request->tools,
            maxSteps: $request->maxSteps,
            toolChoice: $request->toolChoice,
            providerName: $name,
            thinkingBudget: $request->thinkingBudget,
            effort: $request->effort,
            workingDirectory: $request->workingDirectory,
            enablePromptCaching: $request->enablePromptCaching,
            complexity: $request->complexity,
            classifiedComplexity: $request->classifiedComplexity,
            budgetPressureLevel: $request->budgetPressureLevel,
            escalationAttempts: $request->escalationAttempts,
            fastMode: $request->fastMode,
        );
    }

    /**
     * @param  Closure(AiRequestDTO): AiResponseDTO  $handler
     * @return Closure(AiRequestDTO): AiResponseDTO
     */
    private function buildPipeline(Closure $handler): Closure
    {
        return array_reduce(
            array_reverse($this->middleware),
            fn (Closure $next, AiMiddlewareInterface $middleware) => fn (AiRequestDTO $request) => $middleware->handle($request, $next),
            $handler,
        );
    }

    /**
     * Resolve whether the request should run with Anthropic Fast Mode enabled.
     * Requires the global kill-switch to be on; then triggers either on explicit
     * DTO flag or when the request purpose matches a configured auto-enable prefix.
     */
    private function isEffectiveFastMode(AiRequestDTO $request): bool
    {
        if (! (bool) config('ai_routing.fast_mode.enabled', false)) {
            return false;
        }

        if ($request->fastMode) {
            return true;
        }

        $purpose = (string) ($request->purpose ?? '');
        if ($purpose === '') {
            return false;
        }

        foreach ((array) config('ai_routing.fast_mode.auto_enable_purpose_prefixes', []) as $prefix) {
            if (is_string($prefix) && $prefix !== '' && str_starts_with($purpose, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sampling parameters were removed from the newer Anthropic models: sending
     * `temperature` to Opus 4.7+, Sonnet 5, Haiku 5, Fable 5 or Mythos 5 comes back as
     * `400 invalid_request_error - temperature is deprecated for this model`.
     * Older models still take it, so it is decided per model rather than
     * dropped for everyone. Prism omits the parameter when it is null.
     */
    private function temperatureFor(AiRequestDTO $request): ?float
    {
        if ($request->provider !== 'anthropic') {
            return $request->temperature;
        }

        return $this->isAdaptiveOnlyAnthropicModel($request->model) ? null : $request->temperature;
    }

    /**
     * `output_config.effort` for the Anthropic models that reject budget_tokens.
     * The level comes from the same budget the older models get (2K → low,
     * 8K → medium, above → high), so effort Auto resolved by BudgetPressureRouting
     * applies too. Effort None maps to low: these models cannot turn thinking off.
     * Null means send nothing and let the model use its own default.
     */
    private function anthropicEffortFor(AiRequestDTO $request): ?string
    {
        if ($request->provider !== 'anthropic' || ! $this->isAdaptiveOnlyAnthropicModel($request->model)) {
            return null;
        }

        $budget = $request->thinkingBudget ?? $request->effort?->toBudgetTokens();

        if ($budget !== null) {
            return match (true) {
                $budget <= 2_000 => 'low',
                $budget <= 8_000 => 'medium',
                default => 'high',
            };
        }

        return $request->effort === ReasoningEffort::None ? 'low' : null;
    }

    /**
     * Map the request's tool choice string to what PrismPHP expects. A raw string would be
     * treated as a specific tool name, so the modes must become enum cases.
     */
    private function resolveToolChoice(AiRequestDTO $request): string|ToolChoice
    {
        $choice = $request->toolChoice;

        // Prism's OpenRouter ToolChoiceMap throws on ToolChoice::Any (it supports only auto and a tool name).
        $openRouterAny = $choice === 'any' && str_starts_with($request->provider, 'openrouter');

        if ($openRouterAny || ($choice !== 'auto' && $choice !== 'none' && $this->rejectsForcedToolChoice($request))) {
            Log::debug('PrismAiGateway: forced tool_choice downgraded to auto', [
                'model' => $request->model,
                'requested' => $choice,
            ]);

            return ToolChoice::Auto;
        }

        return match ($choice) {
            'any' => ToolChoice::Any,
            'auto' => ToolChoice::Auto,
            'none' => ToolChoice::None,
            default => $choice, // specific tool name
        };
    }

    /**
     * Anthropic models (direct or via OpenRouter) that answer HTTP 400 to tool_choice any/tool: Fable 5.1, Mythos 5.1,
     * Opus 5.5 and Sonnet 5.5. Other models (Opus 5, Sonnet 5, Haiku 5.5, 4.x) accept it.
     */
    private function rejectsForcedToolChoice(AiRequestDTO $request): bool
    {
        $viaAnthropic = $request->provider === 'anthropic';
        // OpenRouter forwards "required" to Anthropic and uses dot ids (anthropic/claude-sonnet-5.5).
        $viaOpenRouter = str_starts_with($request->provider, 'openrouter') && str_starts_with($request->model, 'anthropic/');

        return ($viaAnthropic || $viaOpenRouter)
            && preg_match('/(fable-5[.-]1|mythos-5[.-]1|opus-5[.-]5|sonnet-5[.-]5)(?![0-9])/i', $request->model) === 1;
    }

    /**
     * Anthropic models that reject sampling parameters and manual thinking budgets.
     */
    private function isAdaptiveOnlyAnthropicModel(string $model): bool
    {
        return (bool) preg_match('/(opus-(4-7|4-8|5)|sonnet-5|haiku-5|fable-5|mythos-5)/i', $model);
    }
}
