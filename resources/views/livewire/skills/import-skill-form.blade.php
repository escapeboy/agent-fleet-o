<div class="mx-auto max-w-3xl">
    @if($importSummary !== [])
        <div class="mb-6 space-y-3">
            <p role="alert" class="text-sm font-medium text-gray-900">
                Imported {{ $importSummary['imported'] }} skill(s){{ $importSummary['failed'] !== [] ? ', '.count($importSummary['failed']).' skipped' : '' }}.
                <a href="{{ route('skills.index') }}" class="text-primary-600 underline hover:text-primary-800">Go to skill list</a>
            </p>
            @if($importSummary['failed'] !== [])
                <ul class="text-sm text-gray-600">
                    @foreach($importSummary['failed'] as $path => $reason)
                        <li class="break-all">{{ $path }}: {{ $reason }}</li>
                    @endforeach
                </ul>
            @endif
            @foreach($importSummary['flagged'] as $flaggedSkill)
                <div wire:key="flagged-{{ $flaggedSkill['id'] }}">
                    <a href="{{ route('skills.show', ['skill' => $flaggedSkill['id']]) }}" class="inline-block break-all py-1 text-sm font-medium text-primary-600 hover:text-primary-800">{{ $flaggedSkill['name'] }}</a>
                    <x-skill-import-findings :findings="$flaggedSkill['findings']" class="mt-1" />
                </div>
            @endforeach
        </div>
    @endif

    <div class="mb-6">
        <a href="{{ route('skills.index') }}" class="text-sm text-gray-500 hover:text-gray-700">&larr; Back to skills</a>
        <h1 class="mt-2 text-2xl font-semibold text-gray-900">Import Skill</h1>
        <p class="mt-1 text-sm text-gray-500">
            Paste a portable <a href="https://agentskills.io" target="_blank" rel="noopener" class="text-primary-600 hover:text-primary-800">agentskills.io</a>
            <code>SKILL.md</code> document (YAML frontmatter then Markdown instructions). FleetQ-specific
            fields are restored from <code>metadata.fleetq</code> when present.
        </p>
    </div>

    <form wire:submit="importFromGitHub" class="mb-8 space-y-4">
        <x-form-input
            wire:model="githubSource"
            label="From GitHub"
            placeholder="iii-hq/iii/skills"
            hint="org/repo[/path][@ref] — imports a SKILL.md or every SKILL.md under a directory (public repos need no token)."
            :error="$errors->first('githubSource')"
        />

        <div class="flex items-center justify-end">
            <button type="submit"
                wire:loading.attr="disabled"
                class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
                <span wire:loading.remove wire:target="importFromGitHub">Import from GitHub</span>
                <span wire:loading wire:target="importFromGitHub">Importing…</span>
            </button>
        </div>
    </form>

    <div class="relative my-8">
        <div class="absolute inset-0 flex items-center"><div class="w-full border-t border-gray-200"></div></div>
        <div class="relative flex justify-center"><span class="bg-white px-3 text-xs uppercase tracking-wide text-gray-400">or paste</span></div>
    </div>

    <form wire:submit="import" class="space-y-4">
        <x-form-textarea
            wire:model="skillMd"
            label="SKILL.md"
            mono
            rows="20"
            placeholder="---&#10;name: my-skill&#10;description: What the skill does and when to use it.&#10;---&#10;&#10;# Instructions&#10;..."
            :error="$errors->first('skillMd')"
        />

        <div class="flex items-center justify-end gap-3">
            <a href="{{ route('skills.index') }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Cancel</a>
            <button type="submit"
                wire:loading.attr="disabled"
                class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
                <span wire:loading.remove wire:target="import">Import Skill</span>
                <span wire:loading wire:target="import">Importing…</span>
            </button>
        </div>
    </form>
</div>
