<?php

namespace App\Domain\Tool\Services;

use App\Domain\Tool\Exceptions\ResultAsAnswerException;
use Illuminate\Support\Facades\Log;
use Prism\Prism\Tool as PrismToolObject;
use Prism\Prism\ValueObjects\ToolOutput;
use ReflectionProperty;
use Throwable;

/**
 * Stops a tool loop while it is still running. One instance holds the state of
 * one gateway call.
 *
 * Trips when the same call (tool and arguments) returns the same result, or one
 * tool keeps failing with the same error. After that no wrapped tool runs; each
 * returns a notice telling the model to stop.
 *
 * The guard never throws out of the provider loop on a trip: BudgetEnforcement
 * settles a thrown call at 0 credits, UsageTracking writes no AiRun for it, and
 * FallbackAiGateway and ToolRecoveryOrchestrator would retry the task. The
 * caller reads tripped() after the call returns and fails the run with its real
 * cost.
 */
final class ToolLoopGuard
{
    /** @var array<string, array{result: string, count: int}> */
    private array $calls = [];

    /** @var array<string, array{error: string, count: int}> */
    private array $errors = [];

    /** @var array{kind: string, tool: string, repeats: int, reason: string}|null */
    private ?array $trip = null;

    /**
     * A threshold of 0 or less disables that rule.
     */
    public function __construct(
        private readonly int $repeatThreshold,
        private readonly int $errorThreshold,
    ) {}

    /**
     * Guarded tools are clones; the input objects are never mutated.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $tools
     * @return array<TKey, mixed>
     */
    public function wrap(array $tools): array
    {
        foreach ($tools as $key => $tool) {
            if ($tool instanceof PrismToolObject) {
                $tools[$key] = $this->wrapOne($tool);
            }
        }

        return $tools;
    }

    /** @return array{kind: string, tool: string, repeats: int, reason: string}|null */
    public function tripped(): ?array
    {
        return $this->trip;
    }

    private function wrapOne(PrismToolObject $tool): PrismToolObject
    {
        $original = (new ReflectionProperty(PrismToolObject::class, 'fn'))->getValue($tool);
        $name = $tool->name();

        $guarded = clone $tool;
        $guarded->using(function (...$args) use ($original, $name) {
            if ($this->trip !== null) {
                return $this->notice();
            }

            try {
                $value = $original(...$args);
            } catch (ResultAsAnswerException $e) {
                throw $e;
            } catch (Throwable $e) {
                $error = $e::class.': '.$e->getMessage();
                $this->record($name, $args, $error, $error);

                if ($this->trip !== null) {
                    return $this->notice();
                }

                throw $e;
            }

            $result = $value instanceof ToolOutput ? $value->result : $value;

            if (is_string($result)) {
                $this->record($name, $args, $result, str_starts_with($result, 'Error') ? $result : null);
            }

            return $this->trip !== null ? $this->notice() : $value;
        });

        return $guarded;
    }

    /**
     * @param  array<array-key, mixed>  $args
     */
    private function record(string $tool, array $args, string $result, ?string $error): void
    {
        if ($error === null) {
            unset($this->errors[$tool]);
        } else {
            $errorHash = hash('sha256', $error);
            $previous = $this->errors[$tool] ?? null;
            $count = $previous !== null && $previous['error'] === $errorHash ? $previous['count'] + 1 : 1;
            $this->errors[$tool] = ['error' => $errorHash, 'count' => $count];

            if ($this->errorThreshold > 0 && $count >= $this->errorThreshold) {
                $this->trip('repeated_error', $tool, $count, sprintf(
                    "Tool '%s' failed %d times in a row with the same error: %s",
                    $tool,
                    $count,
                    ToolErrorGuard::capMessage($error, 300),
                ));

                return;
            }
        }

        $key = $tool.':'.hash('sha256', (string) json_encode(
            $this->sortKeys($args),
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        ));
        $resultHash = hash('sha256', $result);
        $previous = $this->calls[$key] ?? null;
        $count = $previous !== null && $previous['result'] === $resultHash ? $previous['count'] + 1 : 1;
        $this->calls[$key] = ['result' => $resultHash, 'count' => $count];

        if ($this->repeatThreshold > 0 && $count >= $this->repeatThreshold) {
            $this->trip('repeated_call', $tool, $count, sprintf(
                "Tool '%s' was called %d times with the same arguments and returned the same result",
                $tool,
                $count,
            ));
        }
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function sortKeys(array $value): array
    {
        ksort($value);

        return array_map(fn (mixed $item): mixed => is_array($item) ? $this->sortKeys($item) : $item, $value);
    }

    private function trip(string $kind, string $tool, int $repeats, string $reason): void
    {
        $this->trip = ['kind' => $kind, 'tool' => $tool, 'repeats' => $repeats, 'reason' => $reason];

        Log::warning('Tool loop stopped', $this->trip);
    }

    private function notice(): string
    {
        return sprintf(
            'The run was stopped: %s. Call no more tools. Answer in one short sentence.',
            $this->trip['reason'] ?? 'tool loop detected',
        );
    }
}
