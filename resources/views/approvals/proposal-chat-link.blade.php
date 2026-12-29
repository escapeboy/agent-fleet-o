@php
    $label = $decision === 'approve' ? 'Approve' : 'Reject';
@endphp

<x-layouts.auth :title="$label.' action'">
    <div class="w-full max-w-md rounded-lg bg-white p-6 shadow">
        <h1 class="text-lg font-semibold text-gray-900">{{ $proposal->summary }}</h1>

        <p class="mt-2 text-sm text-gray-600">
            Risk: <span class="font-medium">{{ $proposal->risk_level }}</span>
            · Type: <span class="font-medium">{{ $proposal->target_type }}</span>
        </p>

        @if (! empty($proposal->payload))
            <p class="mt-4 text-xs font-semibold text-gray-700">Proposed action</p>
            <pre class="mt-1 max-h-48 overflow-auto rounded-md bg-gray-900 p-3 text-[11px] leading-tight text-gray-100">{{ json_encode($proposal->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
        @endif

        @if ($state === 'decided')
            <p class="mt-4 rounded bg-gray-100 p-3 text-sm text-gray-700">
                This action was already decided (status: {{ $proposal->status->value }}).
            </p>
        @elseif ($state === 'expired')
            <p class="mt-4 rounded bg-gray-100 p-3 text-sm text-gray-700">
                This action proposal has expired and can no longer be decided.
            </p>
        @elseif ($state === 'done')
            <p class="mt-4 rounded bg-gray-100 p-3 text-sm text-gray-700">
                Done. This action is now {{ $proposal->status->value }}.
            </p>
        @elseif ($state === 'passkey')
            <p class="mt-4 rounded bg-gray-100 p-3 text-sm text-gray-700">
                Approving this action needs a passkey confirmation. Approve it in the approvals inbox.
            </p>
        @elseif ($state === 'error')
            <p class="mt-4 rounded bg-red-50 p-3 text-sm text-red-700">{{ $error }}</p>
        @else
            <p class="mt-4 text-sm text-gray-700">
                You are about to <strong>{{ strtolower($label) }}</strong> this action.
            </p>
            <form method="POST" action="{{ request()->fullUrl() }}" class="mt-4">
                @csrf
                <button type="submit"
                        class="rounded px-4 py-2 text-sm font-medium text-white {{ $decision === 'approve' ? 'bg-green-600 hover:bg-green-700' : 'bg-red-600 hover:bg-red-700' }}">
                    Confirm {{ strtolower($label) }}
                </button>
            </form>
        @endif

        <a href="{{ route('approvals.index', ['activeView' => 'actions']) }}" class="mt-6 inline-block text-sm text-blue-600 underline">
            Open approvals inbox
        </a>
    </div>
</x-layouts.auth>
