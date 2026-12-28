<?php

namespace App\Domain\Tool\Services;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Services\AgentEgressPolicy;
use App\Domain\Agent\Services\DockerSandboxExecutor;
use App\Domain\Agent\Services\SandboxedWorkspace;
use App\Domain\Agent\Services\ToolCallGovernor;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Audit\Services\OcsfMapper;
use App\Domain\Credential\Models\Credential;
use App\Domain\Experiment\Actions\CaptureScreenshotArtifactsAction;
use App\Domain\Shared\Models\TeamProviderCredential;
use App\Domain\Shared\Services\TeamFeatures;
use App\Domain\Tool\Enums\BuiltInToolKind;
use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Exceptions\BrowserTaskFailedException;
use App\Domain\Tool\Exceptions\BrowserTaskTimeoutException;
use App\Domain\Tool\Exceptions\ResultAsAnswerException;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\BuiltIn\ExecuteCodeHandler;
use App\Support\LlmDefaults;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Prism\Prism\Facades\Tool as PrismTool;
use Prism\Prism\Schema\RawSchema;
use Prism\Prism\Tool as PrismToolObject;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;

class ToolTranslator
{
    /** Invalid UTF-8 in a tool body must never turn json_encode() into false. */
    private const TOOL_PROGRAM_JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    private const TOOL_PROGRAM_TRUNCATION_MARKER = '…[truncated]';

    public function __construct(
        private readonly ?SshExecutor $sshExecutor = null,
    ) {}

    /**
     * Convert a Tool model into PrismPHP Tool objects.
     *
     * @return array<PrismToolObject>
     */
    public function toPrismTools(Tool $tool, array $overrides = [], ?array $orgPolicy = null, ?SandboxedWorkspace $workspace = null, ?Agent $agent = null, ?ToolProgramContext $programContext = null, ?string $task = null): array
    {
        if ($tool->isBuiltIn()) {
            return $this->translateBuiltInTool($tool, $overrides, $orgPolicy, $workspace, $agent, $programContext, $task);
        }

        if ($tool->isMcp()) {
            return $this->translateMcpTool($tool, $overrides, $agent);
        }

        return [];
    }

    /**
     * Build PrismPHP Tools from stored tool_definitions (for MCP tools).
     * Each definition has: name, description, input_schema.
     */
    private function translateMcpTool(Tool $tool, array $overrides, ?Agent $agent = null): array
    {
        $egress = AgentEgressPolicy::forAgent($agent);

        // Cache MCP tool definitions using content hash (not updated_at) to avoid
        // false invalidation when only health_status or other non-definition fields change.
        $rawDefs = $tool->tool_definitions ?? [];
        $contentHash = md5(json_encode($rawDefs));
        $cacheKey = "mcp_tools:{$tool->id}:{$contentHash}";

        $definitions = Cache::remember($cacheKey, 3600, fn () => $rawDefs);
        $enabledFunctions = $overrides['enabled_functions'] ?? null;
        $disabledFunctions = $overrides['disabled_functions'] ?? [];
        $tools = [];

        foreach ($definitions as $definition) {
            $name = $definition['name'] ?? '';
            if (! $name) {
                continue;
            }

            // Apply function filtering
            if ($enabledFunctions !== null && ! in_array($name, $enabledFunctions)) {
                continue;
            }
            if (in_array($name, $disabledFunctions)) {
                continue;
            }

            $prismTool = PrismTool::as($name)
                ->for($definition['description'] ?? '');

            // Add parameters from input_schema
            // Rows written before ToolDefinitionPinner may still hold the raw MCP shape.
            $schema = $definition['input_schema'] ?? $definition['inputSchema'] ?? [];
            $properties = $schema['properties'] ?? [];
            $required = $schema['required'] ?? [];

            foreach ($properties as $paramName => $paramDef) {
                $paramDesc = $paramDef['description'] ?? '';
                $isRequired = in_array($paramName, $required);

                $prismTool = match ($paramDef['type'] ?? 'string') {
                    'string' => $prismTool->withStringParameter($paramName, $paramDesc, $isRequired),
                    'number', 'integer' => $prismTool->withNumberParameter($paramName, $paramDesc, $isRequired),
                    'boolean' => $prismTool->withBooleanParameter($paramName, $paramDesc, $isRequired),
                    default => $prismTool->withStringParameter($paramName, $paramDesc, $isRequired),
                };
            }

            // MCP tool handler: proxy the call to the appropriate MCP client
            $isBridge = $tool->type === ToolType::McpBridge;
            $isStdio = $tool->type === ToolType::McpStdio;
            $serverUrl = $tool->transport_config['url'] ?? null;
            $credentials = (array) $tool->credentials;
            $authHeader = $credentials['api_key'] ?? $credentials['bearer_token'] ?? null;
            // Merge transport_config headers (e.g. stored Authorization) with credentials-derived header
            $configHeaders = $tool->transport_config['headers'] ?? [];
            $mcpHeaders = array_merge(
                $configHeaders,
                $authHeader ? ['Authorization' => "Bearer {$authHeader}"] : [],
            );
            // MCP-spec OAuth: the bearer is resolved at call time so it can be refreshed first.
            $usesOAuth = $tool->type === ToolType::McpHttp
                && ! empty($credentials['oauth']['access_token']);
            $toolModel = $tool;
            $defName = $name;
            $paramNames = array_keys($properties);

            $resultAsAnswer = $toolModel->result_as_answer;

            // If result_as_answer is enabled, register a custom error handler that
            // re-throws ResultAsAnswerException while handling other errors normally.
            // PrismPHP's Tool::handle() catches all Throwable — without this, our
            // exception would be swallowed and turned into an error message string.
            if ($resultAsAnswer) {
                $prismTool->failed(function (\Throwable $e) {
                    if ($e instanceof ResultAsAnswerException) {
                        throw $e;
                    }

                    return 'Error: '.ToolErrorGuard::capMessage($e->getMessage());
                });
            }

            $prismTool->using(function (...$namedArgs) use ($isBridge, $isStdio, $serverUrl, $defName, $toolModel, $mcpHeaders, $resultAsAnswer, $usesOAuth, $egress, $agent): string {
                // PrismPHP passes arguments as named parameters (PHP 8 spread of associative array).
                // Capture via variadic ...$namedArgs — the array is already keyed by param name.
                // Filter out nulls to avoid sending empty optional params to MCP server.
                $arguments = array_filter($namedArgs, fn ($v) => $v !== null);

                if ($usesOAuth) {
                    $oauthClient = app(McpOAuthClient::class);
                    $accessToken = $oauthClient->validAccessToken($toolModel);

                    if ($accessToken === null) {
                        $reason = $oauthClient->lastError($toolModel) ?? 'the OAuth connection is no longer valid';

                        return "Error: Tool '{$toolModel->name}' needs to be re-connected via OAuth: {$reason}";
                    }

                    // Overrides api_key/bearer_token and any Authorization header from transport_config.
                    $mcpHeaders = array_filter(
                        $mcpHeaders,
                        fn ($key) => strcasecmp((string) $key, 'Authorization') !== 0,
                        ARRAY_FILTER_USE_KEY,
                    );
                    $mcpHeaders['Authorization'] = "Bearer {$accessToken}";
                }

                // Opt-in per-agent egress allowlist (HTTP MCP only).
                if ($egress !== null && ! $isBridge && ! $isStdio && $serverUrl && ! AgentEgressPolicy::allowsUrl($egress, $serverUrl)) {
                    $blockedHost = (string) (parse_url($serverUrl, PHP_URL_HOST) ?: 'unknown');
                    Log::warning('ToolTranslator: MCP call blocked by agent egress policy', [
                        'agent_id' => $agent?->id,
                        'tool' => $toolModel->name,
                        'host' => $blockedHost,
                    ]);

                    return AgentEgressPolicy::denialMessage($blockedHost);
                }

                try {
                    if ($isBridge) {
                        $result = app(McpBridgeClient::class)->callTool($toolModel, $defName, $arguments);
                    } elseif ($isStdio) {
                        $result = app(McpStdioClient::class)->callTool($toolModel, $defName, $arguments);
                    } elseif (! $serverUrl) {
                        return "Error: Tool '{$defName}' on server '{$toolModel->name}' has no URL configured.";
                    } else {
                        $result = app(McpHttpClient::class)->callTool($serverUrl, $defName, $arguments, $mcpHeaders);
                    }

                    // If tool has result_as_answer, short-circuit the LLM loop
                    if ($resultAsAnswer) {
                        throw new ResultAsAnswerException($result, $defName);
                    }

                    return $result;
                } catch (ResultAsAnswerException $e) {
                    throw $e; // Re-throw — must not be caught by generic handler
                } catch (\Throwable $e) {
                    $client = $isBridge ? 'McpBridgeClient' : ($isStdio ? 'McpStdioClient' : 'McpHttpClient');
                    Log::error("{$client} error", [
                        'tool' => $toolModel->name,
                        'function' => $defName,
                        'error' => $e->getMessage(),
                    ]);

                    return "Error calling {$defName}: {$e->getMessage()}";
                }
            });

            $tools[] = $prismTool;
        }

        return $tools;
    }

