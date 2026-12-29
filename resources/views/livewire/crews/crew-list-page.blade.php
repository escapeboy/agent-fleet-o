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
            @can('edit-content')
                <button type="button" wire:click="$set('showImportModal', true)"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    Import
                </button>
            @endcan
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

    {{-- YAML import --}}
    @if($showImportModal)
        <x-modal id="crew-import-modal" title="Import crew from YAML" max-width="lg" on-close="$wire.closeImport()">
            <div class="space-y-4">
                <p class="text-sm text-gray-500">Agents are matched by slug, then by name, in the current team.</p>

                <div>
                    <label for="crew-import-file" class="mb-1 block text-sm font-medium text-gray-700">YAML file (max 64 KB)</label>
                    <input id="crew-import-file" type="file" wire:model="importFile" accept=".yaml,.yml"
                        @error('importFile') aria-invalid="true" aria-describedby="crew-import-file-error" @enderror
                        class="block w-full text-sm text-gray-500 file:mr-4 file:rounded-lg file:border-0 file:bg-primary-50 file:px-4 file:py-2 file:text-sm file:font-medium file:text-primary-700 hover:file:bg-primary-100" />
                    <p wire:loading wire:target="importFile" class="mt-1 text-xs text-gray-500" role="status">Uploading file…</p>
                    @if($importFile instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile)
                        <p class="mt-1 break-words text-xs text-gray-500">
                            Chosen file: {{ $importFile->getClientOriginalName() }}
                            {{-- The button disappears once clicked, so hand focus back to the file input. --}}
                            <button type="button" wire:click="$set('importFile', null)" x-on:click="document.getElementById('crew-import-file').focus()"
                                class="ml-1 inline-block py-1 font-medium text-primary-600 hover:underline">
                                Remove file
                            </button>
                        </p>
                    @endif
                    @error('importFile') <p id="crew-import-file-error" class="mt-1 break-words text-xs text-red-600" role="alert">{{ $message }}</p> @enderror
                </div>

                <div>
                    <x-form-textarea wire:model="yamlImport" label="Or paste YAML" :mono="true" rows="10"
                        hint="A chosen file is used instead of pasted text."
                        :aria-invalid="$errors->has('yamlImport') ? 'true' : null"
                        :aria-describedby="$errors->has('yamlImport') ? 'crew-import-yaml-error' : null" />
                    @error('yamlImport') <p id="crew-import-yaml-error" class="mt-1 break-words text-xs text-red-600" role="alert">{{ $message }}</p> @enderror
                </div>

                <div class="flex justify-end gap-2 border-t border-gray-200 pt-4">
                    <button type="button" wire:click="closeImport"
                        class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-600 hover:bg-gray-50">
                        Cancel
                    </button>
                    <button type="button" wire:click="importYaml"
                        wire:loading.attr="disabled" wire:target="importFile, importYaml"
                        class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
                        <span wire:loading.remove wire:target="importYaml">Import</span>
                        <span wire:loading wire:target="importYaml">Importing…</span>
                    </button>
                </div>
            </div>
        </x-modal>
    @endif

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
