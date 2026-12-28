@props(['findings'])

@php
    $fieldLabels = [
        'name' => 'Name',
        'description' => 'Description',
        'body' => 'Instructions',
        'configuration.prompt_template' => 'Prompt template',
        'configuration.task' => 'Task',
        'configuration.rules' => 'Rules',
        'configuration.questions' => 'Questions',
        'output_schema' => 'Output schema',
    ];
    $reasons = [
        'invisible_chars' => 'Contains hidden Unicode characters',
        'bidi_controls' => 'Contains characters that change the displayed text direction',
        'prompt_injection' => 'Contains a phrase that tries to override instructions or expose the prompt',
        'jailbreak-ignore-previous' => 'Asks the model to ignore earlier instructions',
    ];
@endphp

<div {{ $attributes->merge(['class' => 'rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800']) }}>
    <p class="font-medium">Possible unsafe text found during import.</p>
    <p class="mt-1">These findings date from the import. Review this text before giving the skill to an agent.</p>
    <ul class="mt-2 space-y-2">
        @foreach($findings as $finding)
            <li>
                <span class="font-medium">{{ $fieldLabels[$finding['field']] ?? $finding['field'] }}:</span>
                {{ $reasons[$finding['scanner']] ?? $finding['scanner'] }}
                <code class="mt-1 block break-all font-mono text-xs">{{ $finding['excerpt'] }}</code>
            </li>
        @endforeach
    </ul>
</div>
