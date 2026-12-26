@props(['status' => null, 'checkedAt' => null])

@php
    [$label, $classes] = match ($status) {
        'healthy' => ['Healthy', 'bg-green-100 text-green-700'],
        'unreachable' => ['Unreachable', 'bg-red-100 text-red-700'],
        'error' => ['Check failed', 'bg-red-100 text-red-700'],
        default => ['Not checked', 'bg-gray-100 text-gray-500'],
    };
@endphp

<span {{ $attributes->merge(['class' => 'inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium '.$classes]) }}
    title="{{ $checkedAt ? 'Last checked '.$checkedAt->format('M j, Y H:i') : 'Never checked' }}">{{ $label }}</span>
