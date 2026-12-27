@php
    $status = $p->status instanceof \App\Domain\Approval\Enums\ActionProposalStatus
        ? $p->status
        : \App\Domain\Approval\Enums\ActionProposalStatus::tryFrom((string) $p->status);
    $color = $status?->color() ?? 'gray';
@endphp
<div class="rounded-xl border border-gray-200 bg-white">
    {{-- Header row --}}
    <div class="flex items-center">
    @can('edit-content')
        @if($status === \App\Domain\Approval\Enums\ActionProposalStatus::Pending)
            <div class="shrink-0 pl-4 [&>label]:relative [&>label]:-m-3 [&>label]:p-3">
                <x-form-checkbox wire:model.live="selectedProposalIds" value="{{ $p->id }}" wire:key="bulk-select-{{ $p->id }}"
                    aria-label="Select proposal: {{ $p->summary }}" />
            </div>
        @endif
    @endcan
    <button wire:click="toggleProposal('{{ $p->id }}')"
        class="flex w-full min-w-0 items-center gap-3 px-4 py-3 text-left hover:bg-gray-50">
        <i class="fa-solid {{ $expandedProposalId === $p->id ? 'fa-chevron-down' : 'fa-chevron-right' }} text-xs text-gray-400"></i>

        <span class="inline-flex shrink-0 items-center gap-1 rounded-full bg-{{ $color }}-50 px-2 py-0.5 text-xs font-medium text-{{ $color }}-700 ring-1 ring-inset ring-{{ $color }}-600/20">
            <i class="fa-solid fa-bolt"></i>
            {{ $status?->label() ?? ucfirst((string) $p->status) }}
        </span>

        <span class="inline-flex items-center rounded-md bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700">
            {{ $p->target_type }}
        </span>

        <span class="flex-1 truncate text-sm font-medium text-gray-900">{{ $p->summary }}</span>

        <span class="shrink-0 font-mono text-[10px] text-gray-400">
            {{ $p->created_at?->diffForHumans() ?? '—' }}
        </span>
    </button>
    </div>

    {{-- Expanded drawer --}}
    @if($expandedProposalId === $p->id)
        <div class="space-y-4 border-t border-gray-100 px-4 py-4">
            {{-- Meta --}}
            <div class="grid grid-cols-2 gap-3 text-xs">
                <div>
                    <span class="text-gray-500">Risk:</span>
                    <span class="ml-1 font-medium text-gray-900">{{ $p->risk_level }}</span>
                </div>
                <div>
                    <span class="text-gray-500">Actor:</span>
                    <span class="ml-1 font-medium text-gray-900">
                        {{ $p->actorUser?->name ?? $p->actorAgent?->name ?? 'system' }}
                    </span>
                </div>
                @if($p->expires_at)
                    <div>
                        <span class="text-gray-500">Expires:</span>
                        <span class="ml-1 font-medium text-gray-900">{{ $p->expires_at->diffForHumans() }}</span>
                    </div>
                @endif
                @if($p->decided_at)
                    <div>
                        <span class="text-gray-500">Decided:</span>
                        <span class="ml-1 font-medium text-gray-900">{{ $p->decided_at->diffForHumans() }}</span>
                    </div>
                @endif
            </div>

            {{-- Agent's justification (agent tool calls held by an approval condition) --}}
            @php $justification = $p->payload['justification'] ?? null; @endphp
            @if($p->target_type === \App\Domain\Tool\Services\ToolApprovalGate::TARGET_TYPE && is_string($justification) && trim($justification) !== '')
                <div class="rounded-md border border-gray-200 bg-gray-50 p-2 text-xs">
                    <p class="mb-1 font-semibold text-gray-700">Agent's justification</p>
                    <p class="whitespace-pre-line text-gray-600">{{ $justification }}</p>
                </div>
            @endif

            {{-- Payload --}}
            @if(! empty($p->payload))
                <div>
                    <p class="mb-1 text-xs font-semibold text-gray-700">Proposed action</p>
                    <pre class="max-h-48 overflow-auto rounded-md bg-gray-900 p-3 text-[11px] leading-tight text-gray-100">{{ json_encode($p->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                </div>
            @endif

            {{-- Lineage chain --}}
            @if(! empty($p->lineage))
                <div>
                    <p class="mb-1 text-xs font-semibold text-gray-700">
                        <i class="fa-solid fa-link mr-1 text-gray-400"></i>
                        Lineage chain
                    </p>
                    <ol class="space-y-1.5">
                        @foreach($p->lineage as $step)
                            <li class="flex gap-2 rounded-md border border-gray-100 bg-gray-50 p-2 text-xs">
                                <span class="shrink-0 rounded bg-white px-1.5 py-0.5 font-mono text-[10px] uppercase text-gray-500 ring-1 ring-gray-200">
                                    {{ $step['role'] ?? $step['kind'] ?? 'step' }}
                                </span>
                                <span class="flex-1 text-gray-600">{{ $step['snippet'] ?? '' }}</span>
                            </li>
                        @endforeach
                    </ol>
                </div>
            @endif

            {{-- Decision (if any) --}}
            @if($p->decision_reason)
                <div class="rounded-md border border-gray-200 bg-gray-50 p-2 text-xs">
                    <span class="font-semibold text-gray-700">Reason:</span>
                    <span class="ml-1 text-gray-600">{{ $p->decision_reason }}</span>
                </div>
            @endif

            {{-- Policy decision (idea C: reproducible why, pinned to a policy version) --}}
            @php $policyDecision = $p->rubric_breakdown['policy_decision'] ?? null; @endphp
            @if($policyDecision)
                <div class="rounded-md border border-indigo-100 bg-indigo-50/60 p-3 text-xs">
                    <p class="mb-1 font-semibold text-indigo-900">
                        <i class="fa-solid fa-shield-halved mr-1 text-indigo-500"></i>
                        Policy decision: <span class="uppercase">{{ str_replace('_', ' ', $policyDecision['decision'] ?? '—') }}</span>
                        <span class="ml-1 font-normal text-indigo-700">(effective risk: {{ $policyDecision['effective_risk'] ?? $p->risk_level }})</span>
                    </p>
                    <p class="text-indigo-700">{{ $policyDecision['reason'] ?? '' }}</p>
                    @if($p->agent_policy_version_id && $p->agentPolicyVersion)
                        <p class="mt-1 text-[11px] text-indigo-500">
                            Pinned to
                            <a href="{{ route('policies.show', $p->agentPolicyVersion->agent_policy_id) }}" class="underline hover:text-indigo-700">policy v{{ $p->agentPolicyVersion->version }}</a>
                            — reproducible after the policy changes.
                        </p>
                    @endif
                </div>
            @endif

            {{-- Execution result / error --}}
            @if($p->executed_at)
                <div>
                    <p class="mb-1 text-xs font-semibold text-gray-700">
                        <i class="fa-solid fa-{{ $p->execution_error ? 'triangle-exclamation text-rose-500' : 'circle-check text-emerald-500' }} mr-1"></i>
                        Execution
                        <span class="ml-1 font-normal text-gray-400">{{ $p->executed_at->diffForHumans() }}</span>
                    </p>
                    @if($p->execution_error)
                        <pre class="max-h-32 overflow-auto rounded-md bg-rose-50 p-2 text-[11px] text-rose-700">{{ $p->execution_error }}</pre>
                    @elseif($p->execution_result)
                        <pre class="max-h-48 overflow-auto rounded-md bg-emerald-50 p-2 text-[11px] text-emerald-900">{{ json_encode($p->execution_result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                    @endif
                </div>
            @endif

            {{-- Actions --}}
            @if($status === \App\Domain\Approval\Enums\ActionProposalStatus::Pending && $editingArgumentsProposalId === $p->id)
                <div class="space-y-2 border-t border-gray-100 pt-3">
                    <x-form-textarea wire:model="editedArgumentsJson" label="Arguments the tool will run with" rows="6" mono
                        hint="Edit the values the agent chose. Only parameters of this tool are accepted." />
                    @error('editedArgumentsJson') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                    <div class="flex gap-2">
                        <button wire:click="approveProposalWithEdits" wire:loading.attr="disabled"
                            class="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50">
                            <i class="fa-solid fa-check mr-1"></i>
                            Approve with these arguments
                        </button>
                        <button wire:click="cancelArgumentEdit"
                            class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">
                            Cancel
                        </button>
                    </div>
                </div>
            @elseif($status === \App\Domain\Approval\Enums\ActionProposalStatus::Pending)
                <div class="flex gap-2 border-t border-gray-100 pt-3">
                    <button wire:click="approveProposal('{{ $p->id }}')" wire:loading.attr="disabled"
                        class="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50">
                        <i class="fa-solid fa-check mr-1"></i>
                        Approve
                    </button>
                    @if(app(\App\Domain\Approval\Services\PasskeyStepUp::class)->requiresFor(auth()->user(), $p))
                        <span class="inline-flex items-center gap-1 text-xs text-gray-500">
                            <i class="fa-solid fa-fingerprint"></i>
                            Passkey required
                        </span>
                    @endif
                    @if($p->target_type === \App\Domain\Tool\Services\ToolApprovalGate::TARGET_TYPE)
                        <button wire:click="openArgumentEdit('{{ $p->id }}')" wire:loading.attr="disabled"
                            class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50">
                            <i class="fa-solid fa-pen mr-1"></i>
                            Edit arguments
                        </button>
                    @endif
                    <button wire:click="openProposalReject('{{ $p->id }}')" wire:loading.attr="disabled"
                        class="rounded-lg border border-red-300 bg-red-50 px-3 py-1.5 text-sm font-medium text-red-700 hover:bg-red-100 disabled:cursor-not-allowed disabled:opacity-50">
                        <i class="fa-solid fa-xmark mr-1"></i>
                        Reject
                    </button>
                </div>
            @endif
        </div>
    @endif

    {{-- Inline reject confirmation for this proposal (shown even when collapsed) --}}
    @if($rejectingProposalId === $p->id)
        <div class="border-t border-gray-100 px-4 pb-4 pt-3">
            <div class="rounded-lg border border-red-200 bg-red-50 p-4">
                <p class="text-sm font-medium text-red-800">Reject this action proposal?</p>
                <x-form-textarea wire:model="proposalRejectionReason" rows="2" placeholder="Reason for rejection (required)" autofocus
                    class="mt-2 border-red-300 focus:border-red-500 focus:ring-red-500" />
                <div class="mt-3 flex gap-2">
                    <button wire:click="confirmProposalReject" wire:loading.attr="disabled" class="rounded-lg bg-red-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-50">
                        Confirm Reject
                    </button>
                    <button wire:click="cancelProposalReject" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-50">
                        Cancel
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
