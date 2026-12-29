<div>
    {{-- Toolbar --}}
    <form class="mb-6 flex flex-wrap items-center gap-4" onsubmit="return false" toolname="search_crews" tooldescription="Filter crews by status and search query">
        <div class="relative min-w-full flex-1 sm:min-w-48">
            <x-form-input wire:model.live.debounce.300ms="search" type="text" placeholder="Search crews..." toolparamdescription="Free-text search across crew names and descriptions">
            </x-form-input>
        </div>

        <x-form-select wire:model.live="statusFilter" toolparamdescription="Filter by crew status: draft, active, disabled">
            <option value="">All Statuses</option>
            @foreach($statuses as $status)
                <option value="{{ $status->value }}">{{ $status->label() }}</option>
            @endforeach
        </x-form-select>

        @if($canUseTemplates)
            <button type="button" wire:click="$set('showTemplates', true)"
                class="rounded-lg border border-primary-300 bg-primary-50 px-4 py-2 text-sm font-medium text-primary-700 hover:bg-primary-100">
                Start from template
            </button>
        @endif

        @if($canCreate)
            <a href="{{ route('crews.create') }}"
                class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700">
                New Crew
            </a>
        @else
            <span class="rounded-lg bg-gray-200 px-4 py-2 text-sm font-medium text-gray-400 cursor-not-allowed" title="Plan limit reached">
                New Crew
            </span>
        @endif
    </form>

    {{-- Table --}}
    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white">
        <div class="overflow-x-auto">
        <table class="w-full divide-y divide-gray-200">
            <thead class="bg-gray-50">
                <tr>
                    <x-sortable-th field="name" :sort-field="$sortField" :sort-direction="$sortDirection" class="px-3 py-2 md:px-6 md:py-3">Name</x-sortable-th>
                    <th class="hidden md:table-cell px-3 py-2 md:px-6 md:py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Process</th>
                    <x-sortable-th field="status" :sort-field="$sortField" :sort-direction="$sortDirection" class="px-3 py-2 md:px-6 md:py-3">Status</x-sortable-th>
                    <th class="hidden md:table-cell px-3 py-2 md:px-6 md:py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Agents</th>
                    <th class="hidden md:table-cell px-3 py-2 md:px-6 md:py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Executions</th>
                    <x-sortable-th field="created_at" :sort-field="$sortField" :sort-direction="$sortDirection" class="hidden md:table-cell px-3 py-2 md:px-6 md:py-3">Created</x-sortable-th>
                    <th class="px-3 py-2 md:px-6 md:py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                @forelse($crews as $crew)
                    <tr class="transition hover:bg-gray-50">
                        <td class="px-3 py-3 md:px-6 md:py-4">
                            <a href="{{ route('crews.show', $crew) }}" class="font-medium text-primary-600 hover:text-primary-800">
                                {{ $crew->name }}
                            </a>
                            @if($crew->description)
                                <p class="mt-0.5 truncate text-xs text-gray-400">{{ $crew->description }}</p>
                            @endif
                        </td>
                        <td class="hidden md:table-cell px-6 py-4">
                            <span class="inline-flex items-center rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700">
                                {{ $crew->process_type->label() }}
                            </span>
                        </td>
                        <td class="px-3 py-3 md:px-6 md:py-4">
                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium
                                {{ $crew->status === \App\Domain\Crew\Enums\CrewStatus::Active ? 'bg-green-100 text-green-700' : ($crew->status === \App\Domain\Crew\Enums\CrewStatus::Draft ? 'bg-yellow-100 text-yellow-700' : 'bg-gray-100 text-gray-700') }}">
                                {{ $crew->status->label() }}
                            </span>
                        </td>
                        <td class="hidden md:table-cell px-6 py-4 text-sm text-gray-500">
                            {{ $crew->members_count + 2 }} {{-- +2 for coordinator + QA --}}
                        </td>
                        <td class="hidden md:table-cell px-6 py-4 text-sm text-gray-500">{{ $crew->executions_count }}</td>
                        <td class="hidden md:table-cell px-6 py-4 text-sm text-gray-500">{{ $crew->created_at->diffForHumans() }}</td>
                        <td class="px-3 py-3 md:px-6 md:py-4 text-right">
                            @if($crew->status === \App\Domain\Crew\Enums\CrewStatus::Active)
                                <a href="{{ route('crews.execute', $crew) }}"
                                    class="text-sm font-medium text-primary-600 hover:text-primary-800">
                                    Execute
                                </a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <x-empty-state :colspan="7" noun="crews"
                        :filtered="$search !== '' || $statusFilter !== ''"
                        :create-url="$canCreate ? route('crews.create') : null">
                        <x-slot:action>
                            @if($canUseTemplates)
                                <button type="button" wire:click="$set('showTemplates', true)"
                                    class="mr-3 text-sm font-medium text-primary-600 hover:underline">
                                    Start from template
                                </button>
                            @endif
                            @if($canCreate)
                                <a href="{{ route('crews.create') }}" class="inline-block text-sm font-medium text-primary-600 hover:underline">
                                    Create your first one
                                </a>
                            @endif
                        </x-slot:action>
                    </x-empty-state>
                @endforelse
            </tbody>
        </table>
        </div>
    </div>

    <div class="mt-4">
        {{ $crews->links() }}
    </div>

    {{-- Template picker --}}
    @if($showTemplates && $canUseTemplates)
        <x-modal id="crew-template-modal" title="Start from template" max-width="lg" on-close="$wire.set('showTemplates', false)">
            <p class="mb-4 text-sm text-gray-500">Each template creates new agents and a crew that is ready to run, using your team's default provider and model.</p>

            @error('template') <p class="mb-4 text-sm text-red-600" role="alert">{{ $message }}</p> @enderror

            <div class="space-y-3">
                @foreach($templates as $template)
                    <div wire:key="crew-template-{{ $template['slug'] }}" class="rounded-lg border border-gray-200 p-4">
                        <h3 class="text-sm font-semibold text-gray-900">{{ $template['name'] }}</h3>
                        <p class="mt-1 text-sm text-gray-500">{{ $template['description'] }}</p>
                        <ul class="mt-2 space-y-0.5 text-xs text-gray-500">
                            @foreach([$template['coordinator'], ...$template['workers'], $template['qa']] as $agent)
                                <li><span class="font-medium text-gray-700">{{ $agent['name'] }}</span> — {{ $agent['role'] }}</li>
                            @endforeach
                        </ul>
                        <button type="button" wire:click="createFromTemplate('{{ $template['slug'] }}')"
                            wire:loading.attr="disabled" wire:target="createFromTemplate"
                            class="mt-3 rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
                            Create crew
                        </button>
                    </div>
                @endforeach
            </div>
        </x-modal>
    @endif
</div>
