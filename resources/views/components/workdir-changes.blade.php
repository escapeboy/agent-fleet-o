@props(['changes' => null])

@php
    $files = $changes['changed_files'] ?? [];
    $commits = $changes['new_commits'] ?? [];
    $summary = [];
    if ($files !== []) {
        $summary[] = count($files).' '.Str::plural('file', count($files)).' changed';
    }
    if ($commits !== []) {
        $summary[] = count($commits).' '.Str::plural('commit', count($commits));
    }
@endphp

@if($summary !== [])
    <details wire:ignore.self {{ $attributes->class('min-w-0') }}>
        <summary class="cursor-pointer text-xs text-gray-600">{{ implode(' · ', $summary) }}</summary>
        <ul class="mt-1 space-y-0.5 text-xs">
            @foreach($files as $file)
                <li class="break-all"><span class="font-mono">{{ $file['path'] }}</span> <span class="rounded bg-gray-100 px-1 text-gray-500">{{ $file['source'] }}</span></li>
            @endforeach
            @foreach($commits as $sha)
                <li class="font-mono text-gray-500">{{ substr($sha, 0, 7) }}</li>
            @endforeach
            @if(! empty($changes['changed_files_truncated']) || ! empty($changes['new_commits_truncated']))
                <li class="text-gray-400">(list truncated)</li>
            @endif
        </ul>
    </details>
@endif
