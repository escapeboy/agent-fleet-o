{{-- Standalone on purpose: the shared layouts load analytics scripts that would receive the secret URL. --}}
@php
    $run = $report['run'];
    // The report already limits each text; Str::limit counts wide characters twice.
    $renderLimit = \App\Domain\Crew\Actions\BuildCrewRunReportAction::MAX_OUTPUT_CHARS * 2 + 100;
    $render = fn (string $text) => \App\Domain\Experiment\Services\ArtifactContentResolver::renderAsHtml($text, $renderLimit);
    $percent = fn ($score) => number_format($score * 100).'%';
    $seconds = fn ($ms) => number_format($ms / 1000, 1).'s';
    $date = fn (string $time) => \Illuminate\Support\Carbon::parse($time)->format('M j, Y H:i T');
    $runStatus = \App\Domain\Crew\Enums\CrewExecutionStatus::tryFrom((string) $run['status']);
    $processType = \App\Domain\Crew\Enums\CrewProcessType::tryFrom((string) $run['process_type']);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $run['crew_name'] }} — {{ config('app.name') }}</title>
    @vite(['resources/css/app.css'])
</head>
<body class="bg-gray-50 text-gray-900 antialiased">
    <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 sm:py-12 lg:px-8">
        <div class="max-w-3xl break-words">
            <header class="mb-8">
                <div class="text-xs uppercase tracking-wider text-gray-500">Crew run report</div>
                <h1 class="mt-1 text-2xl font-bold sm:text-3xl">{{ $run['crew_name'] }}</h1>
                <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-gray-600">
                    <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium">{{ $runStatus?->label() ?? $run['status'] }}</span>
                    @if($processType)
                        <span>{{ $processType->label() }}</span>
                    @endif
                    @if($run['quality_score'] !== null)
                        <span>QA: {{ $percent($run['quality_score']) }}</span>
                    @endif
                    @if($run['started_at'])
                        <span>Started {{ $date($run['started_at']) }}</span>
                    @endif
                    @if($run['completed_at'])
                        <span>Ended {{ $date($run['completed_at']) }}</span>
                    @endif
                    @if($run['duration_ms'] !== null)
                        <span>{{ $seconds($run['duration_ms']) }}</span>
                    @endif
                </div>
                @if($run['quality_dimensions'] !== [])
                    <div class="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-500">
                        @foreach($run['quality_dimensions'] as $name => $score)
                            <span>{{ ucfirst($name) }}: {{ $percent($score) }}</span>
                        @endforeach
                    </div>
                @endif
            </header>

            @unless($run['is_final'])
                <div class="mb-6 rounded-lg bg-yellow-50 p-3 text-sm text-yellow-800">
                    This run is not finished. Its results may still change.
                </div>
            @endunless

            <section class="mb-8">
                <h2 class="mb-2 text-sm font-semibold uppercase tracking-wider text-gray-500">Goal</h2>
                <p class="whitespace-pre-line text-gray-700">{{ $run['goal'] }}</p>
            </section>

            @if($report['cost'])
                <section class="mb-8">
                    <h2 class="mb-2 text-sm font-semibold uppercase tracking-wider text-gray-500">Cost</h2>
                    <p class="text-sm text-gray-700">
                        {{ number_format($report['cost']['total_credits']) }} credits in total:
                        {{ number_format($report['cost']['task_credits']) }} on tasks,
                        {{ number_format($report['cost']['coordination_and_qa_credits']) }} on coordination and QA.
                    </p>
                </section>
            @endif

            <section class="mb-8">
                <h2 class="mb-3 text-sm font-semibold uppercase tracking-wider text-gray-500">Tasks ({{ count($report['tasks']) }})</h2>
                <div class="space-y-4">
                    @forelse($report['tasks'] as $task)
                        @php $taskStatus = \App\Domain\Crew\Enums\CrewTaskStatus::tryFrom((string) $task['status']); @endphp
                        <article class="rounded-xl border border-gray-200 bg-white p-4 sm:p-6">
                            <h3 class="font-medium">{{ $task['title'] }}</h3>
                            <div class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-500">
                                <span>{{ $taskStatus?->label() ?? $task['status'] }}</span>
                                @if($task['agent_name'])
                                    <span>{{ $task['agent_name'] }}</span>
                                @endif
                                <span>Attempt {{ $task['attempt_number'] }} of {{ $task['max_attempts'] }}</span>
                                @if($task['qa_score'] !== null)
                                    <span>QA: {{ $percent($task['qa_score']) }}</span>
                                @endif
                                @if($task['duration_ms'] !== null)
                                    <span>{{ $seconds($task['duration_ms']) }}</span>
                                @endif
                                @isset($task['cost_credits'])
                                    <span>{{ number_format($task['cost_credits']) }} credits</span>
                                @endisset
                            </div>

                            @if($task['output'] !== null)
                                <div class="prose-output mt-3 overflow-x-auto rounded-lg bg-gray-50 p-3 text-sm text-gray-700">{!! $render($task['output']) !!}</div>
                            @endif

                            @if($task['criterion_scores'] !== [])
                                <div class="mt-3 flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-600">
                                    @foreach($task['criterion_scores'] as $name => $score)
                                        <span>{{ $name }}: {{ $score }}</span>
                                    @endforeach
                                </div>
                            @endif

                            @if($task['qa_feedback'] !== null)
                                <h4 class="mt-3 text-xs font-semibold uppercase tracking-wider text-gray-500">QA feedback</h4>
                                <p class="mt-1 whitespace-pre-line text-sm text-gray-700">{{ $task['qa_feedback'] }}</p>
                            @endif

                            @foreach(['issues' => 'Issues', 'unverified' => 'Unverified checks'] as $key => $label)
                                @if($task[$key])
                                    <h4 class="mt-3 text-xs font-semibold uppercase tracking-wider text-gray-500">{{ $label }}</h4>
                                    <ul class="mt-1 list-disc pl-5 text-sm text-gray-700">
                                        @foreach($task[$key] as $item)
                                            <li>{{ $item }}</li>
                                        @endforeach
                                    </ul>
                                @endif
                            @endforeach
                        </article>
                    @empty
                        <p class="text-sm text-gray-400">No tasks.</p>
                    @endforelse
                </div>
            </section>

            @if($report['final_output'] !== null)
                <section>
                    <h2 class="mb-3 text-sm font-semibold uppercase tracking-wider text-gray-500">Final result</h2>
                    <div class="prose-output overflow-x-auto rounded-xl border border-gray-200 bg-white p-4 text-sm text-gray-700 sm:p-6">{!! $render($report['final_output']) !!}</div>
                </section>
            @endif

            <footer class="mt-10 text-xs text-gray-400">
                Powered by <span class="font-medium">{{ config('app.name') }}</span>
            </footer>
        </div>
    </div>
</body>
</html>
