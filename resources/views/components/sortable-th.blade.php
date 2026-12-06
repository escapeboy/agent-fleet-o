@props(['field', 'sortField', 'sortDirection' => 'asc'])

@php
    $active = $sortField === $field;
    $ariaSort = $active ? ($sortDirection === 'asc' ? 'ascending' : 'descending') : null;
@endphp

<th scope="col" @if($ariaSort) aria-sort="{{ $ariaSort }}" @endif {{ $attributes->merge(['class' => 'text-left text-xs font-medium uppercase tracking-wider text-gray-500']) }}>
    <button type="button" wire:click="sortBy('{{ $field }}')" class="inline-flex items-center gap-1 rounded uppercase tracking-wider hover:text-gray-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
        {{ $slot }}
        @if($active)
            <span aria-hidden="true">{!! $sortDirection === 'asc' ? '&#9650;' : '&#9660;' !!}</span>
            <span class="sr-only">, sorted {{ $ariaSort }}</span>
        @else
            <span aria-hidden="true" class="text-gray-300">&#9650;</span>
        @endif
    </button>
</th>