    /**
     * Build PrismPHP Tools for built-in host capabilities.
     */
    private function translateBuiltInTool(Tool $tool, array $overrides, ?array $orgPolicy = null, ?SandboxedWorkspace $workspace = null, ?Agent $agent = null, ?ToolProgramContext $programContext = null, ?string $task = null): array
    {
        $kind = BuiltInToolKind::tryFrom($tool->transport_config['kind'] ?? 'bash');

        return match ($kind) {
            BuiltInToolKind::ProgrammaticToolCalling => $this->buildToolProgramTools($workspace, $programContext, $agent),
            BuiltInToolKind::Bash => $this->buildBashTools($tool, $overrides, $orgPolicy, $workspace, $agent, $task),
            BuiltInToolKind::Filesystem => $this->buildFilesystemTools($tool, $overrides, $workspace, $agent, $task),
            BuiltInToolKind::Browser => $this->buildBrowserTools($tool, $agent),
            BuiltInToolKind::Ssh => $this->buildSshTools($tool, $overrides, $agent, $task),
            BuiltInToolKind::BrowserRelay => $this->buildBrowserRelayTools($tool),
            BuiltInToolKind::ComputerUse => $this->buildComputerUseTools($tool),
            BuiltInToolKind::BrowserUseCloud => $this->buildBrowserUseCloudTools($tool, $agent),
            BuiltInToolKind::ExecuteCode => $this->buildExecuteCodeTools($tool, $workspace),
            BuiltInToolKind::Plan => $this->buildPlanTools($workspace, $agent),
            default => [],
        };
    }

    private function buildBashTools(Tool $tool, array $overrides, ?array $orgPolicy = null, ?SandboxedWorkspace $workspace = null, ?Agent $agent = null, ?string $task = null): array
    {
        $config = $tool->transport_config;
        $allowedCommands = $config['allowed_commands'] ?? [
            'curl', 'jq', 'python3', 'node', 'grep', 'awk', 'sed',
            'cat', 'echo', 'ls', 'find', 'wc', 'head', 'tail', 'sort', 'uniq',
        ];
        $allowedPaths = $config['allowed_paths'] ?? ['/tmp/agent-workspace'];
        $timeout = $tool->settings['timeout'] ?? 30;
        $maxOutputChars = 10000;
        // Credential env vars injected by ResolveAgentToolsAction (from agent's tool credentials)
        $credentialEnv = $config['env'] ?? [];

        $pathDescription = $workspace ? 'sandbox workspace' : implode(', ', $allowedPaths);
        $commandDescription = implode(', ', $allowedCommands);

        return [
            PrismTool::as('bash_execute')
                ->for("Execute a shell command. Allowed commands: {$commandDescription}. Working directory restricted to: {$pathDescription}")
                ->withStringParameter('command', 'The shell command to execute')
                ->withStringParameter('working_directory', 'Working directory relative to sandbox root (sandbox mode) or absolute path', required: false)
                ->using(function (string $command, ?string $working_directory = null) use ($allowedCommands, $allowedPaths, $timeout, $maxOutputChars, $orgPolicy, $workspace, $tool, $credentialEnv, $agent, $task): string {
                    // Per-tool-call governance (reviewer-lockout + OnToolCall guardrails).
                    if (($denied = $this->governanceDenial($agent, 'bash_execute', ['command' => $command, 'working_directory' => $working_directory], $tool, $workspace, $task)) !== null) {
                        return $denied;
                    }

                    // just-bash sidecar mode: route through the Node.js bash-sidecar container
                    if ($workspace && config('agent.bash_sandbox_mode') === 'just_bash') {
                        // Execution-time plan check: allows cloud to block on plan downgrade.
                        // Cloud registers 'bash.plan_gate' as a callable (team_id → bool).
                        if ($tool->team_id && app()->bound('bash.plan_gate')) {
                            $gate = app('bash.plan_gate');
                            if (! $gate($tool->team_id)) {
                                return 'Error: Sandboxed bash requires a paid plan (Starter or above). Please upgrade to continue using this tool.';
                            }
                        }

                        $policy = app(CommandSecurityPolicy::class);
                        $validation = $policy->validate(
                            $command, null, $allowedCommands, [], null, null, $orgPolicy,
                        );

                        if (! $validation->allowed) {
                            return "Error: {$validation->reason}";
                        }

                        $sessionId = $workspace->sidecarSessionId();
                        if ($sessionId === null) {
                            return 'Error: Bash sandbox session not initialised';
                        }

                        // Cap timeout to the plan's sandboxed_bash_timeout limit.
                        // Cloud registers 'bash.timeout_gate' as a callable (team_id → int seconds).
                        $effectiveTimeout = $timeout;
                        if ($tool->team_id && app()->bound('bash.timeout_gate')) {
                            $planTimeout = app('bash.timeout_gate')($tool->team_id);
                            if ($planTimeout > 0) {
                                $effectiveTimeout = min($effectiveTimeout, $planTimeout);
                            }
                        }

                        $output = app(BashSidecarClient::class)->run($sessionId, $command, $effectiveTimeout * 1000);

                        // Audit every command executed in production (cloud) environment
                        if (app()->environment('production') && $tool->team_id) {
                            $ocsf = OcsfMapper::classify('bash.command_executed');
                            AuditEntry::create([
                                'team_id' => $tool->team_id,
                                'event' => 'bash.command_executed',
                                'ocsf_class_uid' => $ocsf['class_uid'],
                                'ocsf_severity_id' => $ocsf['severity_id'],
                                'properties' => [
                                    'command_preview' => substr($command, 0, 200),
                                    'exit_code' => $output['exitCode'],
                                    'session_id' => $sessionId,
                                    'tool_id' => $tool->id,
                                ],
                                'created_at' => now(),
                            ]);
                        }

                        if ($output['stdout'] !== '') {
                            return $output['stdout'];
                        }

                        if ($output['stderr'] !== '') {
                            return "stderr: {$output['stderr']}";
                        }

                        return "(exit {$output['exitCode']})";
                    }

                    // Docker sandbox mode: run in isolated container
                    if ($workspace && config('agent.bash_sandbox_mode') === 'docker') {
                        $executor = app(DockerSandboxExecutor::class);
                        $networkPolicy = $tool->network_policy; // nullable array from Tool model
                        $result = $executor->execute($command, $workspace, $timeout, $credentialEnv ?: null, $networkPolicy);

                        return $result['stdout'] ?: $result['stderr'] ?: "(exit {$result['exit_code']})";
                    }

                    // PHP mode with sandbox: override working directory to sandbox root
                    if ($workspace) {
                        $cwd = $working_directory
                            ? $workspace->resolve($working_directory)
                            : $workspace->root();

                        return $this->executeBashCommand($command, $cwd, $allowedCommands, [$workspace->root()], $timeout, $maxOutputChars, orgSecurityPolicy: $orgPolicy, credentialEnv: $credentialEnv ?: null);
                    }

                    // Legacy mode: use configured allowed paths
                    return $this->executeBashCommand($command, $working_directory, $allowedCommands, $allowedPaths, $timeout, $maxOutputChars, orgSecurityPolicy: $orgPolicy, credentialEnv: $credentialEnv ?: null);
                }),
        ];
    }

    /**
     * @param  array<string, string>|null  $credentialEnv  Credential env vars to inject into process
     */
    private function executeBashCommand(
        string $command,
        ?string $workingDirectory,
        array $allowedCommands,
        array $allowedPaths,
        int $timeout,
        int $maxOutputChars,
        ?array $projectCommandPolicy = null,
        ?array $agentCommandPolicy = null,
        ?array $orgSecurityPolicy = null,
        ?array $credentialEnv = null,
    ): string {
        $cwd = $workingDirectory ?? $allowedPaths[0] ?? '/tmp';

        // Delegate security validation to CommandSecurityPolicy
        $policy = app(CommandSecurityPolicy::class);
        $validation = $policy->validate(
            $command, $cwd, $allowedCommands, $allowedPaths,
            $projectCommandPolicy, $agentCommandPolicy, $orgSecurityPolicy,
        );

        if (! $validation->allowed) {
            return "Error: {$validation->reason}";
        }

        if ($validation->requiresApproval) {
            activity('tool_security')
                ->withProperties([
                    'command' => $command,
                    'level' => $validation->level,
                    'working_directory' => $cwd,
                ])
                ->log("Command requires approval: {$command}");
        }

        // Ensure the working directory exists
        if (! is_dir($cwd)) {
            @mkdir($cwd, 0755, true);
        }

        $process = Process::timeout($timeout)->path($cwd);

        if (! empty($credentialEnv)) {
            $process = $process->env($credentialEnv);
        }

        $result = $process->run($command);

        if ($result->successful()) {
            $output = $result->output();

            return mb_strlen($output) > $maxOutputChars
                ? mb_substr($output, 0, $maxOutputChars)."\n... [output truncated at {$maxOutputChars} chars]"
                : $output;
        }

        $errorOutput = mb_substr($result->errorOutput(), 0, 2000);

        return "Command failed (exit {$result->exitCode()}): {$errorOutput}";
    }

