@props([
    'colspan' => 1,
    'noun' => 'items',
    'filtered' => false,
    'createUrl' => null,
    'createLabel' => null,
])

<tr>
    <td colspan="{{ (int) $colspan }}" class="px-6 py-12 text-center">
        @if($filtered)
            <p class="text-sm text-gray-600 dark:text-gray-400">No {{ $noun }} match your search or filters.</p>
            <button type="button" wire:click="clearFilters"
                class="mt-2 text-sm font-medium text-primary-600 hover:underline">
                Clear filters
            </button>
        @else
            <p class="text-sm text-gray-600 dark:text-gray-400">No {{ $noun }} yet.</p>
            @if(isset($action) && $action->isNotEmpty())
                <div class="mt-2">{{ $action }}</div>
            @elseif($createUrl)
                <a href="{{ $createUrl }}" class="mt-2 inline-block text-sm font-medium text-primary-600 hover:underline">
                    {{ $createLabel ?? 'Create your first one' }}
                </a>
            @endif
        @endif
    </td>
</tr>
