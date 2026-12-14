@props([
    'label' => null,
    'error' => null,
    'hint' => null,
    'leadingIcon' => false,
    'compact' => false,
])

@php
    $id = $attributes->get('id');
    if (! $id) {
        $source = (string) ($attributes->whereStartsWith('wire:model')->first() ?? $attributes->get('name') ?? '');
        $slug = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $source), '-');
        $id = $slug !== '' ? 'field-'.$slug : 'field-'.\Illuminate\Support\Str::random(8);
    }
    $hintId = $hint ? $id.'-hint' : null;
    $errorId = $error ? $id.'-error' : null;
    $describedBy = implode(' ', array_filter([$attributes->get('aria-describedby'), $hintId, $errorId]));
    $attributes = $attributes->except('aria-describedby')->merge([
        'id' => $id,
        'aria-describedby' => $describedBy !== '' ? $describedBy : null,
        'aria-invalid' => $error ? 'true' : null,
    ]);
@endphp

<div>
    @if($label)
        <label for="{{ $id }}"
            class="mb-1 block text-sm font-medium text-(--color-on-surface)">{{ $label }}</label>
    @endif

    @if($leadingIcon)
        <div class="relative">
            {{ $leadingIcon }}
            <input {{ $attributes->merge([
                'type' => 'text',
                'class' => $compact
                    ? 'w-full rounded-lg border border-(--color-input-border) bg-(--color-input-bg) px-3 py-1.5 text-sm text-(--color-on-surface) placeholder-(--color-on-surface-muted) focus:border-primary-500 focus:ring-2 focus:ring-primary-500 focus:outline-none disabled:bg-(--color-surface-alt) disabled:cursor-not-allowed'
                    : 'w-full rounded-lg border border-(--color-input-border) bg-(--color-input-bg) px-3 py-2.5 text-sm text-(--color-on-surface) placeholder-(--color-on-surface-muted) focus:border-primary-500 focus:ring-2 focus:ring-primary-500 focus:outline-none disabled:bg-(--color-surface-alt) disabled:cursor-not-allowed',
            ]) }} />
        </div>
    @else
        <input {{ $attributes->merge([
            'type' => 'text',
            'class' => $compact
                ? 'w-full rounded-lg border border-(--color-input-border) bg-(--color-input-bg) px-3 py-1.5 text-sm text-(--color-on-surface) placeholder-(--color-on-surface-muted) focus:border-primary-500 focus:ring-2 focus:ring-primary-500 focus:outline-none disabled:bg-(--color-surface-alt) disabled:cursor-not-allowed'
                : 'w-full rounded-lg border border-(--color-input-border) bg-(--color-input-bg) px-3 py-2.5 text-sm text-(--color-on-surface) placeholder-(--color-on-surface-muted) focus:border-primary-500 focus:ring-2 focus:ring-primary-500 focus:outline-none disabled:bg-(--color-surface-alt) disabled:cursor-not-allowed',
        ]) }} />
    @endif

    @if($hint)
        <p id="{{ $hintId }}" class="mt-1 text-xs text-(--color-on-surface-muted)">{{ $hint }}</p>
    @endif

    @if($error)
        <p id="{{ $errorId }}" class="mt-1 text-xs text-red-600">{{ $error }}</p>
    @endif
</div>