    private function buildFilesystemTools(Tool $tool, array $overrides, ?SandboxedWorkspace $workspace = null, ?Agent $agent = null, ?string $task = null): array
    {
        $config = $tool->transport_config;
        $allowedPaths = $config['allowed_paths'] ?? ['/tmp/agent-workspace'];
        $readOnly = $config['read_only'] ?? false;
        $maxReadSize = 50000;
        $pathDescription = $workspace ? 'sandbox workspace' : implode(', ', $allowedPaths);

        $tools = [];

        // Read file
        $tools[] = PrismTool::as('file_read')
            ->for("Read a file's contents. Paths restricted to: {$pathDescription}")
            ->withStringParameter('path', 'Path to the file (relative to sandbox root in sandbox mode, absolute otherwise)')
            ->using(function (string $path) use ($allowedPaths, $maxReadSize, $workspace): string {
                try {
                    $absolute = $workspace ? $workspace->resolve($path) : $path;
                } catch (\OutOfBoundsException $e) {
                    return "Error: {$e->getMessage()}";
                }

                if (! $workspace && ! $this->isPathAllowed($absolute, $allowedPaths)) {
                    return "Error: Path '{$path}' is outside allowed directories.";
                }
                if (! file_exists($absolute)) {
                    return "Error: File not found: {$path}";
                }
                $content = file_get_contents($absolute);
                if ($content === false) {
                    return "Error: Could not read file: {$path}";
                }

                return mb_strlen($content) > $maxReadSize
                    ? mb_substr($content, 0, $maxReadSize)."\n... [truncated at {$maxReadSize} chars]"
                    : $content;
            });

        // List directory
        $tools[] = PrismTool::as('file_list')
            ->for("List files in a directory. Paths restricted to: {$pathDescription}")
            ->withStringParameter('path', 'Path to the directory (relative to sandbox root in sandbox mode, absolute otherwise)')
            ->using(function (string $path) use ($allowedPaths, $workspace): string {
                try {
                    $absolute = $workspace ? $workspace->resolve($path) : $path;
                } catch (\OutOfBoundsException $e) {
                    return "Error: {$e->getMessage()}";
                }

                if (! $workspace && ! $this->isPathAllowed($absolute, $allowedPaths)) {
                    return "Error: Path '{$path}' is outside allowed directories.";
                }
                if (! is_dir($absolute)) {
                    return "Error: Not a directory: {$path}";
                }
                $entries = scandir($absolute);

                return implode("\n", array_diff($entries ?: [], ['.', '..']));
            });

        // Write file (if not read-only)
        if (! $readOnly) {
            $tools[] = PrismTool::as('file_write')
                ->for("Write content to a file. Paths restricted to: {$pathDescription}")
                ->withStringParameter('path', 'Path to the file (relative to sandbox root in sandbox mode, absolute otherwise)')
                ->withStringParameter('content', 'The content to write')
                ->using(function (string $path, string $content) use ($allowedPaths, $workspace, $agent, $tool, $task): string {
                    // Per-tool-call governance (reviewer-lockout + OnToolCall guardrails).
                    if (($denied = $this->governanceDenial($agent, 'file_write', ['path' => $path, 'content' => $content], $tool, $workspace, $task)) !== null) {
                        return $denied;
                    }

                    try {
                        $absolute = $workspace ? $workspace->resolve($path) : $path;
                    } catch (\OutOfBoundsException $e) {
                        return "Error: {$e->getMessage()}";
                    }

                    if (! $workspace && ! $this->isPathAllowed($absolute, $allowedPaths)) {
                        return "Error: Path '{$path}' is outside allowed directories.";
                    }
                    $dir = dirname($absolute);
                    if (! is_dir($dir)) {
                        @mkdir($dir, 0700, true);
                    }
                    $bytes = file_put_contents($absolute, $content);

                    return $bytes !== false
                        ? "Written {$bytes} bytes to {$path}"
                        : "Error: Could not write to {$path}";
                });
        }

        return $tools;
    }

    /**
     * Build the `update_plan` planning tool (deepagents write_todos borrow).
     *
     * Gives a solo agent a live, self-authored to-do list it rewrites in full
     * on every call (replace semantics). The rendered plan is returned as the
     * tool result so the model always sees its current plan as fresh context —
     * that echo-back is the coherence mechanism — and persisted to plan.md in
     * the sandbox workspace when one is present. Flag-gated: returns no tool
     * unless agent.planning_tool.enabled is true.
     *
     * Distinct from the system-authored feature-list.json (done-criteria) and
     * the append-only progress.md (iteration log) in the workspace contract.
     *
     * @return array<PrismToolObject>
     */
    private function buildPlanTools(?SandboxedWorkspace $workspace = null, ?Agent $agent = null): array
    {
        if (! app(TeamFeatures::class)->enabled('agent_planning_tool', $agent?->team_id)) {
            return [];
        }

        return [
            PrismTool::as('update_plan')
                ->for(
                    'Maintain your live working plan / to-do list for this task (alias: write_todos). '
                    .'Call this at the start of a multi-step task and again whenever the plan changes. '
                    .'Always pass the COMPLETE current list — it replaces the previous plan, it does not append. '
                    .'Keep exactly one item in_progress at a time and mark items completed as you finish them.',
                )
                ->withStringParameter(
                    'todos',
                    'JSON array of plan items. Each item: {"content": "<step>", "status": "pending|in_progress|completed"}.',
                )
                ->withStringParameter(
                    'note',
                    'Optional one-line rationale for this plan update.',
                    required: false,
                )
                ->using(function (string $todos, ?string $note = null) use ($workspace): string {
                    try {
                        $items = $this->parsePlanTodos($todos);
                    } catch (\InvalidArgumentException $e) {
                        return 'Error: '.$e->getMessage();
                    }

                    $rendered = $this->renderPlan($items, $note);

                    if ($workspace !== null) {
                        // resolve() guards traversal; 'plan.md' is a literal name.
                        file_put_contents($workspace->resolve('plan.md'), $rendered);
                    }

                    return $rendered;
                }),
        ];
    }

    /**
     * Parse and validate the agent-supplied todo list, tolerant of the
     * markdown-fenced / dirty JSON that local agents emit.
     *
     * @return list<array{content: string, status: string}>
     *
     * @throws \InvalidArgumentException with an actionable message the model can self-correct from
     */
    private function parsePlanTodos(string $raw): array
    {
        $valid = ['pending', 'in_progress', 'completed'];
        $shape = 'Expected a non-empty JSON array of {"content": string, "status": "pending|in_progress|completed"}.';

        $trimmed = trim($raw);
        // Strip a leading/trailing markdown code fence if present.
        $trimmed = trim(preg_replace('/^```[a-zA-Z0-9]*\s*|\s*```$/m', '', $trimmed) ?? $trimmed);

        $decoded = json_decode($trimmed, true);
        if (! is_array($decoded)) {
            // Fallback: extract the outermost array literal.
            $start = strpos($trimmed, '[');
            $end = strrpos($trimmed, ']');
            if ($start !== false && $end !== false && $end > $start) {
                $decoded = json_decode(substr($trimmed, $start, $end - $start + 1), true);
            }
        }

        if (! is_array($decoded) || $decoded === []) {
            throw new \InvalidArgumentException("Could not parse `todos`. {$shape}");
        }

        $items = [];
        foreach ($decoded as $entry) {
            if (! is_array($entry)) {
                throw new \InvalidArgumentException("Each plan item must be an object. {$shape}");
            }
            $content = trim((string) ($entry['content'] ?? ''));
            $status = (string) ($entry['status'] ?? '');
            if ($content === '') {
                throw new \InvalidArgumentException("A plan item is missing `content`. {$shape}");
            }
            if (! in_array($status, $valid, true)) {
                throw new \InvalidArgumentException(
                    "Invalid status '{$status}' for item '{$content}'. Use one of: ".implode(', ', $valid).'.',
                );
            }
            $items[] = ['content' => $content, 'status' => $status];
        }

        return $items;
    }

    /**
     * Render the plan as an ASCII checklist with a counts summary.
     *
     * @param  list<array{content: string, status: string}>  $items
     */
    private function renderPlan(array $items, ?string $note = null): string
    {
        $glyph = [
            'pending' => '[ ]',
            'in_progress' => '[~]',
            'completed' => '[x]',
        ];

        $lines = ['# Plan'];
        if ($note !== null && trim($note) !== '') {
            $lines[] = '';
            $lines[] = '_'.trim($note).'_';
        }
        $lines[] = '';

        $counts = ['pending' => 0, 'in_progress' => 0, 'completed' => 0];
        foreach ($items as $item) {
            $counts[$item['status']]++;
            $lines[] = $glyph[$item['status']].' '.$item['content'];
        }

        $lines[] = '';
        $lines[] = "{$counts['completed']} done, {$counts['in_progress']} in progress, {$counts['pending']} todo";

        return implode("\n", $lines)."\n";
    }

