@props(['current' => ''])

@php
$sections = [
    'Getting Started' => [
        ['slug' => 'introduction',    'label' => 'What is FleetQ?'],
        ['slug' => 'getting-started', 'label' => 'Quick Start (5 min)'],
    ],
    'Core Concepts' => [
        ['slug' => 'experiments',  'label' => 'Experiments'],
        ['slug' => 'agents',         'label' => 'Agents'],
        ['slug' => 'agent-sessions', 'label' => 'Agent Sessions'],
        ['slug' => 'local-agents',   'label' => 'Local Agents'],
        ['slug' => 'skills',       'label' => 'Skills'],
        ['slug' => 'tools',        'label' => 'Tools'],
        ['slug' => 'toolsets',     'label' => 'Toolsets'],
        ['slug' => 'credentials',  'label' => 'Credentials'],
        ['slug' => 'crews',        'label' => 'Crews'],
        ['slug' => 'workflows',    'label' => 'Workflows'],
        ['slug' => 'projects',     'label' => 'Projects'],
        ['slug' => 'approvals',    'label' => 'Approvals & Human Tasks'],
        ['slug' => 'agent-policy', 'label' => 'Agent Policies'],
        ['slug' => 'evaluation',   'label' => 'Evaluation'],
        ['slug' => 'test-suites',  'label' => 'Test Suites'],
    ],
    'Signals & Automation' => [
        ['slug' => 'signals',       'label' => 'Signals'],
        ['slug' => 'triggers',      'label' => 'Triggers'],
        ['slug' => 'outbound',      'label' => 'Outbound Delivery'],
        ['slug' => 'broadcasts',    'label' => 'Broadcasts'],
        ['slug' => 'notifications', 'label' => 'Notifications'],
    ],
    'Platform' => [
        ['slug' => 'marketplace',   'label' => 'Marketplace'],
        ['slug' => 'assistant',     'label' => 'AI Assistant'],
        ['slug' => 'chatbots',      'label' => 'Chatbots & Telegram'],
        ['slug' => 'voice-agents',  'label' => 'Voice Agents'],
        ['slug' => 'email',         'label' => 'Email Templates'],
        ['slug' => 'websites',      'label' => 'Website Builder'],
        ['slug' => 'memory',          'label' => 'Memory & Knowledge'],
        ['slug' => 'knowledge-graph', 'label' => 'Knowledge Graph'],
        ['slug' => 'integrations',    'label' => 'Integrations'],
        ['slug' => 'evolution',     'label' => 'Evolution'],
        ['slug' => 'metrics',       'label' => 'Metrics & Comparison'],
    ],
    'Developer' => [
        ['slug' => 'api-reference', 'label' => 'REST API'],
        ['slug' => 'mcp-server',    'label' => 'MCP Server'],
        ['slug' => 'webhooks',      'label' => 'Webhooks'],
        ['slug' => 'git-repos',     'label' => 'Git Repositories'],
        ['slug' => 'plugins',       'label' => 'Plugin System'],
    ],
    'Security & Operations' => [
        ['slug' => 'security',  'label' => 'Security'],
        ['slug' => 'private-network', 'label' => 'Private Network (Tailscale)'],
        ['slug' => 'budget',    'label' => 'Budget & Cost'],
        ['slug' => 'compute',   'label' => 'Compute & GPU'],
        ['slug' => 'audit-log', 'label' => 'Audit Log'],
        ['slug' => 'changelog', 'label' => 'Changelog'],
    ],
];

// Cloud-only pages (appended if routes exist)
if (Route::has('docs.billing')) {
    $sections['Cloud Edition'] = [
        ['slug' => 'cloud',         'label' => 'Cloud Guides'],
        ['slug' => 'onboarding',    'label' => 'Getting Started'],
        ['slug' => 'teams',         'label' => 'Teams & Roles'],
        ['slug' => 'billing',       'label' => 'Billing & Plans'],
        ['slug' => 'credits',       'label' => 'Platform Credits & Cost'],
        ['slug' => 'data-export',   'label' => 'Team Data Export'],
        ['slug' => 'partner-api',   'label' => 'Partner Program API'],
        ['slug' => 'bridge',        'label' => 'FleetQ Bridge'],
        ['slug' => 'browser-relay', 'label' => 'Browser Relay'],
    ];
}
@endphp

<div class="px-4 py-6">
    {{-- Logo / heading --}}
    <a href="{{ route('docs.index') }}" class="mb-6 flex items-center gap-2.5 px-2">
        <div class="flex h-7 w-7 items-center justify-center rounded-md bg-primary-600">
            <x-logo-icon class="h-4 w-4 text-white" />
        </div>
        <span class="font-semibold text-gray-900">Docs</span>
    </a>

    @foreach ($sections as $group => $links)
        <div class="mt-6">
            <p class="mb-1 px-2 text-xs font-semibold uppercase tracking-wider text-gray-400">{{ $group }}</p>
            @foreach ($links as $link)
                @php $isActive = $current === $link['slug']; @endphp
                <a href="{{ route('docs.show', $link['slug']) }}"
                   class="flex items-center gap-2 rounded-lg px-3 py-1.5 text-sm transition-colors
                          {{ $isActive
                              ? 'bg-primary-50 font-medium text-primary-700'
                              : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900' }}">
                    @if ($isActive)
                        <span class="h-1.5 w-1.5 shrink-0 rounded-full bg-primary-600" aria-hidden="true"></span>
                    @else
                        <span class="h-1.5 w-1.5 shrink-0 rounded-full" aria-hidden="true"></span>
                    @endif
                    {{ $link['label'] }}
                </a>
            @endforeach
        </div>
    @endforeach

    {{-- Interactive API explorer link --}}
    <div class="mt-6 border-t border-gray-200 pt-4">
        <a href="{{ url('/docs/api') }}"
           target="_blank"
           rel="noopener"
           class="flex items-center gap-2 rounded-lg px-3 py-1.5 text-sm text-gray-600 transition-colors hover:bg-gray-100 hover:text-gray-900">
            <i class="fa-solid fa-arrow-up-right-from-square text-xs shrink-0 text-gray-400" aria-hidden="true"></i>
            API Explorer
        </a>
    </div>
</div>
