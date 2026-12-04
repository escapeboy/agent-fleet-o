<?php

namespace App\Domain\Tool\Services;

use App\Domain\Agent\Models\Agent;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Audit\Services\OcsfMapper;
use App\Domain\Tool\Models\Tool;
use App\Infrastructure\AI\Guardrails\DTOs\ScannerHit;
use App\Infrastructure\AI\Guardrails\ScannerRegistry;
use Illuminate\Support\Facades\Log;
use Prism\Prism\Tool as PrismToolObject;
use ReflectionProperty;
use Throwable;

/**
 * Scans tool-call arguments for secrets and personal data before the tool runs.
 *
 * The model can copy an API key or a card number from the conversation into a
 * tool call, which then leaves the platform (MCP server, HTTP endpoint). This
 * guard wraps every Prism tool built from a Tool row and inspects the arguments.
 *
 * Team mode (teams.settings.tool_input_scan_mode):
 *   annotate (default) — the call runs, the hit is recorded
 *   block              — the tool does not run, the model gets a notice
 *   off                — no scan
 *
 * Fail-open: a scanner error never breaks the tool call. Exceptions thrown by the
 * wrapped tool propagate unchanged. The matched value is never logged or audited.
 */
final class ToolInputGuard
{
    public const MODE_ANNOTATE = 'annotate';

    public const MODE_BLOCK = 'block';

    public const MODE_OFF = 'off';

    public const AUDIT_EVENT = 'tool_input.sensitive_data_detected';

    public function __construct(private readonly ScannerRegistry $scanners) {}

    /**
     * @param  array<int, PrismToolObject>  $prismTools
     * @return array<int, PrismToolObject>
     */
    public function wrap(array $prismTools, Agent $agent, Tool $tool): array
    {
        $mode = $this->modeFor($agent);

        if ($mode === self::MODE_OFF) {
            return $prismTools;
        }

        return array_map(fn (PrismToolObject $prismTool): PrismToolObject => $this->wrapOne($prismTool, $agent, $tool, $mode), $prismTools);
    }

    public function modeFor(Agent $agent): string
    {
        if (! (bool) config('ai_safety.tool_input_scan.enabled', false)) {
            return self::MODE_OFF;
        }

        $settings = (array) ($agent->team?->getAttribute('settings') ?? []);
        $mode = $settings['tool_input_scan_mode'] ?? self::MODE_ANNOTATE;

        return in_array($mode, [self::MODE_ANNOTATE, self::MODE_BLOCK, self::MODE_OFF], true) ? $mode : self::MODE_ANNOTATE;
    }

    private function wrapOne(PrismToolObject $prismTool, Agent $agent, Tool $tool, string $mode): PrismToolObject
    {
        $original = (new ReflectionProperty(PrismToolObject::class, 'fn'))->getValue($prismTool);
        $name = $prismTool->name();
        $paramNames = array_map('strval', array_keys($prismTool->parameters()));

        $guarded = clone $prismTool;
        $guarded->using(function (...$args) use ($original, $name, $paramNames, $agent, $tool, $mode) {
            $found = $this->scanArguments(self::namedArguments($args, $paramNames));

            if ($found !== null) {
                [$argument, $hit] = $found;
                $this->record($hit, $argument, $name, $agent, $tool, $mode);

                if ($mode === self::MODE_BLOCK) {
                    return sprintf(
                        '[FleetQ security notice] The call to tool "%s" was blocked before it ran because argument "%s" appears to contain sensitive data (scanner: %s). Do not retry with the same value; tell the user the call was blocked.',
                        $name,
                        $argument,
                        $hit->scannerId,
                    );
                }
            }

            return $original(...$args);
        });

        return $guarded;
    }

    /**
     * @param  array<int|string, mixed>  $args
     * @param  list<string>  $paramNames
     * @return array<string, mixed>
     */
    private static function namedArguments(array $args, array $paramNames): array
    {
        $named = [];
        foreach ($args as $key => $value) {
            if (is_string($key)) {
                $named[$key] = $value;
            } elseif (isset($paramNames[$key])) {
                $named[$paramNames[$key]] = $value;
            } else {
                $named['#'.$key] = $value;
            }
        }

        return $named;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{0: string, 1: ScannerHit}|null
     */
    private function scanArguments(array $arguments): ?array
    {
        $scanners = null;

        foreach ($arguments as $argument => $value) {
            if ($value === null) {
                continue;
            }

            $text = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

            if (! is_string($text) || $text === '') {
                continue;
            }

            if ($scanners === null) {
                $keys = array_values(array_map('strval', (array) config('ai_safety.tool_input_scan.scanners', [])));
                $scanners = $this->scanners->only($keys, (array) config('ai_safety.tool_input_scan.scanner_options', []));
            }

            foreach ($this->windows($text) as $window) {
                foreach ($scanners as $scanner) {
                    try {
                        $hit = $scanner->scan($window, 'output');
                    } catch (Throwable $e) {
                        Log::warning('ToolInputGuard: scanner failed', [
                            'scanner' => $scanner->id(),
                            'exception' => $e::class,
                        ]);

                        continue;
                    }

                    if ($hit !== null) {
                        return [(string) $argument, $hit];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Long values are scanned in overlapping windows of max_scan_chars so a single
     * regex pass stays bounded and a value cut by a window edge is still seen whole.
     *
     * @return list<string>
     */
    private function windows(string $text): array
    {
        $size = max(1000, (int) config('ai_safety.tool_input_scan.max_scan_chars', 200000));
        $length = mb_strlen($text);

        if ($length <= $size) {
            return [$text];
        }

        $overlap = 500;
        $windows = [];
        for ($offset = 0; $offset < $length; $offset += $size - $overlap) {
            $windows[] = mb_substr($text, $offset, $size);
            if ($offset + $size >= $length) {
                break;
            }
        }

        return $windows;
    }

    private function record(ScannerHit $hit, string $argument, string $toolName, Agent $agent, Tool $tool, string $mode): void
    {
        Log::warning('Tool-call argument matched a sensitive-data scanner', [
            'team_id' => $agent->team_id,
            'agent_id' => $agent->id,
            'tool_id' => $tool->id,
            'tool' => $toolName,
            'scanner' => $hit->scannerId,
            'argument' => $argument,
            'mode' => $mode,
        ]);

        try {
            $ocsf = OcsfMapper::classify(self::AUDIT_EVENT);

            AuditEntry::create([
                'team_id' => $agent->team_id,
                'event' => self::AUDIT_EVENT,
                'ocsf_class_uid' => $ocsf['class_uid'],
                'ocsf_severity_id' => $ocsf['severity_id'],
                'subject_type' => Tool::class,
                'subject_id' => $tool->id,
                // No snippet: the match is the sensitive value itself.
                'properties' => [
                    'tool' => $toolName,
                    'agent_id' => $agent->id,
                    'scanner' => $hit->scannerId,
                    'severity' => $hit->severity,
                    'argument' => $argument,
                    'mode' => $mode,
                ],
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('ToolInputGuard: could not record audit entry', ['exception' => $e::class]);
        }
    }
}
