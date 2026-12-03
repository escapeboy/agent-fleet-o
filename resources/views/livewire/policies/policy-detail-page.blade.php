<div class="mx-auto max-w-3xl space-y-6">
    @if(session('status'))
        <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-2 text-sm text-green-700">{{ session('status') }}</div>
    @endif

    {{-- Header --}}
    <div class="flex items-center justify-between rounded-xl border border-gray-200 bg-white p-6">
        <div>
            <h2 class="text-lg font-semibold text-gray-900">{{ $policy->name }}</h2>
            <p class="mt-1 text-sm text-gray-500">
                {{ $policy->agent_id ? 'Agent-specific' : 'Team default' }} ·
                current v{{ $current?->version ?? 1 }} ·
                {{ $policy->status->label() }}
            </p>
        </div>
        <div class="flex items-center gap-2">
            <button wire:click="downloadYaml" type="button"
                class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                Download YAML
            </button>
            <button wire:click="toggleEnabled" type="button"
                class="rounded-lg px-4 py-2 text-sm font-medium {{ $policy->enabled ? 'bg-green-100 text-green-800 hover:bg-green-200' : 'bg-gray-100 text-gray-600 hover:bg-gray-200' }}">
                {{ $policy->enabled ? 'Enabled' : 'Disabled' }}
            </button>
        </div>
    </div>

    {{-- Current rules --}}
    <div class="rounded-xl border border-gray-200 bg-white p-6">
        <h3 class="mb-3 text-sm font-semibold text-gray-900">Current rules (v{{ $current?->version ?? 1 }})</h3>
        <pre class="overflow-x-auto rounded-lg bg-gray-50 p-4 text-xs text-gray-700">{{ json_encode($current?->rules, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
    </div>

    {{-- Import YAML --}}
    <div class="rounded-xl border border-gray-200 bg-white p-6">
        <h3 class="mb-1 text-sm font-semibold text-gray-900">Import YAML (creates a new version)</h3>
        <p class="mb-3 text-xs text-gray-500">Paste a policy document. Only the rules are imported; name and enabled state stay as they are.</p>
        <textarea wire:model="yamlImport" rows="10"
            class="block w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-xs text-gray-700 focus:border-primary-500 focus:ring-primary-500"
            placeholder="apiVersion: fleetq.io/v1&#10;kind: AgentPolicy&#10;rules:&#10;  risk_ceiling: low"></textarea>
        @error('yamlImport')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
        <div class="mt-3 flex justify-end">
            <button wire:click="importYaml" type="button"
                class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700">
                Import
            </button>
        </div>
    </div>

    {{-- Compare a version with the current one --}}
    @if($compareVersion)
        <div class="rounded-xl border border-gray-200 bg-white p-6" data-testid="policy-version-compare">
            <div class="mb-3 flex items-center justify-between">
                <h3 class="text-sm font-semibold text-gray-900">v{{ $compareVersion->version }} &rarr; v{{ $current?->version ?? 1 }} (current)</h3>
                <div class="flex items-center gap-2">
                    <button wire:click="rollback('{{ $compareVersion->id }}')" type="button"
                        class="rounded-lg border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50">
                        Roll back to v{{ $compareVersion->version }}
                    </button>
                    <button wire:click="clearCompare" type="button"
                        class="rounded-lg border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50">
                        Close
                    </button>
                </div>
            </div>
            @if(empty($diff))
                <p class="text-sm text-gray-500">No differences — v{{ $compareVersion->version }} has the same rules as the current version.</p>
            @else
                <div class="space-y-2">
                    @foreach($diff as $segment)
                        @php
                            $rowClass = match ($segment['type']) {
                                'add' => 'border-green-200 bg-green-50 text-green-800',
                                'remove' => 'border-red-200 bg-red-50 text-red-800',
                                default => 'border-amber-200 bg-amber-50 text-amber-800',
                            };
                        @endphp
                        <div class="rounded-lg border px-3 py-2 text-xs {{ $rowClass }}">
                            <div class="font-mono font-medium">{{ $segment['type'] }} {{ $segment['path'] }}</div>
                            <div class="mt-1 grid grid-cols-2 gap-2 font-mono">
                                <div><span class="text-gray-500">v{{ $compareVersion->version }}:</span> {{ json_encode($segment['left'] ?? null, JSON_UNESCAPED_SLASHES) }}</div>
                                <div><span class="text-gray-500">current:</span> {{ json_encode($segment['right'] ?? null, JSON_UNESCAPED_SLASHES) }}</div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    {{-- Version history --}}
    <div class="rounded-xl border border-gray-200 bg-white p-6">
        <h3 class="mb-3 text-sm font-semibold text-gray-900">Version history</h3>
        <div class="divide-y divide-gray-100">
            @foreach($versions as $version)
                <div class="flex items-center justify-between py-3">
                    <div>
                        <span class="text-sm font-medium text-gray-900">v{{ $version->version }}</span>
                        @if($version->id === $policy->current_version_id)
                            <span class="ml-2 inline-flex items-center rounded-full bg-primary-100 px-2 py-0.5 text-xs font-medium text-primary-700">current</span>
                        @endif
                        @if($version->rolled_back_from_version_id)
                            <span class="ml-2 text-xs text-gray-400">(rollback)</span>
                        @endif
                        <p class="mt-0.5 text-xs text-gray-400">{{ $version->notes ?? '—' }} · {{ $version->created_at?->diffForHumans() }}</p>
                    </div>
                    @if($version->id !== $policy->current_version_id)
                        <div class="flex items-center gap-2">
                            <button wire:click="compare('{{ $version->id }}')" type="button"
                                class="rounded-lg border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50">
                                Compare with current
                            </button>
                            <button wire:click="rollback('{{ $version->id }}')" type="button"
                                class="rounded-lg border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50">
                                Roll back to v{{ $version->version }}
                            </button>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    </div>

    <a href="{{ route('policies.index') }}" class="inline-block text-sm text-gray-500 hover:text-gray-700">&larr; All policies</a>
</div>
