<p class="mb-4 text-sm text-gray-500">Restored agents come back disabled.</p>

<div class="overflow-hidden rounded-xl border border-gray-200 bg-white">
    <div class="overflow-x-auto">
    <table class="w-full {{ $agents->isEmpty() ? 'table-auto md:table-fixed' : 'table-fixed' }} divide-y divide-gray-200">
        <thead class="bg-gray-50">
            <tr>
                <th class="px-3 py-2 md:px-6 md:py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Name</th>
                <th class="hidden md:table-cell px-3 py-2 md:px-6 md:py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Role</th>
                <th class="hidden md:table-cell px-3 py-2 md:px-6 md:py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Owner</th>
                <th class="hidden md:table-cell px-3 py-2 md:px-6 md:py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Deleted</th>
                <th class="hidden md:table-cell px-3 py-2 md:px-6 md:py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Days left</th>
                <th class="px-3 py-2 md:px-6 md:py-3"><span class="sr-only">Actions</span></th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-200">
            @forelse($agents as $agent)
                @php $daysLeft = (int) ceil(now()->diffInDays($agent->deleted_at->copy()->addDays(\App\Domain\Agent\Models\Agent::RESTORE_WINDOW_DAYS))); @endphp
                <tr wire:key="deleted-agent-{{ $agent->id }}" class="transition hover:bg-gray-50">
                    <td class="px-3 py-3 md:px-6 md:py-4 font-medium text-gray-900 break-words">
                        {{ $agent->name }}
                        <span class="mt-0.5 block text-xs font-normal text-gray-500 md:hidden">{{ $daysLeft }} {{ \Illuminate\Support\Str::plural('day', $daysLeft) }} left</span>
                    </td>
                    <td class="hidden md:table-cell px-3 py-3 md:px-6 md:py-4 text-sm text-gray-500">{{ $agent->role ?? '-' }}</td>
                    <td class="hidden md:table-cell px-3 py-3 md:px-6 md:py-4 text-sm text-gray-500">
                        @if($agent->owner)
                            {{ $agent->owner->name }}
                        @else
                            <span class="text-xs text-gray-500">Unassigned</span>
                        @endif
                    </td>
                    <td class="hidden md:table-cell px-3 py-3 md:px-6 md:py-4 text-sm text-gray-500">{{ $agent->deleted_at->diffForHumans() }}</td>
                    <td class="hidden md:table-cell px-3 py-3 md:px-6 md:py-4 text-sm text-gray-500">
                        {{ $daysLeft }}
                    </td>
                    <td class="px-3 py-3 md:px-6 md:py-4 text-right">
                        @can('edit-content')
                            <button type="button" wire:click="restoreAgent('{{ $agent->id }}')"
                                wire:loading.attr="disabled" wire:target="restoreAgent"
                                aria-label="Restore {{ $agent->name }}"
                                class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50">
                                Restore
                            </button>
                        @endcan
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="px-6 py-12 text-center text-sm text-gray-500">No deleted agents to restore.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
    </div>
</div>
