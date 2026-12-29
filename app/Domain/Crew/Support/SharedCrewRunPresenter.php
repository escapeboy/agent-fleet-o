<?php

declare(strict_types=1);

namespace App\Domain\Crew\Support;

/**
 * The single place that decides what a public crew run link shows. Takes the
 * report of BuildCrewRunReportAction and copies only the listed fields, so a new
 * report field stays private until it is added here.
 */
class SharedCrewRunPresenter
{
    private const RUN_FIELDS = [
        'crew_name', 'goal', 'status', 'is_final', 'process_type', 'quality_score',
        'started_at', 'completed_at', 'duration_ms',
    ];

    private const TASK_FIELDS = [
        'title', 'status', 'agent_name', 'attempt_number', 'max_attempts', 'qa_score',
        'qa_feedback', 'issues', 'unverified', 'output', 'duration_ms',
    ];

    private const DIMENSIONS = ['coherence', 'efficiency', 'diversity', 'quality', 'overall'];

    /**
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>|null  $shareConfig
     * @return array{run: array<string, mixed>, tasks: list<array<string, mixed>>, final_output: string|null, cost: array<string, int>|null}
     */
    public function present(array $report, ?array $shareConfig): array
    {
        $showCosts = ($shareConfig['show_costs'] ?? null) === true;

        $run = $this->pick($report['run'], self::RUN_FIELDS);
        $run['quality_dimensions'] = array_filter(
            $this->pick($report['run']['quality_dimensions'] ?? [], self::DIMENSIONS),
            static fn (mixed $score): bool => is_int($score) || is_float($score),
        );

        $tasks = [];
        foreach ($report['tasks'] as $task) {
            $public = $this->pick($task, self::TASK_FIELDS);
            // Non-numeric criterion scores are free text of unknown shape.
            $public['criterion_scores'] = is_array($task['criterion_scores'] ?? null) ? $task['criterion_scores'] : [];

            if ($showCosts) {
                $public['cost_credits'] = (int) $task['cost_credits'];
            }

            $tasks[] = $public;
        }

        return [
            'run' => $run,
            'tasks' => $tasks,
            'final_output' => $report['final_output']['text'] ?? null,
            'cost' => $showCosts ? [
                'total_credits' => (int) $report['cost']['total_credits'],
                'task_credits' => (int) $report['cost']['task_credits'],
                'coordination_and_qa_credits' => (int) $report['cost']['coordination_and_qa_credits'],
            ] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function pick(array $source, array $fields): array
    {
        $picked = [];
        foreach ($fields as $field) {
            $picked[$field] = $source[$field] ?? null;
        }

        return $picked;
    }
}
