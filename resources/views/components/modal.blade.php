@props(['id', 'title', 'onClose', 'maxWidth' => 'md'])

@php
    $maxWidthClass = [
        'sm' => 'max-w-sm',
        'md' => 'max-w-md',
        'lg' => 'max-w-lg',
    ][$maxWidth] ?? 'max-w-md';
@endphp

{{-- Accessible dialog: focus is trapped via Alpine x-trap (focus plugin bundled with Livewire). --}}
<div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
    role="dialog" aria-modal="true" aria-labelledby="{{ $id }}-title"
    x-data x-trap.inert.noscroll="true"
    x-on:keydown.escape.window="{{ $onClose }}">
    <div class="w-full {{ $maxWidthClass }} rounded-xl bg-white p-6 shadow-xl"
        x-on:click.outside="{{ $onClose }}">
        <div class="mb-4 flex items-center justify-between gap-4">
            <h2 id="{{ $id }}-title" class="text-lg font-semibold text-gray-900">{{ $title }}</h2>
            <button type="button" x-on:click="{{ $onClose }}" class="text-gray-400 hover:text-gray-600" aria-label="Close">
                <span aria-hidden="true">✕</span>
            </button>
        </div>

        {{ $slot }}
    </div>
</div>
