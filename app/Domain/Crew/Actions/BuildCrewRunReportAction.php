<?php

declare(strict_types=1);

namespace App\Domain\Crew\Actions;

use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Credential\Services\SecretRedactor;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Experiment\Services\ArtifactContentResolver;
use App\Domain\Shared\Scopes\TeamScope;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Builds the downloadable report of one crew run. Every field is picked by
 * hand, and every free-text value is redacted here, whatever
 * ai_safety.redact_before_persist says.
 */
class BuildCrewRunReportAction
{
    public const FORMAT_VERSION = 1;

    public const MAX_OUTPUT_CHARS = 100_000;

    public const TRUNCATION_MARKER = "\n\n[truncated]";

    public function __construct(private readonly SecretRedactor $redactor) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(CrewExecution $execution, bool $withApprovals = true): array
    {
        // Names come from the run's own team, not from the signed-in viewer's.
        $teamId = $execution->getAttribute('team_id');
        $ofRunTeam = function ($query) use ($teamId): void {
            $column = $query->getModel()->qualifyColumn('team_id');

            $query->withoutGlobalScope(TeamScope::class)
                ->where(fn ($team) => $team->where($column, $teamId)->orWhereNull($column))
                ->withTrashed();
        };

        $execution->load([
            'crew' => $ofRunTeam,
            'taskExecutions.agent' => $ofRunTeam,
            'taskExecutions.externalAgent' => $ofRunTeam,
        ]);

        $tasks = $execution->taskExecutions
            ->map(fn (CrewTaskExecution $task): array => $this->task($task))
            ->values()
            ->all();

        $total = (int) $execution->getAttribute('total_cost_credits');
        $taskCredits = (int) array_sum(array_column($tasks, 'cost_credits'));
        $cap = $execution->getAttribute('max_credits_per_run');

        return [
            'format_version' => self::FORMAT_VERSION,
            'generated_at' => now()->toIso8601String(),
            'run' => $this->run($execution),
            'tasks' => $tasks,
            'final_output' => $this->output($execution->getAttribute('final_output')),
            'approvals' => $withApprovals ? $this->approvals($execution) : [],
            'cost' => [
                'total_credits' => $total,
                'task_credits' => $taskCredits,
                'coordination_and_qa_credits' => max(0, $total - $taskCredits),
                'max_credits_per_run' => $cap === null ? null : (int) $cap,
            ],
            'notes' => [
                $execution->getAttribute('experiment_id') === null
                    ? 'This is a standalone run, so no approvals can be linked to it.'
                    : 'Approvals belong to the linked experiment and may cover work outside this run.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function run(CrewExecution $execution): array
    {
        $status = $execution->getAttribute('status');
        $snapshot = $execution->getAttribute('config_snapshot');

        return [
            'id' => $execution->id,
            'crew_id' => $execution->getAttribute('crew_id'),
            'crew_name' => $this->text($execution->crew?->getAttribute('name')),
            'goal' => $this->text($execution->getAttribute('goal')),
            'status' => $this->enum($status),
            'is_final' => $status instanceof CrewExecutionStatus && $status->isTerminal(),
            'process_type' => $this->text(is_array($snapshot) ? ($snapshot['process_type'] ?? null) : null),
            'trust_mode' => $this->enum($execution->getAttribute('trust_mode')),
            'quality_score' => $execution->getAttribute('quality_score'),
            'quality_dimensions' => $this->qualityDimensions($execution->getAttribute('quality_dimensions')),
            'coordinator_iterations' => (int) $execution->getAttribute('coordinator_iterations'),
            'started_at' => $this->time($execution->getAttribute('started_at')),
            'completed_at' => $this->time($execution->getAttribute('completed_at')),
            'duration_ms' => $execution->getAttribute('duration_ms'),
            'error_message' => $this->text($execution->getAttribute('error_message')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function task(CrewTaskExecution $task): array
    {
        $qa = $task->getAttribute('qa_feedback');
        $qa = is_array($qa) ? $qa : [];
        $output = $this->output($task->getAttribute('output'));
        $agent = $task->agent ?? $task->externalAgent;

        return [
            'id' => $task->id,
            'title' => $this->text($task->getAttribute('title')),
            'description' => $this->text($task->getAttribute('description')),
            'status' => $this->enum($task->getAttribute('status')),
            'agent_name' => $this->text($agent?->getAttribute('name')),
            'external' => $task->isExternal(),
            'attempt_number' => $task->getAttribute('attempt_number'),
            'max_attempts' => $task->getAttribute('max_attempts'),
            'qa_score' => $task->getAttribute('qa_score'),
            'qa_feedback' => $this->text($qa['feedback'] ?? null),
            'issues' => $this->textList($qa['issues'] ?? null),
            'unverified' => $this->textList($qa['unverified'] ?? null),
            'criterion_scores' => $this->scores($qa['criterion_scores'] ?? null),
            'output' => $output['text'] ?? null,
            'output_truncated' => $output['truncated'] ?? false,
            'cost_credits' => (int) $task->getAttribute('cost_credits'),
            'duration_ms' => $task->getAttribute('duration_ms'),
            'created_at' => $this->time($task->getAttribute('created_at')),
            'started_at' => $this->time($task->getAttribute('started_at')),
            'completed_at' => $this->time($task->getAttribute('completed_at')),
            'error_message' => $this->text($task->getAttribute('error_message')),
            'workdir_changes' => $this->workdirChanges($task->getAttribute('workdir_changes')),
        ];
    }

    /**
     * @return array{changed_files: list<array{path: string, source: string}>, new_commits: list<string>, truncated: bool}|null
     */
    private function workdirChanges(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $files = [];
        foreach ((array) ($value['changed_files'] ?? []) as $file) {
            $path = is_array($file) ? ($file['path'] ?? null) : null;
            $source = is_array($file) ? ($file['source'] ?? null) : null;

            if (is_string($path) && $path !== '' && in_array($source, ['commit', 'worktree'], true)) {
                $files[] = ['path' => (string) $this->text($path), 'source' => $source];
            }
        }

        $commits = [];
        foreach ((array) ($value['new_commits'] ?? []) as $sha) {
            if (is_string($sha) && ctype_xdigit($sha)) {
                $commits[] = $sha;
            }
        }

        if ($files === [] && $commits === []) {
            return null;
        }

        return [
            'changed_files' => $files,
            'new_commits' => $commits,
            'truncated' => ! empty($value['changed_files_truncated']) || ! empty($value['new_commits_truncated']),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function approvals(CrewExecution $execution): array
    {
        $experimentId = $execution->getAttribute('experiment_id');

        if ($experimentId === null) {
            return [];
        }

        return ApprovalRequest::query()
            ->where('experiment_id', $experimentId)
            ->where('team_id', $execution->getAttribute('team_id'))
            ->with(['reviewer', 'votes.user'])
            ->orderBy('created_at')
            ->get()
            ->map(function (ApprovalRequest $approval): array {
                $context = $approval->getAttribute('context');
                $autoApprovedAt = $this->time($approval->getAttribute('auto_approved_at'));

                return [
                    'id' => $approval->id,
                    'type' => $this->text(is_array($context) ? ($context['type'] ?? null) : null),
                    'status' => $this->enum($approval->getAttribute('status')),
                    'mode' => $this->enum($approval->getAttribute('mode')),
                    'required_approvals' => $approval->getAttribute('required_approvals'),
                    'created_at' => $this->time($approval->getAttribute('created_at')),
                    'reviewed_at' => $this->time($approval->getAttribute('reviewed_at')),
                    'auto_approved_at' => $autoApprovedAt,
                    'automatic' => $autoApprovedAt !== null,
                    'reviewer_name' => $this->text($approval->reviewer?->getAttribute('name')),
                    'rejection_reason' => $this->text($approval->getAttribute('rejection_reason')),
                    'reviewer_notes' => $this->text($approval->getAttribute('reviewer_notes')),
                    'votes' => $approval->votes
                        ->sortBy('created_at')
                        ->map(fn (Model $vote): array => [
                            'user_name' => $this->text($vote->getRelationValue('user')?->getAttribute('name')),
                            'decision' => $this->text($vote->getAttribute('decision')),
                            'notes' => $this->text($vote->getAttribute('notes')),
                            'created_at' => $this->time($vote->getAttribute('created_at')),
                        ])
                        ->values()
                        ->all(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Redacts before and after encoding, see text(). Cuts last, so a cut secret
     * cannot slip through.
     *
     * @return array{text: string, truncated: bool}|null
     */
    private function output(mixed $value): ?array
    {
        if ($value === null || $value === []) {
            return null;
        }

        try {
            $text = ArtifactContentResolver::extractReadableText($this->redactor->redact($value));
            $text = $this->redactor->redactString($text)->text;
        } catch (Throwable $e) {
            report($e);
            $text = SecretRedactor::FAILED;
        }

        $truncated = mb_strlen($text) > self::MAX_OUTPUT_CHARS;

        return [
            'text' => $truncated ? mb_substr($text, 0, self::MAX_OUTPUT_CHARS).self::TRUNCATION_MARKER : $text,
            'truncated' => $truncated,
        ];
    }

    /**
     * Arrays are redacted twice. The raw values go first, because encoding escapes
     * the newlines and quotes that .env lines and nested JSON are recognised by.
     * The encoded text goes second, because some secrets are recognised only by
     * their JSON field name.
     */
    private function text(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            if (! is_string($value)) {
                $value = json_encode($this->redactor->redact($value), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            }

            return $this->redactor->redactString($value)->text;
        } catch (Throwable $e) {
            report($e);

            return SecretRedactor::FAILED;
        }
    }

    /**
     * @return list<string>
     */
    private function textList(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        // A keyed array stays whole, so its field names reach the redactor.
        $items = is_array($value) && array_is_list($value) ? $value : [$value];

        return array_values(array_filter(
            array_map(fn (mixed $item): ?string => $this->text($item), $items),
            static fn (?string $item): bool => $item !== null,
        ));
    }

    /**
     * A map of numeric scores stays a map; anything else becomes redacted text.
     *
     * @return array<string, int|float>|string|null
     */
    private function scores(mixed $value): array|string|null
    {
        if (! is_array($value) || array_filter($value, static fn (mixed $score): bool => ! is_int($score) && ! is_float($score)) !== []) {
            return $this->text($value);
        }

        $scores = [];
        foreach ($value as $name => $score) {
            $scores[(string) $this->text((string) $name)] = $score;
        }

        return $scores === [] ? null : $scores;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function qualityDimensions(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $dimensions = [];
        foreach (['coherence', 'efficiency', 'diversity', 'quality', 'overall'] as $name) {
            $dimensions[$name] = is_numeric($value[$name] ?? null) ? $value[$name] + 0 : null;
        }
        $dimensions['computed_at'] = $this->text($value['computed_at'] ?? null);

        return $dimensions;
    }

    private function enum(mixed $value): ?string
    {
        return $value instanceof BackedEnum ? (string) $value->value : null;
    }

    private function time(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->toIso8601String() : null;
    }
}
