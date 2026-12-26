<div>
    <div class="space-y-3">
        @forelse($unifiedActions as $row)
            <div wire:key="{{ $row->_source }}-{{ $row->item->id }}">
                @if($row->_source === 'action_proposal')
                    @include('livewire.approvals.partials.action-proposal-row', ['p' => $row->item])
                @elseif($row->_source === 'outbound_approval')
                    @include('livewire.approvals.partials.outbound-approval-row', ['approval' => $row->item])
                @endif
            </div>
        @empty
            <div class="rounded-xl border border-gray-200 bg-white p-12 text-center">
                <p class="text-sm text-gray-400">No {{ $statusTab }} actions.</p>
                <p class="mt-1 text-xs text-gray-400">Real-world actions appear here when the assistant proposes a destructive operation, or when an outbound message awaits approval.</p>
            </div>
        @endforelse
    </div>

    <div class="mt-4">
        {{ $unifiedActions->links() }}
    </div>
</div>
