{{-- The site's page width. The public menu uses it too, so change the width only here. --}}
@props(['as' => 'div'])

<{{ $as }} data-page-container {{ $attributes->class('mx-auto max-w-7xl px-6 lg:px-8') }}>
    {{ $slot }}
</{{ $as }}>