    private function buildBrowserTools(Tool $tool, ?Agent $agent = null): array
    {
        $mode = config('agent.browser_sandbox_mode', 'disabled');

        if ($mode === 'disabled') {
            // Return an inert tool that explains the plan requirement instead of nothing,
            // so the LLM can surface a clear message rather than silently failing.
            return [
                PrismTool::as('browser_task')
                    ->for('Autonomously browse the web to complete a task (navigate, click, fill forms, extract data)')
                    ->withStringParameter('task', 'Natural language description of the browsing task to perform')
                    ->withStringParameter('start_url', 'Optional starting URL', required: false)
                    ->withParameter(new RawSchema('max_steps', ['type' => ['integer', 'string'], 'description' => 'Maximum number of browser steps (default: 10)']), required: false)
                    ->using(fn () => 'Error: Browser automation requires a paid plan. Please upgrade to Starter or above.'),
            ];
        }

        $toolModel = $tool;

        return [
            PrismTool::as('browser_task')
                ->for('Autonomously browse the web to complete a task (navigate, click, fill forms, extract data). Returns the extracted result as text. Set headless=false for sites with anti-bot protection (Reddit, Cloudflare-protected sites) — runs in a virtual display.')
                ->withStringParameter('task', 'Natural language description of the browsing task to perform')
                ->withStringParameter('start_url', 'Optional starting URL to begin from', required: false)
                ->withParameter(new RawSchema('max_steps', ['type' => ['integer', 'string'], 'description' => 'Maximum number of browser steps (default: 10, plan-capped)']), required: false)
                ->withStringParameter('headless', 'Run browser in headless mode. Pass "true" (default) or "false". Use "false" for sites with anti-bot detection (Reddit, Cloudflare challenges) — uses a real visible Chrome in a virtual display.', required: false)
                ->using(function (string $task, ?string $start_url = null, int|string|null $max_steps = null, ?string $headless = null) use ($mode, $toolModel, $agent): string {
                    if ($denial = $this->browserPlanDenial($toolModel)) {
                        return $denial;
                    }

                    $options = $this->browserTaskOptions($toolModel, $mode, $start_url, self::normaliseMaxSteps($max_steps), $headless);

                    $options = $this->applyAgentEgress($options, $agent);
                    if (is_string($options)) {
                        return $options;
                    }

                    return $this->executeBrowserTask($toolModel, $mode, $task, $options);
                }),
        ];
    }

    /**
     * Execution-time plan gate for browser automation. Returns an error string to
     * surface to the LLM when the team's plan disallows it, or null when allowed.
     */
    private function browserPlanDenial(Tool $toolModel): ?string
    {
        if ($toolModel->team_id && app()->bound('browser.plan_gate')) {
            $gate = app('browser.plan_gate');
            if (! $gate($toolModel->team_id)) {
                return 'Error: Browser automation requires a paid plan (Starter or above). Please upgrade to continue.';
            }
        }

        return null;
    }

    /**
     * Build the browser-use run options for a task: plan-capped step/timeout limits,
     * start URL, network allowlist, sidecar BYOK LLM creds, proxy, CDP, headless.
     *
     * @return array<string, mixed>
     */
    /**
     * The advertised schema for `max_steps` accepts integer OR string because
     * providers validate the model's tool call against it server-side and reject
     * the whole call on a type mismatch — Groq returned
     * `invalid_request_error … /max_steps: expected number, but got string`
     * (Sentry #1084) when the model emitted "10" instead of 10. We cannot coerce
     * a call we never receive, so the schema tolerates both and we normalise here.
     */
    private static function normaliseMaxSteps(int|string|null $maxSteps): ?int
    {
        return $maxSteps === null || $maxSteps === '' ? null : (int) $maxSteps;
    }

    private function browserTaskOptions(Tool $toolModel, string $mode, ?string $startUrl, ?int $maxSteps, ?string $headless): array
    {
        // Cap max_steps to the plan limit.
        $effectiveMaxSteps = $maxSteps ?? 10;
        if ($toolModel->team_id && app()->bound('browser.max_steps_gate')) {
            $planMaxSteps = app('browser.max_steps_gate')($toolModel->team_id);
            if ($planMaxSteps > 0) {
                $effectiveMaxSteps = min($effectiveMaxSteps, $planMaxSteps);
            }
        }

        // Resolve timeout from plan.
        $timeoutSeconds = 120;
        if ($toolModel->team_id && app()->bound('browser.timeout_gate')) {
            $planTimeout = app('browser.timeout_gate')($toolModel->team_id);
            if ($planTimeout > 0) {
                $timeoutSeconds = $planTimeout;
            }
        }

        $options = [
            'max_steps' => $effectiveMaxSteps,
            'timeout_seconds' => $timeoutSeconds,
        ];

        if ($startUrl) {
            $options['start_url'] = $startUrl;
        }

        // Network policy — restrict browser to an allowlist of hosts.
        // Stored per-tool as tools.network_policy.allowed_domains (JSONB).
        // Enforced at the browser-use level by the Python sidecar and the
        // browser-use Cloud API. Null/empty = no restriction (backward-compat).
        $allowedDomains = $toolModel->network_policy['allowed_domains'] ?? null;
        if (is_array($allowedDomains) && ! empty($allowedDomains)) {
            $options['allowed_domains'] = array_values(array_filter(
                $allowedDomains,
                fn ($d) => is_string($d) && $d !== '',
            ));
        }

        // Resolve BYOK credentials for the sidecar LLM.
        if ($mode === 'sidecar' && $toolModel->team_id) {
            $byok = $this->resolveBrowserByok($toolModel->team_id);
            if ($byok) {
                $options['llm_api_key'] = $byok['api_key'];
                $options['llm_provider'] = $byok['provider'];
                $options['llm_model'] = $byok['model'];
            }
        }

        // Per-tool proxy — resolved from linked Credential (type: proxy).
        $proxyUrl = $this->resolveProxyUrl($toolModel);
        if ($proxyUrl) {
            $options['proxy_url'] = $proxyUrl;
        }

        // Remote browser via CDP (e.g. OpenClaw real Chrome).
        $cdpUrl = $toolModel->transport_config['cdp_url'] ?? null;
        if ($cdpUrl) {
            $options['cdp_url'] = $cdpUrl;
        }

        // Headless mode — agent-controlled, falls back to tool config default.
        if ($headless !== null && $headless !== '') {
            $options['headless'] = filter_var($headless, FILTER_VALIDATE_BOOLEAN);
        } elseif (isset($toolModel->transport_config['headless'])) {
            $options['headless'] = (bool) $toolModel->transport_config['headless'];
        }

        return $options;
    }

    /**
     * Apply the agent's opt-in egress allowlist to browser run options.
     * Returns the options (with allowed_domains narrowed) or a denial string.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>|string
     */
    private function applyAgentEgress(array $options, ?Agent $agent): array|string
    {
        $egress = AgentEgressPolicy::forAgent($agent);
        if ($egress === null) {
            return $options;
        }

        if (! empty($options['start_url']) && ! AgentEgressPolicy::allowsUrl($egress, (string) $options['start_url'])) {
            $host = (string) (parse_url((string) $options['start_url'], PHP_URL_HOST) ?: 'unknown');
            Log::warning('ToolTranslator: browser start_url blocked by agent egress policy', [
                'agent_id' => $agent?->id,
                'host' => $host,
            ]);

            return AgentEgressPolicy::denialMessage($host);
        }

        $noneAllowed = 'Error: blocked by egress policy — none of this tool\'s allowed domains are permitted for this agent.';

        if ($egress === []) {
            return $noneAllowed;
        }

        if (empty($options['allowed_domains'])) {
            $options['allowed_domains'] = $egress;

            return $options;
        }

        $kept = [];
        foreach ($options['allowed_domains'] as $entry) {
            $entry = (string) $entry;
            if (str_starts_with($entry, '*.')) {
                $permitted = in_array(strtolower($entry), $egress, true);
                if (! $permitted) {
                    $base = strtolower(substr($entry, 2));
                    foreach ($egress as $allowed) {
                        if (str_starts_with($allowed, '*.') && str_ends_with($base, substr($allowed, 1))) {
                            $permitted = true;
                            break;
                        }
                    }
                }
            } else {
                $permitted = AgentEgressPolicy::allowsHost($egress, $entry);
            }

            if ($permitted) {
                $kept[] = $entry;
            }
        }

        if ($kept === []) {
            return $noneAllowed;
        }

        $options['allowed_domains'] = $kept;

        return $options;
    }

