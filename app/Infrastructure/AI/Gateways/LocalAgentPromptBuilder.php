<?php

namespace App\Infrastructure\AI\Gateways;

use App\Infrastructure\AI\DTOs\AiRequestDTO;
use RuntimeException;

final class LocalAgentPromptBuilder
{
    /**
     * Default `--mcp-config` payload when the agent has no attached MCP tools.
     * Combined with `--strict-mcp-config`, this disables Claude Code's default
     * `~/.claude.json` lookup so a stray host config can't bleed into the run.
     */
    private const EMPTY_MCP_CONFIG_JSON = '{"mcpServers":{}}';

    public static function buildPrompt(AiRequestDTO $request): string
    {
        $parts = [];

        if ($request->systemPrompt) {
            $parts[] = $request->systemPrompt;
        }

        $parts[] = $request->userPrompt;

        return implode("\n\n", $parts);
    }

    /**
     * Check if the agent reads its prompt from stdin (true) or needs it as a CLI argument (false).
     */
    public static function readsFromStdin(string $agentKey): bool
    {
        return in_array($agentKey, ['codex', 'claude-code', 'gemini-cli'], true);
    }

    /**
     * @param  array<string, mixed>|null  $mcpConfig  Claude Code MCP config of shape
     *                                                ['mcpServers' => [...]]. When null/empty,
     *                                                falls back to the empty default.
     * @param  array<string, mixed>|null  $permissionSettings  Claude Code `--settings` payload
     *                                                         (see ClaudeCodeSettingsBuilder). When null,
     *                                                         read-only tools plus the MCP servers are allowed.
     * @param  bool  $persistSession  Claude Code only: keep the session on disk
     *                                (drops --no-session-persistence) so a later
     *                                run can resume it.
     * @param  string|null  $resumeSessionId  Claude Code only: resume this session
     *                                        (--resume) instead of starting a new one.
     */
    public static function buildCommand(string $agentKey, string $binaryPath, ?string $model = null, ?string $purpose = null, ?string $prompt = null, ?array $mcpConfig = null, ?array $permissionSettings = null, bool $persistSession = false, ?string $resumeSessionId = null): string
    {
        $modelFlag = $model ? ' --model '.escapeshellarg($model) : '';

        // Unset CLAUDECODE to prevent "nested session" detection when spawning Claude Code
        $preamble = 'unset CLAUDECODE; ';

        $isAssistant = $purpose === 'platform_assistant';

        // Codex assistant: enable --full-auto for MCP tool execution and
        // connect to our FleetQ MCP server (replaces advisory mode).
        // Non-assistant Codex: --full-auto, no MCP override.
        if ($isAssistant) {
            // Uses TOML dotted-key syntax (not JSON) — codex parses -c values as TOML.
            $codexMcpFlag = ' -c '.escapeshellarg('mcp_servers.agent-fleet.command="php"')
                .' -c '.escapeshellarg('mcp_servers.agent-fleet.args=["artisan","mcp:start","agent-fleet"]');
        } else {
            $codexMcpFlag = '';
        }

        $escapedPrompt = $prompt ? ' '.escapeshellarg($prompt) : '';
        $mcpConfigJson = self::encodeMcpConfig($mcpConfig);

        $claudeSessionFlag = match (true) {
            $resumeSessionId !== null && $resumeSessionId !== '' => ' --resume '.escapeshellarg($resumeSessionId),
            $persistSession => '',
            default => ' --no-session-persistence',
        };

        return match ($agentKey) {
            'codex' => $preamble."{$binaryPath} exec --json --full-auto{$codexMcpFlag}{$modelFlag}",
            'claude-code' => $preamble."{$binaryPath} --print --output-format json --permission-mode dontAsk --settings "
                .escapeshellarg(ClaudeCodeSettingsBuilder::encode($permissionSettings ?? self::defaultPermissionSettings($mcpConfig)))
                .$claudeSessionFlag.' --strict-mcp-config --mcp-config '.escapeshellarg($mcpConfigJson).$modelFlag,
            'gemini-cli' => "{$binaryPath} -p --output-format json".($model ? ' -m '.escapeshellarg($model) : ''),
            'kiro' => "{$binaryPath} chat --no-interactive{$escapedPrompt}",
            'aider' => "{$binaryPath} --yes --no-git --no-auto-commits".($model ? ' --model '.escapeshellarg($model) : '').' --message'.($prompt ? ' '.escapeshellarg($prompt) : ''),
            'amp' => "{$binaryPath} -x --stream-json{$escapedPrompt}",
            'opencode' => "{$binaryPath} run --format json".($model ? ' -m '.escapeshellarg($model) : '').$escapedPrompt,
            // -p is a boolean flag (print/headless mode); prompt is a positional argument appended at the end.
            // --force skips file-write confirmations (Cursor has no per-tool allow list like Claude Code's --settings).
            // --trust grants workspace access without interactive confirmation.
            // --approve-mcps prevents hanging on MCP approval prompts.
            // Skip --model when 'auto' (Cursor's default behavior routes to best available model).
            'cursor' => "{$binaryPath} -p --output-format stream-json --force --trust --approve-mcps"
                .($model && $model !== 'auto' ? ' --model '.escapeshellarg($model) : '')
                .$escapedPrompt,
            default => throw new RuntimeException("No command template for agent: {$agentKey}"),
        };
    }

