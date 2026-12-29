<?php

/**
 * Command builders for the host bridge (host-bridge.php).
 *
 * This file only declares functions: no output, no routing, no framework
 * dependency. It runs on the host with plain PHP 8.
 */

/**
 * Model to pass to Claude Code with --model, or null to keep the CLI default.
 *
 * For the generic 'local' provider, LocalAgentGateway::resolveAgentKey allows
 * the agent key to be sent as the model, so 'claude-code' is not a model name.
 */
function claude_code_model(?string $model): ?string
{
    $model = trim($model ?? '');

    return in_array($model, ['', 'auto', 'claude-code'], true) ? null : $model;
}

function build_command(string $agentKey, string $binaryPath, bool $streaming = false, ?string $purpose = null, ?string $model = null): ?string
{
    $bin = escapeshellarg($binaryPath);

    // Close inherited file descriptors (3-20) before exec.
    // PHP's proc_open passes 0/1/2 via $descriptors but leaves other FDs
    // open (including the bridge's listening socket on port 8065).
    // Without this, the child process inherits the socket and keeps it
    // alive even after the bridge tries to shut it down.
    $closeInherited = 'for fd in $(seq 3 20); do eval "exec ${fd}<&-" 2>/dev/null; done;';

    // Unset CLAUDECODE env var to prevent "nested session" detection.
    // The bridge may have been started from within a Claude Code session,
    // and the child process would inherit CLAUDECODE=1, causing Claude Code
    // to refuse to start.
    $cleanEnv = 'unset CLAUDECODE;';

    $preamble = $closeInherited.' '.$cleanEnv.' ';

    $isAssistant = $purpose === 'platform_assistant';

    // Codex assistant: connect to our FleetQ MCP server.
    // -c is a GLOBAL codex flag and must come before the 'exec' subcommand.
    // Uses TOML dotted-key syntax (not JSON) — codex parses -c values as TOML.
    // Run via docker compose exec so the MCP server has access to the DB
    // (the app container resolves 'postgres', the host machine does not).
    if ($isAssistant) {
        $projectDir = realpath(__DIR__.'/..');
        $mcpArgs = '["compose","--project-directory","'.$projectDir.'","exec","-T","app","php","artisan","mcp:start","agent-fleet"]';
        $codexConfigFlag = ' -c '.escapeshellarg('mcp_servers.agent-fleet.command="docker"')
            .' -c '.escapeshellarg('mcp_servers.agent-fleet.args='.$mcpArgs);
    } else {
        $codexConfigFlag = '';
    }

    $codexModelFlag = $model ? ' --model '.escapeshellarg($model) : '';

    $ccModel = claude_code_model($model);
    $ccModelFlag = $ccModel !== null ? ' --model '.escapeshellarg($ccModel) : '';

    // Use stream-json when streaming for real-time output, json otherwise.
    // stream-json emits NDJSON events (assistant, content_block_delta, result)
    // that the bridge forwards and the gateway extracts text from.
    // Requires --include-partial-messages for incremental text deltas.
    // Since Claude Code 2.1+, --output-format=stream-json also requires --verbose.
    $ccOutputFormat = $streaming ? 'stream-json' : 'json';
    $ccStreamFlags = $streaming ? ' --include-partial-messages --verbose' : '';

    return match ($agentKey) {
        // -c (config override) is a global flag — must come before 'exec' subcommand
        'codex' => $preamble.$bin."{$codexConfigFlag} exec --json --full-auto{$codexModelFlag}",
        'claude-code' => $preamble.$bin." --print --output-format {$ccOutputFormat}{$ccStreamFlags} --dangerously-skip-permissions --no-session-persistence --strict-mcp-config --mcp-config '{\"mcpServers\":{}}' --max-budget-usd 2.0{$ccModelFlag}",
        default => null,
    };
}

/**
 * Build Claude Code assistant command as an array for proc_open.
 *
 * Uses --system-prompt and --tools "" for proper system/user prompt separation
 * (avoids prompt injection detection when <tool_call> format is in system prompt).
 *
 * @return array{command: array, env: array}
 */
function build_claude_code_assistant_command(string $binaryPath, string $systemPrompt, bool $streaming = false, ?string $model = null): array
{
    $args = [
        $binaryPath,
        '--print',
        '--output-format', $streaming ? 'stream-json' : 'json',
        '--system-prompt', $systemPrompt,
        '--tools', '',
        '--dangerously-skip-permissions',
        '--no-session-persistence',
        '--strict-mcp-config',
        '--mcp-config', '{"mcpServers":{}}',
        '--max-budget-usd', '2.0',
    ];

    if ($streaming) {
        $args[] = '--include-partial-messages';
        $args[] = '--verbose';
    }

    $ccModel = claude_code_model($model);

    if ($ccModel !== null) {
        $args[] = '--model';
        $args[] = $ccModel;
    }

    // Build env without CLAUDECODE
    $env = getenv();
    unset($env['CLAUDECODE']);

    return ['command' => $args, 'env' => $env];
}
