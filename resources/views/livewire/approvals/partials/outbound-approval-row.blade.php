@php
    $outbound = $approval->outboundProposal;
    $channel = $outbound?->channel?->value ?? 'unknown';
    $isPending = $approval->status === \App\Domain\Approval\Enums\ApprovalStatus::Pending;
    $statusColor = match (true) {
        $approval->status === \App\Domain\Approval\Enums\ApprovalStatus::Pending => 'amber',
        $approval->status === \App\Domain\Approval\Enums\ApprovalStatus::Approved => 'emerald',
        $approval->status === \App\Domain\Approval\Enums\ApprovalStatus::Rejected => 'red',
        $approval->status === \App\Domain\Approval\Enums\ApprovalStatus::Expired => 'gray',
        default => 'gray',
    };
    $contentPreview = is_array($outbound?->content) ? ($outbound->content['subject'] ?? $outbound->content['body'] ?? json_encode($outbound->content)) : '—';
    $targetPreview = is_array($outbound?->target) ? ($outbound->target['email'] ?? $outbound->target['phone'] ?? $outbound->target['handle'] ?? json_encode($outbound->target)) : '—';
@endphp
<div class="rounded-xl border border-gray-200 bg-white">
    <div class="flex items-center gap-3 px-4 py-3">
        @can('edit-content')
            @if($isPending && ! $approval->isClarification() && ! $approval->isHumanTask())
                <div class="shrink-0 [&>label]:relative [&>label]:-m-3 [&>label]:p-3">
                    <x-form-checkbox wire:model.live="selectedApprovalIds" value="{{ $approval->id }}" wire:key="bulk-select-{{ $approval->id }}"
                        aria-label="Select outbound action: {{ \Illuminate\Support\Str::limit((string) $contentPreview, 80) }}" />
                </div>
            @endif
        @endcan
        <i class="fa-solid fa-paper-plane text-xs text-gray-400"></i>

        <span class="inline-flex shrink-0 items-center gap-1 rounded-full bg-{{ $statusColor }}-50 px-2 py-0.5 text-xs font-medium text-{{ $statusColor }}-700 ring-1 ring-inset ring-{{ $statusColor }}-600/20">
            <i class="fa-solid fa-envelope"></i>
            {{ ucfirst($approval->status->value) }}
        </span>

        <span class="inline-flex items-center rounded-md bg-sky-100 px-2 py-0.5 text-xs font-medium text-sky-800">
            outbound · {{ $channel }}
        </span>

        <div class="flex-1 min-w-0">
            <p class="truncate text-sm font-medium text-gray-900">
                {{ \Illuminate\Support\Str::limit((string) $contentPreview, 80) }}
            </p>
            <p class="truncate text-xs text-gray-500">
                <i class="fa-solid fa-arrow-right text-[10px] text-gray-400"></i>
                {{ \Illuminate\Support\Str::limit((string) $targetPreview, 60) }}
            </p>
        </div>

        <span class="shrink-0 font-mono text-[10px] text-gray-400">
            {{ $approval->created_at?->diffForHumans() ?? '—' }}
        </span>
    </div>

    @if($isPending)
        <div class="flex gap-2 border-t border-gray-100 px-4 py-2">
            <button wire:click="approve('{{ $approval->id }}')" wire:loading.attr="disabled"
                class="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50">
                <i class="fa-solid fa-check mr-1"></i>
                Approve & Send
            </button>
            <button wire:click="openRejectModal('{{ $approval->id }}')" wire:loading.attr="disabled"
                class="rounded-lg border border-red-300 bg-red-50 px-3 py-1.5 text-sm font-medium text-red-700 hover:bg-red-100 disabled:cursor-not-allowed disabled:opacity-50">
                <i class="fa-solid fa-xmark mr-1"></i>
                Reject
            </button>
        </div>
    @endif

    @can('edit-content')
        @if(in_array($approval->id, $reopenableIds, true))
            <div class="flex gap-2 border-t border-gray-100 px-4 py-2">
                <button wire:click="askAgain('{{ $approval->id }}')" wire:loading.attr="disabled"
                    class="rounded-lg border border-blue-300 bg-blue-50 px-3 py-1.5 text-sm font-medium text-blue-700 hover:bg-blue-100 disabled:cursor-not-allowed disabled:opacity-50">
                    <i class="fa-solid fa-rotate-right mr-1"></i>
                    Ask again
                </button>
            </div>
        @endif
    @endcan

    {{-- Inline reject confirmation for this outbound action --}}
    @if($rejectingId === $approval->id)
        <div class="border-t border-gray-100 px-4 pb-4 pt-3">
            <div class="rounded-lg border border-red-200 bg-red-50 p-4">
                <p class="text-sm font-medium text-red-800">Reject this outbound action?</p>
                <x-form-textarea wire:model="rejectionReason" rows="2" placeholder="Reason for rejection (optional)" autofocus
                    class="mt-2 border-red-300 focus:border-red-500 focus:ring-red-500" />
                <div class="mt-3 flex gap-2">
                    <button wire:click="confirmReject" wire:loading.attr="disabled" class="rounded-lg bg-red-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-50">
                        Confirm Reject
                    </button>
                    <button wire:click="cancelReject" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-50">
                        Cancel
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
