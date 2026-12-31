<div>
    {{-- Filter --}}
    <div class="mb-4">
        <x-form-select wire:model.live="statusFilter">
            <option value="">All Statuses</option>
            @foreach(\App\Domain\Project\Enums\ProjectRunStatus::cases() as $status)
                <option value="{{ $status->value }}">{{ $status->label() }}</option>
            @endforeach
        </x-form-select>
    </div>

    {{-- Table --}}
    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white">
        <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200">
            <thead class="bg-gray-50">
                <tr>
                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Run #</th>
                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Status</th>
                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Duration</th>
                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Cost</th>
                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Pipeline</th>
                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Delivery</th>
                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Started</th>
                </tr>
            </thead>
            @forelse($runs as $run)
                <tbody class="divide-y divide-gray-200" x-data="{ showOutput: false, showError: false }" wire:key="project-run-{{ $run->id }}">
                    <tr class="transition hover:bg-gray-50">
                        <td class="px-6 py-4 text-sm font-medium text-gray-900">#{{ $run->run_number }}</td>
                        <td class="px-6 py-4">
                            <x-status-badge :status="$run->status->value" />
                            @if(isset($runErrors[$run->id]))
                                <p class="mt-1 max-w-xs break-words text-xs text-red-600">{{ $runErrors[$run->id]['preview'] }}</p>
                                @if($runErrors[$run->id]['expandable'])
                                    <button type="button" @click="showError = !showError" :aria-expanded="showError" aria-controls="project-run-error-{{ $run->id }}" aria-label="Show error of run #{{ $run->run_number }}" :aria-label="(showError ? 'Hide error' : 'Show error') + ' of run #{{ $run->run_number }}'" class="inline-flex min-h-11 items-center text-xs text-primary-600 hover:underline sm:min-h-6" x-text="showError ? 'Hide error' : 'Show error'">Show error</button>
                                @endif
                            @endif
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500">{{ $run->durationForHumans() ?? '--' }}</td>
                        <td class="px-6 py-4 text-sm text-gray-500">{{ $run->spend_credits ? $run->spend_credits . ' credits' : '--' }}</td>
                        <td class="px-6 py-4 text-sm">
                            <div class="flex items-center gap-2">
                                @if($run->experiment_id)
                                    <a href="{{ route('experiments.show', $run->experiment_id) }}" class="text-primary-600 hover:underline">Pipeline</a>
                                @endif
                                @if($run->crew_execution_id)
                                    <a href="{{ route('crews.report', $run->crew_execution_id) }}" class="text-primary-600 hover:underline">Report</a>
                                @endif
                                @if($run->output_summary || $run->artifacts_count > 0)
                                    <button @click="showOutput = !showOutput" class="text-primary-600 hover:underline" x-text="showOutput ? 'Hide output' : 'View output'"></button>
                                @else
                                    @if(!$run->experiment_id && !$run->crew_execution_id)
                                        <span class="text-gray-400">--</span>
                                    @endif
                                @endif
                            </div>
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500">
                            @if($run->delivery_status)
                                <span title="{{ $run->delivery_attempted_at?->toDayDateTimeString() }}" class="inline-flex items-center whitespace-nowrap rounded-full px-2.5 py-0.5 text-xs font-medium {{ $run->delivery_status === \App\Domain\Project\Enums\ProjectRunDeliveryStatus::Delivered ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' }}">{{ $run->delivery_status->label() }}</span>
                                @if($run->delivery_error)
                                    <p class="mt-1 max-w-xs text-xs text-gray-500">{{ $run->delivery_error->label() }}</p>
                                @endif
                            @else
                                --
                            @endif
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500">{{ $run->created_at->diffForHumans() }}</td>
                    </tr>
                    @if($runErrors[$run->id]['expandable'] ?? false)
                        <tr x-show="showError" x-cloak id="project-run-error-{{ $run->id }}">
                            {{-- max-w-0 and overflow-wrap keep long text from widening the table. --}}
                            <td colspan="7" class="max-w-0 bg-gray-50 px-6 py-4">
                                <div tabindex="0" role="region" aria-label="Error of run #{{ $run->run_number }}" class="max-h-96 overflow-y-auto whitespace-pre-wrap [overflow-wrap:anywhere] rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700">{{ $runErrors[$run->id]['text'] }}</div>
                                @if($runErrors[$run->id]['truncated'])
                                    <p class="mt-1 text-xs text-gray-500">Showing the first 5,000 characters.</p>
                                @endif
                            </td>
                        </tr>
                    @endif
                    @if($run->output_summary || $run->artifacts_count > 0)
                        <tr x-show="showOutput" x-cloak>
                            <td colspan="7" class="bg-gray-50 px-6 py-4">
                                @if($run->output_summary)
                                    <div class="mb-3">
                                        <h4 class="mb-1 text-xs font-semibold uppercase tracking-wider text-gray-500">Output Summary</h4>
                                        <div class="max-h-96 overflow-y-auto rounded bg-white p-3 border border-gray-200 text-sm text-gray-700 prose-output">
                                            {!! \App\Domain\Experiment\Services\ArtifactContentResolver::renderAsHtml($run->output_summary, 3000) !!}
                                        </div>
                                    </div>
                                @endif
                                @if($run->artifacts_count > 0)
                                    <div>
                                        <livewire:experiments.artifact-list :artifact-owner="$run" wire:key="run-artifacts-{{ $run->id }}" />
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endif
                </tbody>
            @empty
                <tbody>
                    <tr>
                        <td colspan="7" class="px-6 py-12 text-center text-sm text-gray-400">
                            No runs found.
                        </td>
                    </tr>
                </tbody>
            @endforelse
        </table>
        </div>
    </div>

    <div class="mt-4">
        {{ $runs->links() }}
    </div>
</div>
