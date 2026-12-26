<div>
    @can('edit-content')
        @if($selectedCount > 0)
            <div class="mb-4 rounded-xl border border-gray-200 bg-white p-4">
                <div class="flex flex-wrap items-center gap-3">
                    <span class="text-sm font-medium text-gray-900">{{ $selectedCount }} selected</span>
                    @if($bulkDecision === null)
                        <button wire:click="openBulkConfirm('approve')" wire:loading.attr="disabled"
                            class="rounded-lg bg-green-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-green-700 disabled:cursor-not-allowed disabled:opacity-50">
                            Approve
                        </button>
                        <button wire:click="openBulkConfirm('reject')" wire:loading.attr="disabled"
                            class="rounded-lg border border-red-300 px-3 py-1.5 text-sm font-medium text-red-700 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-50">
                            Reject
                        </button>
                        <button wire:click="clearSelection" wire:loading.attr="disabled"
                            class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50">
                            Clear
                        </button>
                    @endif
                </div>

                @if($bulkDecision !== null)
                    {{-- The button that opened this panel is gone, so move keyboard focus here. --}}
                    <div class="mt-3 border-t border-gray-100 pt-3" wire:key="bulk-confirm" x-data x-init="$el.focus()"
                        tabindex="-1" role="group" aria-labelledby="bulk-confirm-question">
                        <p id="bulk-confirm-question" class="text-sm font-medium text-gray-900">
                            {{ $bulkDecision === 'approve' ? 'Approve' : 'Reject' }} {{ $selectedCount }} selected {{ \Illuminate\Support\Str::plural('item', $selectedCount) }}?
                        </p>
                        @if($passkeySkipCount > 0)
                            <p class="mt-1 text-xs text-amber-700">
                                <i class="fa-solid fa-fingerprint mr-1"></i>
                                {{ $passkeySkipCount }} {{ $passkeySkipCount === 1 ? 'needs' : 'need' }} a passkey and will be skipped. Approve individually.
                            </p>
                        @endif
                        @if($bulkDecision === 'reject')
                            <div class="mt-2">
                                <x-form-textarea wire:model="bulkRejectionReason" rows="2" aria-label="Reason for rejection" placeholder="Reason for rejection, applied to all (optional)" />
                            </div>
                        @endif
                        <div class="mt-3 flex flex-wrap items-center gap-2">
                            <button wire:click="{{ $bulkDecision === 'approve' ? 'bulkApprove' : 'bulkReject' }}" wire:loading.attr="disabled"
                                class="rounded-lg px-3 py-1.5 text-sm font-medium text-white disabled:cursor-not-allowed disabled:opacity-50 {{ $bulkDecision === 'approve' ? 'bg-green-600 hover:bg-green-700' : 'bg-red-600 hover:bg-red-700' }}">
                                Confirm
                            </button>
                            <button wire:click="cancelBulkDecision" wire:loading.attr="disabled"
                                class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50">
                                Cancel
                            </button>
                            <span wire:loading wire:target="bulkApprove, bulkReject" role="status" class="text-sm text-gray-600">Processing…</span>
                        </div>
                    </div>
                @endif
            </div>
        @endif
    @endcan

    {{-- The live region stays in the page: one inserted together with its text is often not announced. --}}
    <div role="status">
    @if($bulkResults !== null)
        <div class="mb-4 rounded-xl border border-gray-200 bg-white p-4 text-sm">
            <p class="font-medium text-gray-900">
                @if($bulkResults['counts']['approved'] > 0)
                    <span class="mr-3 text-green-700">{{ $bulkResults['counts']['approved'] }} approved</span>
                @endif
                @if($bulkResults['counts']['rejected'] > 0)
                    <span class="mr-3 text-green-700">{{ $bulkResults['counts']['rejected'] }} rejected</span>
                @endif
                @if($bulkResults['counts']['voted'] > 0)
                    <span class="mr-3 text-indigo-700">{{ $bulkResults['counts']['voted'] }} waiting for votes</span>
                @endif
                @if($bulkResults['counts']['skipped'] > 0)
                    <span class="mr-3 text-amber-700">{{ $bulkResults['counts']['skipped'] }} skipped</span>
                @endif
                @if($bulkResults['counts']['failed'] > 0)
                    <span class="mr-3 text-red-700">{{ $bulkResults['counts']['failed'] }} failed</span>
                @endif
            </p>
            @if($bulkResults['capped'])
                <p class="mt-1 text-xs text-amber-700">Only the first 50 selected items were processed.</p>
            @endif
            @if($bulkResults['lines'] !== [])
                <ul class="mt-2 space-y-1 break-words text-xs text-gray-600">
                    @foreach($bulkResults['lines'] as $line)
                        <li><span class="font-medium text-gray-700">{{ $line['label'] }}</span>: {{ $line['message'] }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif
    </div>
</div>
