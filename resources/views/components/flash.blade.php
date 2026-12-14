@php
    $statusText = session('success') ?? session('message') ?? session('info');
    $errorText = session('error');

    // Full class strings (not interpolated) so Tailwind's scanner picks them up.
    $flashes = array_filter([
        $statusText ? [
            'text' => $statusText,
            'attrs' => 'role="status" aria-live="polite"',
            'box' => 'border-green-200 bg-green-50 text-green-700',
            'button' => 'text-green-700 hover:text-green-900 focus-visible:ring-green-600',
        ] : null,
        $errorText ? [
            'text' => $errorText,
            'attrs' => 'role="alert"',
            'box' => 'border-red-200 bg-red-50 text-red-700',
            'button' => 'text-red-700 hover:text-red-900 focus-visible:ring-red-600',
        ] : null,
    ]);
@endphp
@if ($flashes)
    <div {{ $attributes->merge(['class' => 'space-y-2']) }}>
        @foreach ($flashes as $flash)
            {{-- A fresh key per render makes Livewire replace the box instead of morphing it,
                 so a box dismissed earlier does not keep open = false and hide a new message. --}}
            <div {!! $flash['attrs'] !!} wire:key="flash-{{ \Illuminate\Support\Str::random(12) }}"
                 x-data="{ open: true }" x-show="open"
                 class="flex items-start justify-between gap-3 rounded-lg border px-4 py-3 text-sm {{ $flash['box'] }}">
                <span class="min-w-0 break-words">{{ $flash['text'] }}</span>
                <button type="button" aria-label="Dismiss" x-on:click="open = false"
                        class="-m-1 shrink-0 rounded p-1 focus:outline-none focus-visible:ring-2 {{ $flash['button'] }}">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
        @endforeach
    </div>
@endif