    /**
     * Build Claude Code process arguments for assistant mode.
     *
     * When $systemPromptFile is provided, uses --system-prompt-file to avoid
     * the ARG_MAX limit when the system prompt is very large (e.g. 200+ tools).
     * When null, falls back to inline --system-prompt.
     *
     * @param  array<string, mixed>|null  $mcpConfig  Claude Code MCP config of shape
     *                                                ['mcpServers' => [...]]. When null/empty,
     *                                                falls back to the empty default.
     * @param  array<string, mixed>|null  $permissionSettings  Claude Code `--settings` payload; null
     *                                                         allows read-only tools plus the MCP servers.
     * @return array<string>
     */
    public static function buildClaudeCodeAssistantArgs(string $binaryPath, string $systemPrompt, ?string $model = null, ?string $systemPromptFile = null, ?array $mcpConfig = null, ?array $permissionSettings = null): array
    {
        $systemPromptArgs = $systemPromptFile
            ? ['--system-prompt-file', $systemPromptFile]
            : ['--system-prompt', $systemPrompt];

        $args = array_merge(
            [$binaryPath, '--print', '--output-format', 'json'],
            $systemPromptArgs,
            ['--tools', ''],
            ClaudeCodeSettingsBuilder::cliArgs($permissionSettings ?? self::defaultPermissionSettings($mcpConfig)),
            ['--no-session-persistence', '--strict-mcp-config', '--mcp-config', self::encodeMcpConfig($mcpConfig)],
        );

        if ($model) {
            $args[] = '--model';
            $args[] = $model;
        }

        return $args;
    }

    /**
     * Streaming variant — same system-prompt / --tools "" separation, but
     * with --output-format stream-json --verbose so the caller can consume
     * progressive JSONL events from stdout and emit incremental text chunks
     * to the UI instead of waiting for the final JSON payload.
     *
     * @param  array<string, mixed>|null  $mcpConfig  Claude Code MCP config of shape
     *                                                ['mcpServers' => [...]]. When null/empty,
     *                                                falls back to the empty default.
     * @param  array<string, mixed>|null  $permissionSettings  Claude Code `--settings` payload; null
     *                                                         allows read-only tools plus the MCP servers.
     * @return array<string>
     */
    public static function buildClaudeCodeAssistantStreamArgs(string $binaryPath, string $systemPrompt, ?string $model = null, ?string $systemPromptFile = null, ?array $mcpConfig = null, ?array $permissionSettings = null): array
    {
        $systemPromptArgs = $systemPromptFile
            ? ['--system-prompt-file', $systemPromptFile]
            : ['--system-prompt', $systemPrompt];

        $args = array_merge(
            [$binaryPath, '--print', '--output-format', 'stream-json', '--verbose'],
            $systemPromptArgs,
            ['--tools', ''],
            ClaudeCodeSettingsBuilder::cliArgs($permissionSettings ?? self::defaultPermissionSettings($mcpConfig)),
            ['--no-session-persistence', '--strict-mcp-config', '--mcp-config', self::encodeMcpConfig($mcpConfig)],
        );

        if ($model) {
            $args[] = '--model';
            $args[] = $model;
        }

        return $args;
    }

    /**
     * Build Claude Code process arguments for a hosted (VPS) agent run.
     *
     * The configured flags are used as-is, except that any skip-permissions
     * flag and any `--permission-mode <value>` pair are removed: the run always
     * uses dontAsk mode with the given `--settings` allow/deny list.
     *
     * @param  array<int, string>  $flags  configured execute flags (e.g. `-p --output-format stream-json --verbose`)
     * @param  array<string, mixed>  $permissionSettings  Claude Code `--settings` payload
     * @return array<string>
     */
    public static function buildClaudeCodeVpsArgs(string $binaryPath, array $flags, ?string $model, array $permissionSettings): array
    {
        $kept = [];
        $skipNext = false;
        foreach ($flags as $flag) {
            if ($skipNext) {
                $skipNext = false;

                continue;
            }
            if ($flag === '--dangerously-skip-permissions' || $flag === '--allow-dangerously-skip-permissions') {
                continue;
            }
            if ($flag === '--permission-mode') {
                $skipNext = true;

                continue;
            }
            $kept[] = $flag;
        }

        $args = array_merge([$binaryPath], $kept, ClaudeCodeSettingsBuilder::cliArgs($permissionSettings));

        if ($model) {
            $args[] = '--model';
            $args[] = $model;
        }

        return $args;
    }

    /**
     * Fallback when the caller passes no permission settings: read-only
     * built-in tools plus the MCP servers in the run's --mcp-config.
     *
     * @param  array<string, mixed>|null  $mcpConfig
     * @return array<string, mixed>
     */
    private static function defaultPermissionSettings(?array $mcpConfig): array
    {
        return ClaudeCodeSettingsBuilder::build(null, $mcpConfig, false);
    }

    /**
     * Normalize an mcpServers config (or the parent envelope) to the JSON
     * payload Claude Code expects on `--mcp-config`. Empty / null collapses
     * to the static empty config so behavior is unchanged when no tools are
     * attached to the agent.
     *
     * @param  array<string, mixed>|null  $mcpConfig
     */
    private static function encodeMcpConfig(?array $mcpConfig): string
    {
        if ($mcpConfig === null || $mcpConfig === []) {
            return self::EMPTY_MCP_CONFIG_JSON;
        }

        // Accept either the bare server map or the wrapped envelope.
        $envelope = isset($mcpConfig['mcpServers']) ? $mcpConfig : ['mcpServers' => $mcpConfig];

        if (($envelope['mcpServers'] ?? []) === []) {
            return self::EMPTY_MCP_CONFIG_JSON;
        }

        $encoded = json_encode($envelope, JSON_UNESCAPED_SLASHES);

        return $encoded === false ? self::EMPTY_MCP_CONFIG_JSON : $encoded;
    }
}
