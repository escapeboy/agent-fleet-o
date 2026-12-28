<?php

namespace App\Infrastructure\AI\Services;

use App\Domain\Agent\DTOs\CommandRule;
use App\Domain\Agent\Enums\CommandRuleAction;
use App\Domain\Agent\Models\Agent;
use App\Infrastructure\AI\Gateways\ClaudeCodeSettingsBuilder;
use RuntimeException;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * The PreToolUse hook that enforces an agent's shell command rules in a Claude
 * Code run started on this host (ClaudeHooks/check-command-rules.php).
 */
class ClaudeCodeCommandRuleHook
{
    /** Longer than the script's own time limit. */
    private const TIMEOUT_SECONDS = 30;

    private const MAX_LOG_BYTES = 65536;

    /**
     * The shell wrapper exits 2 unless the script prints its fixed word: any
     * other non-zero exit code would not block the tool call.
     *
     * @param  list<CommandRule>  $rules
     * @param  list<string>  $grants
     * @return array{matcher: string, hooks: list<array{type: string, command: string, timeout: int}>}
     */
    public function preToolUseEntry(array $rules, array $grants, ?string $refusalLogPath): array
    {
        $script = dirname(__DIR__).'/ClaudeHooks/check-command-rules.php';
        if (! is_file($script)) {
            throw new RuntimeException('The command rule hook script is missing.');
        }

        $payload = base64_encode(json_encode([
            'rules' => array_map(
                fn (CommandRule $rule): array => ['words' => $rule->words, 'action' => $rule->action->value],
                $rules,
            ),
            'grants' => $grants,
        ], JSON_THROW_ON_ERROR));

        $args = [(new PhpExecutableFinder)->find(false) ?: 'php', $script, $payload];
        if ($refusalLogPath !== null) {
            $args[] = $refusalLogPath;
        }

        $command = 'out=$('.implode(' ', array_map('escapeshellarg', $args)).')'
            .' && [ "$out" = fleetq-command-allowed ] && exit 0;'
            ." echo 'FleetQ command rules refused this command.' >&2; exit 2";

        return [
            'matcher' => 'Bash|Monitor',
            'hooks' => [['type' => 'command', 'command' => $command, 'timeout' => self::TIMEOUT_SECONDS]],
        ];
    }

    /**
     * The command prefixes a person granted: `Bash(<prefix>:*)` allow rules.
     *
     * @param  array<mixed>  $agentConfig
     * @return list<string>
     */
    public function grantPrefixes(array $agentConfig): array
    {
        $allow = $agentConfig[ClaudeCodeSettingsBuilder::GRANTS_CONFIG_KEY]['allow'] ?? null;

        $prefixes = [];
        foreach (is_array($allow) ? $allow : [] as $rule) {
            if (is_string($rule) && preg_match('/^Bash\((.+):\*\)$/', $rule, $matches) === 1) {
                $prefixes[] = $matches[1];
            }
        }

        return $prefixes;
    }

    /**
     * The refused rule prefixes of a run. The agent can write to the file, so
     * only prefixes of its own Ask rules are returned.
     *
     * @return list<string>
     */
    public function readRefusals(Agent $agent, string $path): array
    {
        if (! is_file($path) || is_link($path)) {
            return [];
        }

        $askPrefixes = [];
        foreach (CommandRule::listFromConfig(is_array($agent->config) ? $agent->config : []) as $rule) {
            if ($rule->action === CommandRuleAction::Ask) {
                $askPrefixes[] = $rule->prefix();
            }
        }

        $lines = explode("\n", (string) file_get_contents($path, false, null, 0, self::MAX_LOG_BYTES));

        return array_values(array_unique(array_intersect($lines, $askPrefixes)));
    }
}
