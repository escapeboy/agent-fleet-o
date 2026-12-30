<?php

declare(strict_types=1);

namespace App\Domain\Crew\Support;

/**
 * Renders the report array of BuildCrewRunReportAction as Markdown. It runs no
 * queries, so both formats carry the same redacted data.
 */
final class CrewRunReportMarkdown
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function render(array $report): string
    {
        $blocks = [
            ...$this->summary($report),
            ...$this->cost($report['cost']),
            ...$this->tasks($report['tasks']),
            '## Final result',
            $report['final_output'] === null
                ? ($report['run']['is_final'] ? 'No final result was recorded.' : 'No final result yet.')
                : $this->fence($report['final_output']['text']),
            ...$this->approvals($report['approvals']),
        ];

        if ($report['notes'] !== []) {
            $blocks[] = '## Notes';
            $blocks[] = $this->bullets($report['notes']);
        }

        return implode("\n\n", $blocks)."\n";
    }

    /**
     * @param  array<string, mixed>  $report
     * @return list<string>
     */
    private function summary(array $report): array
    {
        $run = $report['run'];
        $status = $this->words($run['status']);

        $blocks = ['# Crew run report: '.$this->inline($run['crew_name'] ?? 'Unknown crew'), '## Summary'];

        if (! $run['is_final']) {
            $blocks[] = "**This run is not finished (status: {$status}).** The report shows what exists so far.";
        }

        $blocks[] = $this->fields([
            'Run' => $run['id'],
            'Crew ID' => $run['crew_id'],
            'Status' => $status,
            'Process' => $run['process_type'],
            'Trust mode' => $run['trust_mode'],
            'Quality score' => $this->percent($run['quality_score']),
            'Coordinator iterations' => $run['coordinator_iterations'],
            'Started' => $run['started_at'],
            'Completed' => $run['completed_at'],
            'Duration' => $this->duration($run['duration_ms']),
            'Generated' => $report['generated_at'],
        ]);

        if (is_array($run['quality_dimensions'])) {
            $blocks[] = '**Quality dimensions**';
            $blocks[] = $this->fields($run['quality_dimensions']);
        }

        return [
            ...$blocks,
            ...$this->text('Goal', $run['goal']),
            ...$this->text('Error', $run['error_message']),
        ];
    }

    /**
     * @param  array<string, mixed>  $cost
     * @return list<string>
     */
    private function cost(array $cost): array
    {
        return ['## Cost', $this->fields([
            'Total credits' => $cost['total_credits'],
            'Task credits' => $cost['task_credits'],
            'Coordination and QA credits' => $cost['coordination_and_qa_credits'],
            'Credit cap per run' => $cost['max_credits_per_run'] ?? 'none',
        ])];
    }

    /**
     * @param  list<array<string, mixed>>  $tasks
     * @return list<string>
     */
    private function tasks(array $tasks): array
    {
        $blocks = ['## Tasks'];

        if ($tasks === []) {
            $blocks[] = 'No tasks were recorded.';
        }

        foreach ($tasks as $index => $task) {
            $blocks[] = '### '.($index + 1).'. '.$this->inline($task['title']);
            $blocks[] = $this->fields([
                'Status' => $this->words($task['status']),
                'Agent' => ($task['agent_name'] ?? 'Unassigned').($task['external'] ? ' (external)' : ''),
                'Attempt' => $task['attempt_number'].' of '.$task['max_attempts'],
                'QA score' => $this->percent($task['qa_score']) ?? 'No QA result',
                'Credits' => $task['cost_credits'],
                'Duration' => $this->duration($task['duration_ms']),
                'Created' => $task['created_at'],
                'Started' => $task['started_at'],
                'Completed' => $task['completed_at'],
            ]);
            $blocks = [
                ...$blocks,
                ...$this->text('Description', $task['description']),
                ...$this->text('QA feedback', $task['qa_feedback']),
                ...$this->items('Issues', $task['issues']),
                ...$this->items('Unverified checks', $task['unverified']),
            ];

            if (is_array($task['criterion_scores'])) {
                $blocks[] = '**Criterion scores**';
                $blocks[] = $this->fields($task['criterion_scores']);
            } else {
                $blocks = [...$blocks, ...$this->text('Criterion scores', $task['criterion_scores'])];
            }

            $blocks = [...$blocks, ...$this->text('Error', $task['error_message'])];

            if (is_array($task['workdir_changes'])) {
                $changes = $task['workdir_changes'];
                $blocks = [
                    ...$blocks,
                    ...$this->items('Files changed', array_map(
                        static fn (array $file): string => $file['path'].' ('.$file['source'].')',
                        $changes['changed_files'],
                    )),
                    ...$this->items('New commits', $changes['new_commits']),
                ];

                if ($changes['truncated']) {
                    $blocks[] = '(list truncated)';
                }
            }

            $blocks[] = '**Output**';
            $blocks[] = $task['output'] === null ? 'No output recorded.' : $this->fence($task['output']);
        }

        return $blocks;
    }

    /**
     * @param  list<array<string, mixed>>  $approvals
     * @return list<string>
     */
    private function approvals(array $approvals): array
    {
        $blocks = ['## Approvals'];

        if ($approvals === []) {
            $blocks[] = 'No approvals to show.';
        }

        foreach ($approvals as $approval) {
            $blocks[] = '### '.$this->inline($approval['type'] ?? 'Approval');
            $blocks[] = $this->fields([
                'ID' => $approval['id'],
                'Status' => $this->words($approval['status']).($approval['automatic'] ? ' (automatic)' : ''),
                'Mode' => $this->words($approval['mode']),
                'Required approvals' => $approval['required_approvals'],
                'Requested' => $approval['created_at'],
                'Reviewer' => $approval['reviewer_name'],
                'Reviewed' => $approval['reviewed_at'],
                'Auto-approved' => $approval['auto_approved_at'],
            ]);
            $blocks = [
                ...$blocks,
                ...$this->text('Rejection reason', $approval['rejection_reason']),
                ...$this->text('Reviewer notes', $approval['reviewer_notes']),
            ];

            foreach ($approval['votes'] as $vote) {
                $blocks[] = '**Vote:** '.$this->inline($vote['user_name'] ?? 'Unknown user')
                    .', '.$this->inline($vote['decision']).', '.$this->inline($vote['created_at']);
                $blocks = [...$blocks, ...$this->text('Vote notes', $vote['notes'])];
            }
        }

        return $blocks;
    }

    /**
     * @param  array<string, mixed>  $fields  Empty values are left out.
     */
    private function fields(array $fields): string
    {
        $lines = [];
        foreach ($fields as $label => $value) {
            if ($value !== null && $value !== '') {
                $lines[] = '- '.$this->inline((string) $label).': '.$this->inline($value);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private function text(string $label, ?string $value): array
    {
        return $value === null ? [] : ["**{$label}**", $this->fence($value)];
    }

    /**
     * @param  list<string>  $items
     * @return list<string>
     */
    private function items(string $label, array $items): array
    {
        return $items === [] ? [] : ["**{$label}**", $this->bullets($items)];
    }

    /**
     * @param  list<string>  $items
     */
    private function bullets(array $items): string
    {
        return implode("\n", array_map(fn (string $item): string => '- '.$this->inline($item), $items));
    }

    /**
     * A code fence longer than any backtick run inside the text.
     */
    private function fence(string $text): string
    {
        preg_match_all('/`+/', $text, $runs);
        $fence = str_repeat('`', max([2, ...array_map(strlen(...), $runs[0])]) + 1);

        return $fence."\n".str_replace(["\r\n", "\r"], "\n", $text)."\n".$fence;
    }

    /**
     * One line with Markdown and HTML control characters escaped.
     */
    private function inline(mixed $value): string
    {
        $text = trim((string) preg_replace('/[\s\x{0085}\x{2028}\x{2029}]+/u', ' ', mb_scrub((string) $value)));
        $text = (string) preg_replace('/[\\\\`*_\[\]|#~!]/', '\\\\$0', $text);
        // A leading list marker would start a nested list.
        $text = (string) preg_replace(['/^[-+](?=\s|$)/', '/^(\d+)([.)])(?=\s|$)/'], ['\\\\$0', '$1\\\\$2'], $text);

        return str_replace(
            ['&', '<', '>', '\[REDACTED\]', 'REDACTION\_FAILED'],
            ['&amp;', '&lt;', '&gt;', '[REDACTED]', 'REDACTION_FAILED'],
            $text,
        );
    }

    private function words(?string $value): string
    {
        return $value === null ? '' : ucfirst(str_replace('_', ' ', $value));
    }

    private function percent(int|float|null $score): ?string
    {
        return $score === null ? null : number_format($score * 100).'%';
    }

    private function duration(?int $milliseconds): ?string
    {
        return $milliseconds === null ? null : number_format($milliseconds / 1000, 1).'s';
    }
}
