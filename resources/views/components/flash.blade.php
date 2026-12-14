@php
    $statusText = session('success') ?? session('message');
    $errorText = session('error');
@endphp
@if ($statusText || $errorText)
    <div {{ $attributes->merge(['class' => 'space-y-2']) }}>
        @if ($statusText)
            <div role="status" aria-live="polite" x-data="{ open: true }" x-show="open"
                 class="flex items-start justify-between gap-3 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-700">
                <span>{{ $statusText }}</span>
                <button type="button" aria-label="Dismiss" x-on:click="open = false"
                        class="shrink-0 rounded text-green-700 hover:text-green-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-green-600">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
        @endif
        @if ($errorText)
            <div role="alert" x-data="{ open: true }" x-show="open"
                 class="flex items-start justify-between gap-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                <span>{{ $errorText }}</span>
                <button type="button" aria-label="Dismiss" x-on:click="open = false"
                        class="shrink-0 rounded text-red-700 hover:text-red-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-600">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
        @endif
    </div>
@endif
