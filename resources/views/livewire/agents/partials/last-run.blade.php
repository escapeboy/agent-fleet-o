@php $run = $agent->latestExecution; @endphp
@if($run)
    <a href="{{ route('agents.show', ['agent' => $agent, 'run' => $run->id]) }}#run-{{ $run->id }}"
        aria-label="Last run of {{ $agent->name }}: {{ str_replace('_', ' ', $run->status) }}, {{ $run->created_at->diffForHumans() }}"
        class="inline-flex min-h-11 flex-wrap content-center items-center gap-1.5 hover:underline md:min-h-6">
        <x-status-badge :status="$run->status" />
        <span class="text-xs text-gray-500">{{ $run->created_at->diffForHumans() }}</span>
    </a>
@else
    <span class="text-xs text-gray-500">Never run</span>
@endif
