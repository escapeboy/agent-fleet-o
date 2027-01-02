@props(['id', 'title', 'onClose', 'maxWidth' => 'md'])

@php
    $maxWidthClass = [
        'sm' => 'max-w-sm',
        'md' => 'max-w-md',
        'lg' => 'max-w-lg',
        'xl' => 'max-w-xl',
    ][$maxWidth] ?? 'max-w-md';
@endphp

{{-- Accessible dialog: focus is trapped via Alpine x-trap (focus plugin bundled with Livewire).
     The backdrop only closes the dialog when the press both starts and ends on it, so dragging a
     text selection out of the panel does not dismiss it. The backdrop scrolls so tall content is
     reachable on short viewports (the app layout scrolls <main>, not <html>, so .noscroll alone
     does not keep the page behind from scrolling). --}}
<div {{ $attributes->merge(['class' => 'fixed inset-0 z-50 flex overflow-y-auto overscroll-contain bg-black/40 p-4']) }}
    role="dialog" aria-modal="true" aria-labelledby="{{ $id }}-title"
    x-data="{ pressedBackdrop: false }" x-trap.inert.noscroll="true"
    x-on:mousedown="pressedBackdrop = $event.target === $el"
    x-on:click.self="if (pressedBackdrop) { {{ $onClose }}; } pressedBackdrop = false;"
    x-on:keydown.escape.window="{{ $onClose }}">
    <div class="m-auto w-full {{ $maxWidthClass }} rounded-xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between gap-4">
            <h2 id="{{ $id }}-title" class="text-lg font-semibold text-gray-900">{{ $title }}</h2>
            <button type="button" x-on:click="{{ $onClose }}" class="-m-2 flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 hover:text-gray-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500" aria-label="Close">
                <span aria-hidden="true">✕</span>
            </button>
        </div>

        {{ $slot }}
    </div>
</div>