    /**
     * Run a browser task via the configured backend (cloud/sidecar), capture any
     * screenshots as artifacts, audit in production, and return truncated output.
     *
     * @param  array<string, mixed>  $options
     */
    private function executeBrowserTask(Tool $toolModel, string $mode, string $task, array $options): string
    {
        // Resolve API key from tool credentials or env fallback.
        /** @var array<string, mixed> $credentials */
        $credentials = (array) $toolModel->credentials;
        $apiKey = $credentials['api_key'] ?? config('agent.browser_use_cloud_api_key', '');

        try {
            if ($mode === 'cloud') {
                $result = app(BrowserUseCloudClient::class, ['apiKey' => $apiKey])->run($task, $options);
            } elseif ($mode === 'sidecar') {
                $result = app(BrowserSidecarClient::class)->run($task, $options);
            } else {
                return "Error: Unknown browser sandbox mode: {$mode}";
            }
        } catch (BrowserTaskTimeoutException $e) {
            return "Error: {$e->getMessage()}";
        } catch (BrowserTaskFailedException $e) {
            return "Error: {$e->getMessage()}";
        } catch (\Throwable $e) {
            Log::error('BrowserTool error', ['error' => $e->getMessage(), 'team_id' => $toolModel->team_id]);

            return 'Error: Browser task encountered an unexpected error. Please try again.';
        }

        // Capture screenshots as artifacts when available and experiment context is set.
        $screenshots = $result['screenshots'] ?? [];
        if (! empty($screenshots) && $toolModel->team_id && app()->bound('ai.current_experiment_id')) {
            try {
                app(CaptureScreenshotArtifactsAction::class)->execute(
                    screenshots: $screenshots,
                    teamId: $toolModel->team_id,
                    experimentId: app('ai.current_experiment_id'),
                    agentId: app()->bound('ai.current_agent_id') ? app('ai.current_agent_id') : null,
                    stepIndex: 1,
                );
            } catch (\Throwable $e) {
                Log::warning('ToolTranslator: screenshot artifact capture failed', [
                    'error' => $e->getMessage(),
                    'team_id' => $toolModel->team_id,
                ]);
            }
        }

        // Audit every browser task in production.
        if (app()->environment('production') && $toolModel->team_id) {
            $ocsf = OcsfMapper::classify('browser.task_executed');
            AuditEntry::create([
                'team_id' => $toolModel->team_id,
                'event' => 'browser.task_executed',
                'ocsf_class_uid' => $ocsf['class_uid'],
                'ocsf_severity_id' => $ocsf['severity_id'],
                'properties' => [
                    'task_preview' => substr($task, 0, 200),
                    'status' => $result['status'],
                    'duration_ms' => $result['duration_ms'],
                    'steps_taken' => $result['steps_taken'],
                    'mode' => $mode,
                    'tool_id' => $toolModel->id,
                ],
                'created_at' => now(),
            ]);
        }

        $output = $result['output'];

        // Truncate to avoid context overflow (50k chars ≈ ~12k tokens).
        if (mb_strlen($output) > 50000) {
            $output = mb_substr($output, 0, 50000)."\n... [output truncated]";
        }

        return $output ?: '(Task completed with no text output)';
    }

    /**
     * Explicit "browser_use_cloud" tool kind — always routes to the browser-use
     * Cloud REST API (cloud.browser-use.com) regardless of the global
     * browser_sandbox_mode. Lets a team provision a dedicated Cloud-backed
     * browser tool with its own BYOK api_key stored in $tool->credentials,
     * independent of the platform's default browser mode.
     *
     * @see https://docs.browser-use.com/cloud/api-reference
     */
    private function buildBrowserUseCloudTools(Tool $tool, ?Agent $agent = null): array
    {
        $toolModel = $tool;

        return [
            PrismTool::as('browser_task')
                ->for('Autonomously browse the web to complete a task via browser-use Cloud (cloud.browser-use.com). Natural language task description, returns the extracted result as text. Good for: form filling, data extraction, multi-step navigation, sites that need a real browser.')
                ->withStringParameter('task', 'Natural language description of the browsing task to perform')
                ->withStringParameter('start_url', 'Optional starting URL to begin from', required: false)
                ->withParameter(new RawSchema('max_steps', ['type' => ['integer', 'string'], 'description' => 'Maximum number of browser steps (default: 10)']), required: false)
                ->using(function (string $task, ?string $start_url = null, int|string|null $max_steps = null) use ($toolModel, $agent): string {
                    // Execution-time plan gate — cloud registers 'browser.plan_gate' as a callable.
                    if ($toolModel->team_id && app()->bound('browser.plan_gate')) {
                        $gate = app('browser.plan_gate');
                        if (! $gate($toolModel->team_id)) {
                            return 'Error: Browser automation requires a paid plan (Starter or above). Please upgrade to continue.';
                        }
                    }

                    $effectiveMaxSteps = self::normaliseMaxSteps($max_steps) ?? 10;
                    if ($toolModel->team_id && app()->bound('browser.max_steps_gate')) {
                        $planMaxSteps = app('browser.max_steps_gate')($toolModel->team_id);
                        if ($planMaxSteps > 0) {
                            $effectiveMaxSteps = min($effectiveMaxSteps, $planMaxSteps);
                        }
                    }

                    $timeoutSeconds = 120;
                    if ($toolModel->team_id && app()->bound('browser.timeout_gate')) {
                        $planTimeout = app('browser.timeout_gate')($toolModel->team_id);
                        if ($planTimeout > 0) {
                            $timeoutSeconds = $planTimeout;
                        }
                    }

                    $options = [
                        'max_steps' => $effectiveMaxSteps,
                        'timeout_seconds' => $timeoutSeconds,
                    ];

                    if ($start_url) {
                        $options['start_url'] = $start_url;
                    }

                    // Network policy — see buildBrowserTools() for rationale.
                    $allowedDomains = $toolModel->network_policy['allowed_domains'] ?? null;
                    if (is_array($allowedDomains) && ! empty($allowedDomains)) {
                        $options['allowed_domains'] = array_values(array_filter(
                            $allowedDomains,
                            fn ($d) => is_string($d) && $d !== '',
                        ));
                    }

                    $options = $this->applyAgentEgress($options, $agent);
                    if (is_string($options)) {
                        return $options;
                    }

                    // API key resolution order:
                    //  1. team-owned tool: encrypted $toolModel->credentials['api_key']
                    //  2. platform template activated per-team: credential_overrides
                    //     are merged into transport_config.env by ResolveAgentToolsAction
                    //  3. platform-wide env var BROWSER_USE_CLOUD_API_KEY (fallback)
                    /** @var array<string, mixed> $credentials */
                    $credentials = (array) $toolModel->credentials;
                    $envBag = $toolModel->transport_config['env'] ?? [];
                    $apiKey = $credentials['api_key']
                        ?? ($envBag['api_key'] ?? null)
                        ?? ($envBag['API_KEY'] ?? null)
                        ?? config('agent.browser_use_cloud_api_key', '');

                    if ($apiKey === '') {
                        return 'Error: browser-use Cloud requires an API key. Add it to the tool credentials (field: api_key) — get one at https://cloud.browser-use.com/settings.';
                    }

                    try {
                        $result = app(BrowserUseCloudClient::class, ['apiKey' => $apiKey])->run($task, $options);
                    } catch (BrowserTaskTimeoutException $e) {
                        return "Error: {$e->getMessage()}";
                    } catch (BrowserTaskFailedException $e) {
                        return "Error: {$e->getMessage()}";
                    } catch (\Throwable $e) {
                        Log::error('BrowserUseCloudTool error', ['error' => $e->getMessage(), 'team_id' => $toolModel->team_id]);

                        return 'Error: Browser task encountered an unexpected error. Please try again.';
                    }

                    // Capture screenshots as artifacts when available.
                    $screenshots = $result['screenshots'] ?? [];
                    if (! empty($screenshots) && $toolModel->team_id && app()->bound('ai.current_experiment_id')) {
                        try {
                            app(CaptureScreenshotArtifactsAction::class)->execute(
                                screenshots: $screenshots,
                                teamId: $toolModel->team_id,
                                experimentId: app('ai.current_experiment_id'),
                                agentId: app()->bound('ai.current_agent_id') ? app('ai.current_agent_id') : null,
                                stepIndex: 1,
                            );
                        } catch (\Throwable $e) {
                            Log::warning('ToolTranslator: screenshot artifact capture failed', [
                                'error' => $e->getMessage(),
                                'team_id' => $toolModel->team_id,
                            ]);
                        }
                    }

                    // Audit every browser-use Cloud task in production.
                    if (app()->environment('production') && $toolModel->team_id) {
                        $ocsf = OcsfMapper::classify('browser.task_executed');
                        AuditEntry::create([
                            'team_id' => $toolModel->team_id,
                            'event' => 'browser.task_executed',
                            'ocsf_class_uid' => $ocsf['class_uid'],
                            'ocsf_severity_id' => $ocsf['severity_id'],
                            'properties' => [
                                'tool_id' => $toolModel->id,
                                'kind' => 'browser_use_cloud',
                                'task_length' => strlen($task),
                                'start_url' => $start_url,
                                'max_steps' => $effectiveMaxSteps,
                                'status' => $result['status'] ?? 'unknown',
                                'duration_ms' => $result['duration_ms'] ?? 0,
                                'steps_taken' => $result['steps_taken'] ?? 0,
                            ],
                        ]);
                    }

                    $output = $result['output'];

                    if (mb_strlen($output) > 50000) {
                        $output = mb_substr($output, 0, 50000)."\n... [output truncated]";
                    }

                    return $output ?: '(Task completed with no text output)';
                }),
        ];
    }

