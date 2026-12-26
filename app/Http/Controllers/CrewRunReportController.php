<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Crew\Actions\BuildCrewRunReportAction;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Support\CrewRunReportMarkdown;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Downloads the report of one crew run. TeamScope makes another team's run a 404.
 */
class CrewRunReportController extends Controller
{
    public function __invoke(
        Request $request,
        string $execution,
        BuildCrewRunReportAction $builder,
        CrewRunReportMarkdown $markdown,
    ): Response {
        $format = $request->validate(['format' => ['nullable', 'in:md,json']])['format'] ?? 'md';

        $run = CrewExecution::query()->findOrFail($execution);
        $report = $builder->execute($run);

        $body = $format === 'json'
            ? (string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)
            : $markdown->render($report);

        // The report's crew name is already redacted.
        $name = Str::slug((string) $report['run']['crew_name']) ?: 'crew';
        $filename = $name.'-'.substr($execution, 0, 8).'.'.$format;

        return response($body, 200, [
            'Content-Type' => $format === 'json' ? 'application/json' : 'text/markdown; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
