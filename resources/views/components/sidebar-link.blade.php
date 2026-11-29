@props(['href', 'active' => false, 'icon' => ''])

@php
    $faIcon = [
        'chart-bar' => 'fa-chart-bar',
        'beaker' => 'fa-flask-vial',
        'puzzle-piece' => 'fa-puzzle-piece',
        'academic-cap' => 'fa-graduation-cap',
        'cpu-chip' => 'fa-microchip',
        'arrow-path' => 'fa-arrows-rotate',
        'shopping-bag' => 'fa-bag-shopping',
        'check-circle' => 'fa-circle-check',
        'heart' => 'fa-heart',
        'document-text' => 'fa-file-lines',
        'cog' => 'fa-gear',
        'user-group' => 'fa-people-group',
        'credit-card' => 'fa-credit-card',
        'shield-check' => 'fa-shield-halved',
        'wrench-screwdriver' => 'fa-screwdriver',
        'key' => 'fa-key',
        'folder' => 'fa-folder',
        'circle-stack' => 'fa-database',
        'plug' => 'fa-plug',
        'envelope' => 'fa-envelope',
        'users' => 'fa-users',
        'lock-closed' => 'fa-lock',
        'chat-bubble-left-ellipsis' => 'fa-message',
        'chat-bubble-left-right' => 'fa-comments',
        'book-open' => 'fa-book-open-reader',
        'bell' => 'fa-bell',
        'bolt' => 'fa-bolt',
        'link' => 'fa-link',
        'code-branch' => 'fa-code-branch',
        'user-circle' => 'fa-circle-user',
        'paper-airplane' => 'fa-paper-plane',
        'squares-2x2' => 'fa-th',
        'identification' => 'fa-id-card',
        'scale' => 'fa-scale-balanced',
        'signal' => 'fa-signal',
        'play' => 'fa-play',
        'sparkles' => 'fa-wand-magic-sparkles',
        'share' => 'fa-share-nodes',
        'globe-alt' => 'fa-globe',
        'bug-ant' => 'fa-bug',
        'light-bulb' => 'fa-lightbulb',
        'sitemap' => 'fa-sitemap',
        'archive-box' => 'fa-box-archive',
        'inbox-stack' => 'fa-inbox',
        'clock' => 'fa-clock',
    ][$icon] ?? null;
@endphp

<a href="{{ $href }}"
   class="flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition-colors
          {{ $active
              ? 'bg-(--color-sidebar-hover) text-white'
              : 'text-gray-400 hover:bg-(--color-sidebar-hover) hover:text-white' }}"
   @if($active) aria-current="page" @endif>
    @if($faIcon)
        <i class="fas {{ $faIcon }} h-5 w-5" aria-hidden="true"></i>
    @endif
    {{ $slot }}
</a>