    private function buildBrowserRelayTools(Tool $tool): array
    {
        $toolDescription = 'Control the user\'s local browser via their connected relay agent and BrowserMCP extension. '
            .'Available actions: browser_navigate(url), browser_snapshot (read DOM/page state), browser_screenshot, '
            .'browser_click(element,ref), browser_type(element,ref,text), browser_select_option(element,ref,values[]), '
            .'browser_press_key(key), browser_hover(element,ref), browser_drag, browser_go_back, browser_go_forward, '
            .'browser_wait(time?), browser_get_console_logs. '
            .'Always call browser_snapshot first to see the current page and get element refs for interactions.';

        if (! app()->bound('browser_relay.dispatcher')) {
            return [
                PrismTool::as('browser_relay_execute')
                    ->for($toolDescription)
                    ->withStringParameter('action', 'BrowserMCP tool name (e.g. browser_navigate, browser_snapshot, browser_click)')
                    ->withStringParameter('params_json', 'Tool parameters as a JSON object string (e.g. {"url":"https://example.com"}). Pass empty string for tools with no parameters.', required: false)
                    ->using(fn () => 'Error: Browser relay is not available in this environment. Please configure a relay agent.'),
            ];
        }

        $teamId = $tool->team_id;
        $dispatcher = app('browser_relay.dispatcher');

        return [
            PrismTool::as('browser_relay_execute')
                ->for($toolDescription)
                ->withStringParameter('action', 'BrowserMCP tool name (e.g. browser_navigate, browser_snapshot, browser_click, browser_type, browser_screenshot)')
                ->withStringParameter('params_json', 'Tool parameters as a JSON object string (e.g. {"url":"https://example.com"} for browser_navigate, {"element":"Submit button","ref":"button#submit","text":"hello"} for browser_type). Pass empty string for tools with no parameters.', required: false)
                ->using(function (string $action, ?string $params_json = null) use ($teamId, $dispatcher): string {
                    $params = [];

                    if ($params_json && $params_json !== '') {
                        $decoded = json_decode($params_json, true);
                        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                            $params = $decoded;
                        }
                    }

                    try {
                        $result = $dispatcher($teamId, $action, $params);
                    } catch (\RuntimeException $e) {
                        return 'Error: '.$e->getMessage();
                    } catch (\Throwable $e) {
                        Log::error('BrowserRelayTool error', ['action' => $action, 'error' => $e->getMessage(), 'team_id' => $teamId]);

                        return 'Error: Browser relay encountered an unexpected error. Is the relay agent running?';
                    }

                    if (empty($result)) {
                        return '(no output)';
                    }

                    // BrowserMCP returns a content array — extract text items
                    $output = '';
                    foreach ((array) $result as $item) {
                        if (is_array($item)) {
                            if (($item['type'] ?? '') === 'text' || isset($item['text'])) {
                                $output .= $item['text'] ?? '';
                            }
                        } elseif (is_string($item)) {
                            $output .= $item;
                        }
                    }

                    if ($output === '') {
                        $output = json_encode($result);
                    }

                    // Truncate to avoid context overflow
                    if (mb_strlen($output) > 50000) {
                        $output = mb_substr($output, 0, 50000)."\n... [output truncated]";
                    }

                    return $output;
                }),
        ];
    }

    private function buildSshTools(Tool $tool, array $overrides, ?Agent $agent = null, ?string $task = null): array
    {
        $config = $tool->transport_config;
        $host = $config['host'] ?? null;
        $port = (int) ($config['port'] ?? 22);
        $username = $config['username'] ?? 'root';
        $credentialId = $config['credential_id'] ?? null;
        $allowedCommands = $config['allowed_commands'] ?? [];
        $timeout = (int) ($tool->settings['timeout'] ?? 30);

        if (! $host || ! $credentialId) {
            return [];
        }

        $allowedDesc = empty($allowedCommands)
            ? 'all commands allowed by policy'
            : 'allowed: '.implode(', ', $allowedCommands);

        $teamId = $tool->team_id;
        $sshExecutor = $this->sshExecutor ?? app(SshExecutor::class);

        return [
            PrismTool::as('ssh_execute')
                ->for("Execute a command on {$username}@{$host}:{$port} via SSH. {$allowedDesc}")
                ->withStringParameter('command', 'The command to execute on the remote server')
                ->using(function (string $command) use ($teamId, $host, $port, $username, $credentialId, $allowedCommands, $timeout, $sshExecutor, $agent, $tool, $task): string {
                    // Per-tool-call governance (reviewer-lockout + OnToolCall guardrails).
                    if (($denied = $this->governanceDenial($agent, 'ssh_execute', ['command' => $command], $tool, task: $task)) !== null) {
                        return $denied;
                    }

                    // Enforce allowed-commands whitelist at tool level
                    if (! empty($allowedCommands)) {
                        $binary = basename(explode(' ', trim($command))[0]);
                        if (! in_array($binary, $allowedCommands, true)) {
                            return "Error: Command '{$binary}' is not in the SSH tool allowlist.";
                        }

                        // Also validate the full command string for dangerous shell patterns —
                        // the binary check alone does not prevent shell injection in arguments.
                        $policy = app(CommandSecurityPolicy::class);
                        $validation = $policy->validate(
                            $command,
                            workingDirectory: null,
                            toolAllowedCommands: $allowedCommands,
                            toolAllowedPaths: [],
                        );
                        if (! $validation->allowed) {
                            return "Error: {$validation->reason}";
                        }
                    }

                    try {
                        $result = $sshExecutor->execute(
                            teamId: $teamId,
                            host: $host,
                            port: $port,
                            username: $username,
                            credentialId: $credentialId,
                            command: $command,
                            timeout: $timeout,
                        );

                        $prefix = $result->successful() ? '' : "Command failed (exit {$result->exitCode}):\n";

                        return $prefix.$result->output;
                    } catch (\Throwable $e) {
                        Log::error('SshExecutor error', ['error' => $e->getMessage()]);

                        return 'SSH error: '.$e->getMessage();
                    }
                }),
        ];
    }

    /**
     * Run the per-tool-call governor for a mutating built-in tool. Returns a
     * ready-to-return Error string when the call is blocked, or null to proceed.
     * A no-op when no agent context is available, or governance is disabled and
     * the agent has no tool judge — so the legacy tool path is unchanged.
     *
     * @param  array<string, mixed>  $args
     */
    private function governanceDenial(?Agent $agent, string $toolName, array $args, ?Tool $tool = null, ?SandboxedWorkspace $workspace = null, ?string $task = null): ?string
    {
        if ($agent === null) {
            return null;
        }

        // Recorded on an approval request so the approved call replays through this
        // tool row, in this execution's workspace.
        $replayContext = [
            'tool_id' => $tool?->id,
            'execution_id' => $workspace?->executionId(),
            'sidecar_session_id' => $workspace?->sidecarSessionId(),
        ];

        $reason = app(ToolCallGovernor::class)->assert($agent, $toolName, $args, $replayContext, $task);

        return $reason === null ? null : "Error: blocked by governance — {$reason}";
    }

    private function isPathAllowed(string $path, array $allowedPaths): bool
    {
        $resolvedPath = realpath($path) ?: $path;

        foreach ($allowedPaths as $allowed) {
            $resolvedAllowed = realpath($allowed) ?: $allowed;
            $allowedWithSlash = rtrim($resolvedAllowed, '/').'/';
            if ($resolvedPath === $resolvedAllowed || str_starts_with($resolvedPath.'/', $allowedWithSlash)) {
                return true;
            }
        }

        return false;
    }

    private function buildComputerUseTools(Tool $tool): array
    {
        // Base: always disabled — computer use requires a sandboxed container with X11 display.
        // Cloud overrides this by registering 'computer_use.executor' in the service container.
        if (app()->bound('computer_use.executor')) {
            return app('computer_use.executor')($tool);
        }

        return [
            PrismTool::as('computer_screenshot')
                ->for('Capture a screenshot of the current screen (computer use — not available in this environment)')
                ->using(fn () => json_encode([
                    'error' => 'Computer use requires a Pro plan with sandbox enabled. Please upgrade to access desktop automation.',
                ])),
        ];
    }

    /**
     * Resolve BYOK LLM credentials for the browser sidecar.
     * Prefers anthropic, falls back to openai.
     *
     * @return array{api_key: string, provider: string}|null
     */
    private function resolveBrowserByok(string $teamId): ?array
    {
        foreach (['anthropic', 'openai'] as $provider) {
            $credential = TeamProviderCredential::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->where('provider', $provider)
                ->where('is_active', true)
                ->first();

            if ($credential && ! empty($credential->credentials['api_key'])) {
                $defaultModel = match ($provider) {
                    'anthropic' => LlmDefaults::platformModel('anthropic'),
                    'openai' => 'gpt-4o',
                    default => 'gpt-4o',
                };

                return [
                    'api_key' => $credential->credentials['api_key'],
                    'provider' => $provider,
                    'model' => $defaultModel,
                ];
            }
        }

        return null;
    }

    /**
     * Resolve a proxy URL from the tool's transport_config.proxy_credential_id,
     * or fall back to a raw transport_config.proxy_url string.
     */
    private function resolveProxyUrl(Tool $tool): ?string
    {
        $config = $tool->transport_config ?? [];

        // Credential-based proxy (preferred).
        $credentialId = $config['proxy_credential_id'] ?? null;
        if ($credentialId && $tool->team_id) {
            $credential = Credential::withoutGlobalScopes()
                ->where('id', $credentialId)
                ->where('team_id', $tool->team_id)
                ->first();

            if ($credential) {
                $data = $credential->secret_data ?? [];
                $protocol = $data['protocol'] ?? 'socks5';
                $host = $data['host'] ?? '';
                $port = $data['port'] ?? 1080;
                $username = $data['username'] ?? null;
                $password = $data['password'] ?? null;

                if ($host) {
                    $auth = ($username && $password) ? "{$username}:{$password}@" : '';

                    return "{$protocol}://{$auth}{$host}:{$port}";
                }
            }
        }

        // Fallback: raw proxy_url in transport_config (for manual/legacy config).
        return $config['proxy_url'] ?? null;
    }

    /**
     * `run_tool_program` — OpenAI Agents API "programmatic tool calling" borrow.
     *
     * One call runs a batch of the agent's OTHER resolved tools on the host,
     * in order, through their own governed closures, then optionally hands
     * every result to a Python script in the --network none sandbox as
     * tool_results.json. Only the script's stdout (or the truncated raw
     * results) returns to the model, so large tool output never rides the
     * context window. Sibling tools are late-bound via ToolProgramContext
     * because the final tool list does not exist while this one is built.
     *
     * @return array<PrismToolObject>
     */
    private function buildToolProgramTools(?SandboxedWorkspace $workspace, ?ToolProgramContext $context, ?Agent $agent): array
    {
        if (! app(TeamFeatures::class)->enabled('programmatic_tool_calling', $agent?->team_id)) {
            return [];
        }

        $maxCalls = max(1, (int) config('agent.programmatic_tool_calling.max_calls', 25));
        $maxTotalCalls = max($maxCalls, (int) config('agent.programmatic_tool_calling.max_total_calls', 50));
        $defaultMaxOutput = max(500, (int) config('agent.programmatic_tool_calling.max_output_chars', 8000));

        return [
            PrismTool::as(ToolProgramContext::PROGRAM_TOOL_NAME)
                ->for(
                    'Run a batch of your other tools in ONE call and, optionally, post-process every result in Python before anything comes back to you. '
                    .'Use it when you need several lookups whose raw output you would only filter, join, count, dedupe or rank anyway. '
                    .'Do NOT use it for a single call, for actions that need approval, or when each result needs your judgement before the next call. '
                    .'Calls run in order on the host (not in parallel) and go through the same permission checks as a direct call. '
                    .'`post_process` runs python3 with no network and is only available when you also have the execute_code tool; read tool_results.json from the current directory '
                    .'({"calls":[{"index","tool","arguments","ok","output"|"error"}]}) and print only what you need. '
                    .'Without `post_process` you get the raw results, each truncated to fit `max_output_chars`. '
                    .'There is a per-execution budget of '.$maxTotalCalls.' sub-calls across all run_tool_program calls.',
                )
                ->withStringParameter(
                    'calls',
                    'JSON array of {"tool": "<tool name>", "arguments": {<named arguments>}}. 1..'.$maxCalls.' items, run in order.',
                )
                ->withStringParameter(
                    'post_process',
                    'Optional Python 3 source. Read tool_results.json, print the answer to stdout.',
                    required: false,
                )
                ->withNumberParameter(
                    'max_output_chars',
                    'Lower the cap on characters returned to you (default and maximum '.$defaultMaxOutput.').',
                    required: false,
                )
                // Exceptions thrown BEFORE the body runs (e.g. a non-numeric
                // max_output_chars fails the ?float type) reach Prism's error
                // handler, whose default message echoes every received
                // parameter uncapped. Own that message and cap it.
                ->failed(function (\Throwable $e, array $params) use ($defaultMaxOutput): string {
                    $cap = $this->resolveToolProgramCap($params['max_output_chars'] ?? null, $defaultMaxOutput);

                    return $this->toolProgramFailure('run_tool_program rejected the call: '.class_basename($e).'. Check parameter types.', $cap);
                })
                ->using(function (string $calls, ?string $post_process = null, ?float $max_output_chars = null) use ($workspace, $context, $agent, $maxCalls, $maxTotalCalls, $defaultMaxOutput): string {
                    // The model may only LOWER the configured cap, never raise it.
                    $maxOutput = $this->resolveToolProgramCap($max_output_chars, $defaultMaxOutput);

                    try {
                        return $this->runToolProgram($calls, $post_process, $maxOutput, $workspace, $context, $agent, $maxCalls, $maxTotalCalls);
                    } catch (\Throwable $e) {
                        // e.g. the sandbox timing out: Laravel's timeout message
                        // contains the full command, i.e. the model's own code,
                        // which can carry data from tool results. Log records
                        // become Sentry breadcrumbs, so log shape, not content.
                        Log::warning('ToolTranslator: run_tool_program failed', [
                            'agent_id' => $agent?->id,
                            'exception' => $e::class,
                            'message_length' => mb_strlen($e->getMessage()),
                        ]);

                        return $this->toolProgramFailure('run_tool_program failed: '.class_basename($e).'.', $maxOutput);
                    }
                }),
        ];
    }

    /**
     * Body of run_tool_program. Every return goes through the output ceiling.
     */
    private function runToolProgram(
        string $calls,
        ?string $post_process,
        int $maxOutput,
        ?SandboxedWorkspace $workspace,
        ?ToolProgramContext $context,
        ?Agent $agent,
        int $maxCalls,
        int $maxTotalCalls,
    ): string {
        $wantsPostProcess = $post_process !== null && trim($post_process) !== '';

        if ($context === null || ! $context->isBound()) {
            return $this->toolProgramFailure('run_tool_program has no bound tools in this execution.', $maxOutput);
        }

        // post_process is arbitrary Python. It must not grant code
        // execution to an agent that was never given execute_code.
        if ($wantsPostProcess && $context->find('execute_code') === null) {
            return $this->toolProgramFailure('post_process requires the execute_code tool to be attached to this agent. Retry without post_process.', $maxOutput);
        }

        $parsed = $this->parseToolProgramCalls($calls, $maxCalls);
        if (is_string($parsed)) {
            return $this->toolProgramFailure($parsed, $maxOutput);
        }

        if (! $context->reserveCalls(count($parsed), $maxTotalCalls)) {
            return $this->toolProgramFailure("Per-execution budget of {$maxTotalCalls} sub-calls reached ({$context->callsUsed()} used). Call tools directly instead.", $maxOutput);
        }

        $results = [];
        foreach ($parsed as $index => $call) {
            $results[] = $this->runToolProgramCall($context, $index, $call['tool'], $call['arguments']);
        }

        Log::info('ToolTranslator: run_tool_program batch executed', [
            'agent_id' => $agent?->id,
            'calls' => count($results),
            'tools' => array_column($results, 'tool'),
            'failed' => count(array_filter($results, fn (array $r) => ! $r['ok'])),
            'post_process' => $wantsPostProcess,
            'calls_used_in_execution' => $context->callsUsed(),
        ]);

        if (! $wantsPostProcess) {
            return $this->renderToolProgramResults($results, $maxOutput);
        }

        return $this->postProcessToolProgram($results, (string) $post_process, $maxOutput, $workspace, $agent);
    }

    /**
     * Effective cap: the model may only lower the configured value (floor 200).
     * Anything non-numeric or non-finite (NAN, INF, "abc") means "use the default".
     */
    private function resolveToolProgramCap(mixed $requested, int $default): int
    {
        if (! is_int($requested) && ! is_float($requested) && ! (is_string($requested) && is_numeric($requested))) {
            return $default;
        }

        $value = (float) $requested;
        if (! is_finite($value) || $value >= $default) {
            return $default;
        }

        return max(200, (int) $value);
    }

    private function toolProgramFailure(string $message, int $maxOutput): string
    {
        $json = json_encode(['ok' => false, 'error' => $message], self::TOOL_PROGRAM_JSON_FLAGS) ?: '{"ok":false}';

        return $this->fitToolProgramOutput($json, $maxOutput);
    }

    /**
     * @return array<int, array{tool: string, arguments: array<string, mixed>}>|string Error message on failure.
     */
    private function parseToolProgramCalls(string $calls, int $maxCalls): array|string
    {
        $raw = trim($calls);
        // Local agents wrap JSON in markdown fences; strip a single outer fence.
        $raw = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $raw) ?? $raw;

        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || $decoded === [] || array_keys($decoded) !== range(0, count($decoded) - 1)) {
            return 'calls must be a non-empty JSON array of {"tool","arguments"} objects.';
        }
        if (count($decoded) > $maxCalls) {
            return 'calls has '.count($decoded)." items; the maximum is {$maxCalls}.";
        }

        $out = [];
        foreach ($decoded as $i => $item) {
            $tool = is_array($item) ? ($item['tool'] ?? null) : null;
            if (! is_string($tool) || trim($tool) === '') {
                return "calls[{$i}].tool must be a non-empty string.";
            }
            $arguments = $item['arguments'] ?? [];
            // Must be a JSON object: the keys become named parameters of the
            // sibling closure, and a list would spread as positional args.
            $hasIntKey = is_array($arguments) && array_filter(array_keys($arguments), 'is_int') !== [];
            if (! is_array($arguments) || $hasIntKey) {
                return "calls[{$i}].arguments must be an object with named keys.";
            }
            $out[] = ['tool' => trim($tool), 'arguments' => $arguments];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{index: int, tool: string, arguments: array<string, mixed>, ok: bool, output?: string, error?: string, available?: array<int, string>}
     */
    private function runToolProgramCall(ToolProgramContext $context, int $index, string $name, array $arguments): array
    {
        // The name is model-supplied and echoed back; a 10k-char name would eat
        // the whole output budget. Lookup uses the full name, display does not.
        $displayName = mb_strlen($name) > 100 ? mb_substr($name, 0, 100).'…' : $name;
        $base = ['index' => $index, 'tool' => $displayName, 'arguments' => $arguments];

        $sibling = $context->find($name);
        if ($sibling === null) {
            return $base + ['ok' => false, 'error' => "Unknown tool '{$displayName}'.", 'available' => array_slice($context->names(), 0, 50)];
        }

        try {
            // Prism handle() takes named arguments; string keys spread as such.
            $value = $sibling->handle(...$arguments);
        } catch (\Throwable $e) {
            return $base + ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 20_000)];
        }

        if ($value instanceof ToolError) {
            return $base + ['ok' => false, 'error' => mb_substr($value->message, 0, 20_000)];
        }

        $output = $value instanceof ToolOutput ? $value->result : (string) $value;

        return $base + ['ok' => true, 'output' => mb_substr($output, 0, 200_000)];
    }

    /**
     * @param  array<int, array<string, mixed>>  $results
     */
    private function renderToolProgramResults(array $results, int $maxOutput): string
    {
        $flags = self::TOOL_PROGRAM_JSON_FLAGS;
        $marker = self::TOOL_PROGRAM_TRUNCATION_MARKER;
        $available = null;

        $rendered = [];
        foreach ($results as $r) {
            unset($r['arguments']);

            // The tool list is the same for every unknown-tool call; send it once.
            if (array_key_exists('available', $r)) {
                $available ??= $r['available'];
                unset($r['available']);
            }

            $rendered[] = $r;
        }

        // Error text is model-visible too (a failing MCP/HTTP tool can return a
        // huge body), so `output` and `error` share one budget. The budget is
        // what is left of the cap after the JSON envelope, so the final string
        // fits instead of overshooting by the per-call key overhead.
        $render = function (?int $perBody) use ($rendered, $available, $marker, $flags): string {
            $calls = array_map(function (array $r) use ($perBody, $marker): array {
                foreach (['output', 'error'] as $field) {
                    if (! isset($r[$field])) {
                        continue;
                    }
                    if ($perBody === 0) {
                        $r[$field] = '';
                    } elseif ($perBody !== null && mb_strlen($r[$field]) > $perBody) {
                        $r[$field] = mb_substr($r[$field], 0, $perBody).$marker;
                    }
                }

                return $r;
            }, $rendered);

            $payload = ['ok' => true, 'calls' => $calls];
            if ($available !== null) {
                $payload['available_tools'] = $available;
            }

            return json_encode($payload, $flags) ?: '{"ok":false,"error":"results could not be encoded"}';
        };

        $json = $render(null);
        if (mb_strlen($json) <= $maxOutput) {
            return $json;
        }

        $bodies = count(array_filter($rendered, fn (array $r) => isset($r['output']) || isset($r['error'])));
        if ($bodies > 0) {
            $overhead = mb_strlen($render(0)) + $bodies * mb_strlen($marker);
            $perBody = intdiv(max(0, $maxOutput - $overhead), $bodies);

            // JSON escaping can grow a body (quotes, control chars up to 6×), so
            // step the budget down by a quarter and retry instead of halving,
            // which would throw away most of the usable space.
            for ($attempt = 0; $attempt < 16 && $perBody >= 20; $attempt++) {
                $json = $render($perBody);
                if (mb_strlen($json) <= $maxOutput) {
                    return $json;
                }
                $perBody = intdiv($perBody * 3, 4);
            }
        }

        // Even empty bodies do not fit: keep only status per call.
        $compact = json_encode([
            'ok' => true,
            'note' => 'bodies omitted; use post_process',
            'calls' => array_map(fn (array $r): array => ['index' => $r['index'], 'tool' => $r['tool'], 'ok' => $r['ok']], $rendered),
        ], $flags) ?: '{"ok":false,"error":"results could not be encoded"}';

        return $this->fitToolProgramOutput($compact, $maxOutput);
    }

    /**
     * Hard ceiling for every model-visible run_tool_program string: the result
     * is at most $maxOutput characters INCLUDING the truncation marker.
     */
    private function fitToolProgramOutput(string $text, int $maxOutput): string
    {
        if (mb_strlen($text) <= $maxOutput) {
            return $text;
        }

        $marker = self::TOOL_PROGRAM_TRUNCATION_MARKER;

        return mb_substr($text, 0, max(0, $maxOutput - mb_strlen($marker))).$marker;
    }

    /**
     * @param  array<int, array<string, mixed>>  $results
     */
    private function postProcessToolProgram(array $results, string $code, int $maxOutput, ?SandboxedWorkspace $workspace, ?Agent $agent): string
    {
        $owned = $workspace === null;
        $ws = $workspace ?? new SandboxedWorkspace(
            Str::uuid()->toString(),
            $agent->id ?? 'tool_program',
            $agent->team_id ?? 'platform',
        );

        try {
            // resolve() guards traversal; the name is a literal.
            file_put_contents(
                $ws->resolve('tool_results.json'),
                json_encode(['calls' => $results], self::TOOL_PROGRAM_JSON_FLAGS) ?: '{"calls":[]}',
            );

            $run = app(ExecuteCodeHandler::class)->execute($code, 60, $ws);
        } finally {
            if ($owned) {
                $ws->teardown();
            }
        }

        if (! $run['successful']) {
            $stderr = (string) $run['stderr'];
            $stdout = (string) $run['stdout'];

            // Budget the ENCODED string: a Python traceback is full of quotes
            // and newlines, so cutting before json_encode undercounts.
            $build = fn (int $chars): string => json_encode([
                'ok' => false,
                'error' => 'post_process failed',
                'exit_code' => $run['exit_code'],
                'stderr' => mb_substr($stderr, 0, $chars),
                'stdout' => mb_substr($stdout, 0, $chars),
            ], self::TOOL_PROGRAM_JSON_FLAGS) ?: '{"ok":false,"error":"post_process failed"}';

            for ($chars = min(2_000, $maxOutput); $chars > 0; $chars = $chars > 8 ? intdiv($chars * 3, 4) : 0) {
                $json = $build($chars);
                if (mb_strlen($json) <= $maxOutput) {
                    return $json;
                }
            }

            return $this->fitToolProgramOutput($build(0), $maxOutput);
        }

        // Scrub invalid UTF-8 so a short stdout is still a valid string for the provider.
        return $this->fitToolProgramOutput(mb_scrub((string) $run['stdout'], 'UTF-8'), $maxOutput);
    }

    private function buildExecuteCodeTools(Tool $tool, ?SandboxedWorkspace $workspace = null): array
    {
        $timeout = $tool->settings['timeout'] ?? 30;

        return [
            PrismTool::as('execute_code')
                ->for('Execute Python code in a sandboxed environment. No network access. Returns stdout, stderr, exit_code.')
                ->withStringParameter('code', 'Python code to execute', required: true)
                ->withNumberParameter('timeout_seconds', 'Execution timeout in seconds (max 120, default 30)', required: false)
                ->using(function (string $code, ?float $timeout_seconds = null) use ($workspace, $timeout): string {
                    // A zero or negative timeout would disable the process timeout entirely.
                    $effectiveTimeout = $timeout_seconds !== null && is_finite($timeout_seconds)
                        ? (int) max(1, min(120, $timeout_seconds))
                        : max(1, (int) $timeout);

                    try {
                        $result = app(ExecuteCodeHandler::class)->execute($code, $effectiveTimeout, $workspace);
                    } catch (ProcessTimedOutException $e) {
                        // The exception message embeds the whole docker command line, which
                        // contains the model's own code. Report only what happened.
                        try {
                            $partialStdout = mb_substr($e->result->output(), 0, 10_000);
                        } catch (\Throwable) {
                            $partialStdout = '';
                        }

                        $result = [
                            'stdout' => $partialStdout,
                            'stderr' => "Execution timed out after {$effectiveTimeout} seconds.",
                            'exit_code' => null,
                            'successful' => false,
                        ];
                    } catch (\Throwable $e) {
                        Log::warning('ToolTranslator: execute_code failed', [
                            'exception' => $e::class,
                            'message_length' => mb_strlen($e->getMessage()),
                        ]);

                        $result = [
                            'stdout' => '',
                            'stderr' => 'execute_code failed: '.class_basename($e).'.',
                            'exit_code' => null,
                            'successful' => false,
                        ];
                    }

                    return json_encode([
                        'stdout' => $result['stdout'],
                        'stderr' => $result['stderr'],
                        'exit_code' => $result['exit_code'],
                        'successful' => $result['successful'],
                    ], JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"stdout":"","stderr":"execute_code output could not be encoded.","exit_code":null,"successful":false}';
                }),
        ];
    }
}
