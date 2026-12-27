<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Crew;

use App\Domain\Crew\Support\CrewRunReportMarkdown;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;

class CrewRunReportMarkdownTest extends TestCase
{
    public function test_free_text_stays_inside_its_block(): void
    {
        $output = "# Injected heading\n<script>alert(1)</script>\n```php\necho 1;\n```\n````\nend";

        $markdown = (new CrewRunReportMarkdown)->render($this->report(['output' => $output]));

        $this->assertStringContainsString("`````\n".$output."\n`````", $markdown);

        $html = Str::markdown($markdown);
        $this->assertStringNotContainsString('<h1>Injected heading', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function test_inline_values_cannot_add_headings_columns_or_html(): void
    {
        $markdown = (new CrewRunReportMarkdown)->render($this->report([
            'title' => "Title\n## Injected | a | b\r<img src=x>",
        ]));

        $this->assertStringNotContainsString("\n## Injected", $markdown);
        $this->assertStringNotContainsString('<img', $markdown);
        $this->assertStringContainsString('Title \#\# Injected \| a \| b', $markdown);
    }

    public function test_empty_sections_and_unfinished_runs_are_stated_in_words(): void
    {
        $report = $this->report();
        $report['run']['status'] = 'executing';
        $report['run']['is_final'] = false;
        $report['tasks'] = [];
        $report['final_output'] = null;

        $markdown = (new CrewRunReportMarkdown)->render($report);

        $this->assertStringContainsString('This run is not finished', $markdown);
        $this->assertStringContainsString('No tasks were recorded.', $markdown);
        $this->assertStringContainsString('No final result yet.', $markdown);
        $this->assertStringContainsString('No approvals to show.', $markdown);
    }

    /**
     * @param  array<string, mixed>  $task
     * @return array<string, mixed>
     */
    private function report(array $task = []): array
    {
        return [
            'format_version' => 1,
            'generated_at' => '2026-01-01T00:00:00+00:00',
            'run' => [
                'id' => 'run-id',
                'crew_id' => 'crew-id',
                'crew_name' => 'Crew',
                'goal' => 'Goal',
                'status' => 'completed',
                'is_final' => true,
                'process_type' => 'sequential',
                'trust_mode' => null,
                'quality_score' => null,
                'quality_dimensions' => null,
                'coordinator_iterations' => 0,
                'started_at' => null,
                'completed_at' => null,
                'duration_ms' => null,
                'error_message' => null,
            ],
            'tasks' => [array_merge([
                'id' => 'task-id',
                'title' => 'Task',
                'description' => null,
                'status' => 'validated',
                'agent_name' => null,
                'external' => false,
                'attempt_number' => 1,
                'max_attempts' => 3,
                'qa_score' => null,
                'qa_feedback' => null,
                'issues' => [],
                'unverified' => [],
                'criterion_scores' => null,
                'output' => null,
                'output_truncated' => false,
                'cost_credits' => 0,
                'duration_ms' => null,
                'created_at' => null,
                'started_at' => null,
                'completed_at' => null,
                'error_message' => null,
            ], $task)],
            'final_output' => null,
            'approvals' => [],
            'cost' => [
                'total_credits' => 0,
                'task_credits' => 0,
                'coordination_and_qa_credits' => 0,
                'max_credits_per_run' => null,
            ],
            'notes' => [],
        ];
    }
}
