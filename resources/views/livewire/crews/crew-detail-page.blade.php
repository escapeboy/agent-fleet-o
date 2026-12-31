<div>
    {{-- Flash --}}
    @if(session('message'))
        <div class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-700">{{ session('message') }}</div>
    @endif

    {{-- Header --}}
    <div class="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <div class="flex flex-wrap items-center gap-3">
                <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium
                    {{ $crew->status === \App\Domain\Crew\Enums\CrewStatus::Active ? 'bg-green-100 text-green-700' : ($crew->status === \App\Domain\Crew\Enums\CrewStatus::Draft ? 'bg-yellow-100 text-yellow-700' : 'bg-gray-100 text-gray-700') }}">
                    {{ $crew->status->label() }}
                </span>
                <span class="text-sm text-gray-500">{{ $crew->process_type->label() }} process</span>
            </div>
            @if($crew->description)
                <p class="mt-1 text-sm text-gray-500">{{ $crew->description }}</p>
            @endif
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if($crew->status === \App\Domain\Crew\Enums\CrewStatus::Active)
                <form class="inline" action="{{ route('crews.execute', $crew) }}" method="get" toolname="execute_crew" tooldescription="Start executing this crew">
                <a href="{{ route('crews.execute', $crew) }}"
                    class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700">
                    Execute
                </a>
                </form>
            @endif
            @if($crew->status === \App\Domain\Crew\Enums\CrewStatus::Draft)
                <form class="inline" onsubmit="return false" toolname="activate_crew" tooldescription="Activate this draft crew for execution">
                <button type="button" wire:click="activate" class="rounded-lg bg-green-600 px-4 py-2 text-sm font-medium text-white hover:bg-green-700">
                    Activate
                </button>
                </form>
            @endif
            {{-- Draft already has a dedicated Activate button above; showing the
                 toggle here too would render two identical "Activate" buttons. --}}
            @if($crew->status !== \App\Domain\Crew\Enums\CrewStatus::Draft)
                <button wire:click="toggleStatus" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    {{ $crew->status === \App\Domain\Crew\Enums\CrewStatus::Active ? 'Archive' : 'Activate' }}
                </button>
            @endif
            <button type="button" wire:click="downloadYaml" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                Export YAML
            </button>
            <x-send-to-assistant-button
                :message="'Explain this crew: ' . $crew->name . '. Process: ' . $crew->process_type->label() . '. Status: ' . $crew->status->label() . ($crew->description ? '. ' . $crew->description : '')"
            />
        </div>
    </div>

    {{-- Fix-with-assistant card (renders when a crew task has failed in the last 7d) --}}
    <div class="mb-4">
        <x-fix-with-assistant entity-type="crew" :entity-id="$crew->id" />
    </div>

    {{-- Tabs --}}
    <div class="mb-6 border-b border-gray-200">
        <nav class="-mb-px flex gap-6 overflow-x-auto scrollbar-none">
            @foreach(['overview' => 'Overview', 'executions' => 'Executions', 'settings' => 'Settings'] as $tab => $label)
                <button wire:click="$set('activeTab', '{{ $tab }}')"
                    class="whitespace-nowrap border-b-2 pb-3 text-sm font-medium transition
                        {{ $activeTab === $tab ? 'border-primary-500 text-primary-600' : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700' }}">
                    {{ $label }}
                    @if($tab === 'executions')
                        <span class="ml-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs">{{ $executionCount }}</span>
                    @endif
                </button>
            @endforeach
        </nav>
    </div>

    {{-- Overview Tab --}}
    @if($activeTab === 'overview')
        {{-- View toggle: org chart vs flat list --}}
        <div class="mb-4 flex items-center justify-end">
            <div class="inline-flex rounded-lg border border-gray-200 bg-white p-0.5 text-xs font-medium" role="group">
                <button wire:click="$set('orgChartView', 'chart')"
                    class="rounded-md px-3 py-1.5 transition
                        {{ $orgChartView === 'chart' ? 'bg-primary-600 text-white' : 'text-gray-600 hover:bg-gray-50' }}"
                    data-test="org-chart-toggle-chart">
                    <i class="fa-solid fa-sitemap mr-1"></i>Org chart
                </button>
                <button wire:click="$set('orgChartView', 'list')"
                    class="rounded-md px-3 py-1.5 transition
                        {{ $orgChartView === 'list' ? 'bg-primary-600 text-white' : 'text-gray-600 hover:bg-gray-50' }}"
                    data-test="org-chart-toggle-list">
                    <i class="fa-solid fa-list mr-1"></i>Member list
                </button>
            </div>
        </div>

        @if($orgChartView === 'chart')
            <div @if($hasActiveExecution) wire:poll.5s @endif>
                <x-crew-org-chart :crew="$crew" :members="$members" :active-agent-ids="$activeAgentIds" :summary="$orgChartSummary" />
            </div>
        @else
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            {{-- Coordinator --}}
            <div class="rounded-xl border border-gray-200 bg-white p-6">
                <h3 class="mb-3 text-sm font-semibold uppercase tracking-wider text-gray-500">Coordinator</h3>
                @if($crew->coordinator)
                    <div class="flex items-start gap-3">
                        <div class="flex h-10 w-10 items-center justify-center rounded-lg bg-blue-100 text-blue-600">
                            <i class="fa-solid fa-shield text-lg"></i>
                        </div>
                        <div>
                            <a href="{{ route('agents.show', $crew->coordinator) }}" class="font-medium text-primary-600 hover:text-primary-800">{{ $crew->coordinator->name }}</a>
                            <p class="text-xs text-gray-500">{{ $crew->coordinator->role ?? 'No role' }}</p>
                            <p class="mt-1 text-xs text-gray-400">{{ $crew->coordinator->provider }}/{{ $crew->coordinator->model }}</p>
                        </div>
                    </div>
                @else
                    <p class="text-sm text-gray-400">No coordinator assigned</p>
                @endif
            </div>

            {{-- QA Agent --}}
            <div class="rounded-xl border border-gray-200 bg-white p-6">
                <h3 class="mb-3 text-sm font-semibold uppercase tracking-wider text-gray-500">QA Agent</h3>
                @if($crew->qaAgent)
                    <div class="flex items-start gap-3">
                        <div class="flex h-10 w-10 items-center justify-center rounded-lg bg-purple-100 text-purple-600">
                            <i class="fa-solid fa-circle-check text-lg"></i>
                        </div>
                        <div>
                            <a href="{{ route('agents.show', $crew->qaAgent) }}" class="font-medium text-primary-600 hover:text-primary-800">{{ $crew->qaAgent->name }}</a>
                            <p class="text-xs text-gray-500">{{ $crew->qaAgent->role ?? 'No role' }}</p>
                            <p class="mt-1 text-xs text-gray-400">{{ $crew->qaAgent->provider }}/{{ $crew->qaAgent->model }}</p>
                        </div>
                    </div>
                @else
                    <p class="text-sm text-gray-400">No QA agent assigned</p>
                @endif
            </div>

            {{-- Workers --}}
            <div class="col-span-full rounded-xl border border-gray-200 bg-white p-6">
                <h3 class="mb-3 text-sm font-semibold uppercase tracking-wider text-gray-500">
                    Workers ({{ $members->count() }})
                </h3>
                @if($members->isNotEmpty())
                    <div class="space-y-3">
                        @foreach($members as $member)
                            <div class="rounded-lg border border-gray-100 p-3">
                                {{-- Member header row --}}
                                <div class="flex items-center gap-3">
                                    <div class="flex h-8 w-8 items-center justify-center rounded bg-gray-100 text-xs font-medium text-gray-600">
                                        {{ $member->sort_order + 1 }}
                                    </div>
                                    <div class="flex-1">
                                        <a href="{{ route('agents.show', $member->agent) }}" class="text-sm font-medium text-primary-600 hover:text-primary-800">
                                            {{ $member->agent->name }}
                                        </a>
                                        <span class="ml-2 text-xs text-gray-500">{{ $member->agent->role ?? '' }}</span>
                                    </div>
                                    <span class="text-xs text-gray-400">{{ $member->agent->provider }}/{{ $member->agent->model }}</span>
                                    <button wire:click="startEditMemberPolicy('{{ $member->id }}')"
                                        class="ml-2 text-xs font-medium text-primary-600 hover:text-primary-800">
                                        Edit Constraints
                                    </button>
                                </div>

                                {{-- Effective constraints summary --}}
                                @if($member->tool_allowlist || $member->max_steps !== null || $member->max_credits !== null)
                                    <div class="mt-2 flex flex-wrap gap-2">
                                        @if($member->tool_allowlist)
                                            <span class="inline-flex items-center rounded-full bg-blue-50 px-2 py-0.5 text-xs text-blue-700">
                                                Tools: {{ implode(', ', $member->tool_allowlist) }}
                                            </span>
                                        @endif
                                        @if($member->max_steps !== null)
                                            <span class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-700">
                                                Max steps: {{ $member->max_steps }}
                                            </span>
                                        @endif
                                        @if($member->max_credits !== null)
                                            <span class="inline-flex items-center rounded-full bg-purple-50 px-2 py-0.5 text-xs text-purple-700">
                                                Max credits: {{ $member->max_credits }}
                                            </span>
                                        @endif
                                    </div>
                                @endif

                                {{-- Inline constraint edit form --}}
                                @if($editingMemberId === $member->id)
                                    <div class="mt-3 border-t border-gray-100 pt-3 space-y-3">
                                        <x-form-input wire:model="editMemberToolAllowlist"
                                            label="Tool Allowlist"
                                            hint="Comma-separated tool names. Leave blank for no restriction."
                                            placeholder="e.g. bash, browser_navigate"
                                            :error="$errors->first('editMemberToolAllowlist')" />
                                        <div class="grid grid-cols-2 gap-3">
                                            <x-form-input wire:model="editMemberMaxSteps"
                                                type="number" min="1" max="100"
                                                label="Max Steps"
                                                hint="Leave blank to use agent default"
                                                :error="$errors->first('editMemberMaxSteps')" />
                                            <x-form-input wire:model="editMemberMaxCredits"
                                                type="number" min="1"
                                                label="Max Credits"
                                                hint="Leave blank for no per-member cap"
                                                :error="$errors->first('editMemberMaxCredits')" />
                                        </div>
                                        <div class="flex justify-end gap-2">
                                            <button type="button" wire:click="cancelMemberPolicy"
                                                class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50">Cancel</button>
                                            <button type="button" wire:click="saveMemberPolicy"
                                                class="rounded-lg bg-primary-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-primary-700">Save</button>
                                        </div>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @else
                    <p class="text-sm text-gray-400">No workers — coordinator will execute all tasks itself.</p>
                @endif
            </div>
        </div>
        @endif
    @endif

    {{-- Executions Tab --}}
    @if($activeTab === 'executions')
        <div class="space-y-4">
            @error('rerun')
                {{-- The button can be far down the list, so bring the refusal into view. --}}
                <div role="alert" x-data x-init="$el.scrollIntoView({ block: 'nearest' })"
                    class="rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ $message }}</div>
            @enderror
            @forelse($executions as $execution)
                <div wire:key="run-{{ $execution->id }}" class="rounded-xl border border-gray-200 bg-white p-6" x-data="{ expanded: false }">
                    <div class="flex items-center justify-between gap-3">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-3">
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium
                                    {{ match($execution->status->value) {
                                        'completed' => 'bg-green-100 text-green-700',
                                        'failed', 'terminated' => 'bg-red-100 text-red-700',
                                        'executing', 'planning' => 'bg-blue-100 text-blue-700',
                                        'paused' => 'bg-yellow-100 text-yellow-700',
                                        default => 'bg-gray-100 text-gray-700',
                                    } }}">
                                    {{ $execution->status->label() }}
                                </span>
                                <span class="text-sm text-gray-500">{{ $execution->created_at->diffForHumans() }}</span>
                                {{-- Always in the page: screen readers often miss a live region that arrives with its text. --}}
                                <span role="status" class="sr-only">{{ in_array($execution->id, $pendingQaRuns, true) ? 'Checking quality...' : '' }}</span>
                                @if(in_array($execution->id, $pendingQaRuns, true))
                                    <span wire:poll.5s aria-hidden="true" class="text-xs font-medium text-amber-700">Checking quality...</span>
                                @elseif($execution->quality_score !== null)
                                    <span class="text-sm font-medium {{ $execution->quality_score >= 0.7 ? 'text-green-600' : 'text-yellow-600' }}">
                                        QA: {{ number_format($execution->quality_score * 100) }}%
                                    </span>
                                @elseif(data_get($execution->error_metadata, 'qa_error'))
                                    <span class="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-700"
                                          title="{{ data_get($execution->error_metadata, 'qa_error.message') }}">
                                        QA unavailable
                                    </span>
                                    @if(in_array($execution->id, $retryableQaRuns, true))
                                        <button type="button"
                                            wire:click="retryFinalQa('{{ $execution->id }}')"
                                            wire:confirm="Retry the quality check? Only the quality check runs; no task is repeated. This uses credits."
                                            wire:loading.attr="disabled"
                                            wire:target="retryFinalQa"
                                            aria-label="Retry quality check for run: {{ Str::limit($execution->goal, 60) }}"
                                            class="inline-flex min-h-11 min-w-11 items-center justify-center gap-1 text-xs font-medium text-primary-600 hover:text-primary-800 disabled:opacity-50 sm:min-h-6">
                                            <i wire:loading wire:target="retryFinalQa('{{ $execution->id }}')"
                                                class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i>
                                            Retry quality check
                                        </button>
                                    @endif
                                @endif
                            </div>
                            <p class="mt-1 text-sm text-gray-700">{{ Str::limit($execution->goal, 120) }}</p>
                        </div>
                        <div class="flex flex-wrap items-center justify-end gap-3 text-xs text-gray-400">
                            @if($execution->duration_ms)
                                <span>{{ number_format($execution->duration_ms / 1000, 1) }}s</span>
                            @endif
                            @if($execution->total_cost_credits)
                                <span>{{ $execution->total_cost_credits }} credits</span>
                            @endif
                            <span>{{ $execution->completedTaskCount() }}/{{ $execution->totalTaskCount() }} tasks</span>
                            <button @click="expanded = !expanded" class="text-primary-600 hover:text-primary-800">
                                <span x-text="expanded ? 'Hide' : 'Show'"></span> details
                            </button>
                            <span class="inline-flex items-center gap-2">
                                <span>Report</span>
                                <a href="{{ route('crews.report', ['execution' => $execution->id, 'format' => 'md']) }}"
                                    aria-label="Download run report as Markdown"
                                    class="text-primary-600 hover:text-primary-800">Markdown</a>
                                <a href="{{ route('crews.report', ['execution' => $execution->id, 'format' => 'json']) }}"
                                    aria-label="Download run report as JSON"
                                    class="text-primary-600 hover:text-primary-800">JSON</a>
                            </span>
                            @if($canShare && $execution->status->isTerminal())
                                <button type="button" wire:click="openShare('{{ $execution->id }}')"
                                    class="text-primary-600 hover:text-primary-800">Share</button>
                            @endif
                            @if($canRunAgain && $execution->status->isTerminal())
                                <a href="{{ route('crews.execute', ['crew' => $crew, 'from' => $execution->id]) }}"
                                    aria-label="Run again: {{ Str::limit($execution->goal, 60) }}"
                                    class="text-primary-600 hover:text-primary-800">Run again</a>
                            @endif
                        </div>
                    </div>

                    {{-- Expanded: task list --}}
                    <div x-show="expanded" x-cloak class="mt-4 border-t border-gray-100 pt-4">
                        {{-- The panel polls, so failed runs get it only when a budget stop can now be resumed,
                             or when this user can raise the cap of a run that reached it. --}}
                        @php
                            $showPanel = $execution->status->isActive()
                                || ($execution->stoppedByBudgetBlock()
                                    && \App\Domain\Crew\Actions\ResumeFailedCrewExecutionAction::canResume($execution))
                                || (\App\Domain\Crew\Actions\ResumeFailedCrewExecutionAction::canRaiseCapAndResume($execution)
                                    && \App\Domain\Budget\Services\BudgetCapPermission::canChange(auth()->user(), $execution->team_id));
                        @endphp
                        @if($showPanel)
                            <livewire:crews.crew-execution-panel :execution-id="$execution->id" wire:key="exec-{{ $execution->id }}" wire:poll.2s />
                        @else
                            @foreach($execution->taskExecutions as $task)
                                <div x-data="{ showTaskOutput: false }">
                                    <div class="flex flex-wrap items-center gap-3 border-b border-gray-50 py-2 last:border-0 sm:flex-nowrap">
                                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium
                                            bg-{{ $task->status->color() }}-100 text-{{ $task->status->color() }}-700">
                                            {{ $task->status->label() }}
                                        </span>
                                        <button @click="showTaskOutput = !showTaskOutput" class="min-w-40 flex-1 text-left text-sm text-gray-700 hover:text-gray-900 sm:min-w-0">
                                            {{ $task->title }}
                                        </button>
                                        <span class="text-xs text-gray-400">
                                            {{ $task->agent?->name ?? 'Unassigned' }}
                                            @if($task->duration_ms) &middot; {{ number_format($task->duration_ms / 1000, 1) }}s @endif
                                            @if($task->qa_score) &middot; QA: {{ number_format($task->qa_score * 100) }}% @endif
                                        </span>
                                        @if(isset($rerunnableTasks[$execution->id][$task->id]))
                                            @php
                                                $dependentCount = $rerunnableTasks[$execution->id][$task->id];
                                                $dependentNote = $dependentCount === 0
                                                    ? 'No other task depends on it.'
                                                    : $dependentCount.' dependent '.Str::plural('task', $dependentCount).' will also run.';
                                            @endphp
                                            <button type="button"
                                                wire:click="rerunTask('{{ $execution->id }}', '{{ $task->id }}')"
                                                wire:confirm="Re-run this task? {{ $dependentNote }} The other tasks are kept. This uses credits."
                                                wire:loading.attr="disabled"
                                                wire:target="rerunTask"
                                                aria-label="Re-run task: {{ $task->title }}"
                                                class="ml-auto inline-flex min-h-11 min-w-11 items-center justify-center gap-1 text-xs font-medium text-primary-600 hover:text-primary-800 disabled:opacity-50 sm:ml-0 sm:min-h-6">
                                                <i wire:loading wire:target="rerunTask('{{ $execution->id }}', '{{ $task->id }}')"
                                                    class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i>
                                                Re-run
                                            </button>
                                        @endif
                                    </div>
                                    <x-workdir-changes :changes="$task->workdir_changes" class="ml-8 mb-2" />
                                    @if($task->output)
                                        <div x-show="showTaskOutput" x-cloak class="ml-8 mb-2 rounded bg-gray-50 p-2 prose-output max-h-60 overflow-y-auto">
                                            {!! \App\Domain\Experiment\Services\ArtifactContentResolver::renderAsHtml($task->output, 2000) !!}
                                        </div>
                                    @endif
                                </div>
                            @endforeach

                            {{-- Final Output for completed executions --}}
                            @if($execution->final_output)
                                <div class="mt-3 border-t border-gray-100 pt-3">
                                    <h4 class="mb-2 text-xs font-semibold uppercase tracking-wider text-gray-500">Final Result</h4>
                                    <div class="max-h-96 overflow-y-auto rounded-lg bg-gray-50 p-3 text-sm text-gray-700 prose-output">
                                        {!! \App\Domain\Experiment\Services\ArtifactContentResolver::renderAsHtml($execution->final_output) !!}
                                    </div>
                                </div>
                            @endif

                            {{-- Artifacts --}}
                            @if($execution->artifacts->isNotEmpty())
                                <div class="mt-3 border-t border-gray-100 pt-3">
                                    <livewire:experiments.artifact-list :artifact-owner="$execution" wire:key="detail-artifacts-{{ $execution->id }}" />
                                </div>
                            @endif
                        @endif

                        @if(! $showPanel)
                            {{-- A budget-stopped run can still carry the exception of an earlier, resumed failure. --}}
                            @if(! $execution->stoppedByBudgetBlock()
                                && (data_get($execution->error_metadata, 'error_class') || data_get($execution->error_metadata, 'error_message')))
                                <div class="mt-3">
                                    <x-error-badge :metadata="$execution->error_metadata" />
                                </div>
                            @elseif($execution->error_message)
                                <div class="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-700">
                                    {{ $execution->error_message }}
                                </div>
                            @endif
                        @endif
                    </div>
                </div>
            @empty
                <div class="rounded-xl border border-gray-200 bg-white p-12 text-center text-sm text-gray-400">
                    No executions yet.
                    @if($crew->status === \App\Domain\Crew\Enums\CrewStatus::Active)
                        <a href="{{ route('crews.execute', $crew) }}" class="text-primary-600 hover:underline">Launch one now</a>.
                    @endif
                </div>
            @endforelse

            @if($executions->hasPages())
                <div class="mt-4">
                    {{ $executions->links() }}
                </div>
            @endif
        </div>
    @endif

    {{-- Settings Tab --}}
    @if($activeTab === 'settings')
        @if($editing)
            <form wire:submit="save" class="space-y-6">
                <div class="rounded-xl border border-gray-200 bg-white p-6 space-y-4">
                    <x-form-input wire:model="editName" label="Name" :error="$errors->first('editName')" />
                    <x-form-textarea wire:model="editDescription" label="Description" />

                    <x-form-select wire:model="editProcessType" label="Process Type" :error="$errors->first('editProcessType')">
                        @foreach($processTypes as $pt)
                            <option value="{{ $pt->value }}">{{ $pt->label() }}</option>
                        @endforeach
                    </x-form-select>

                    <x-form-select wire:model="editCoordinatorId" label="Coordinator" :error="$errors->first('editCoordinatorId')">
                        @foreach($agents as $agent)
                            <option value="{{ $agent->id }}">{{ $agent->name }}</option>
                        @endforeach
                    </x-form-select>

                    <x-form-select wire:model="editQaId" label="QA Agent" :error="$errors->first('editQaId')">
                        @foreach($agents as $agent)
                            <option value="{{ $agent->id }}">{{ $agent->name }}</option>
                        @endforeach
                    </x-form-select>

                    <div>
                        <label class="mb-1 block text-sm font-medium text-gray-700">Workers</label>
                        <div class="space-y-2">
                        @foreach($agents as $agent)
                            @if($agent->id !== $editCoordinatorId && $agent->id !== $editQaId)
                                <div class="rounded-lg border transition
                                    {{ in_array($agent->id, $editWorkerIds) ? 'border-primary-400 bg-primary-50' : 'border-gray-200' }}">
                                    <label class="flex cursor-pointer items-center gap-2 p-2">
                                        <input type="checkbox" wire:click="toggleWorker('{{ $agent->id }}')"
                                            {{ in_array($agent->id, $editWorkerIds) ? 'checked' : '' }}
                                            class="h-4 w-4 rounded border-gray-300 text-primary-600">
                                        <span class="text-sm text-gray-700">{{ $agent->name }}</span>
                                    </label>
                                    {{-- Constraint fields shown when worker is selected --}}
                                    @if(in_array($agent->id, $editWorkerIds))
                                        <div class="border-t border-primary-200 bg-white px-3 pb-2 pt-2 space-y-2">
                                            <x-form-input
                                                wire:model="editWorkerConstraints.{{ $agent->id }}.tool_allowlist"
                                                label="Tool Allowlist"
                                                placeholder="bash, browser_navigate"
                                                hint="Comma-separated. Blank = unrestricted."
                                                :compact="true" />
                                            <div class="grid grid-cols-2 gap-2">
                                                <x-form-input
                                                    wire:model="editWorkerConstraints.{{ $agent->id }}.max_steps"
                                                    type="number" min="1" max="100"
                                                    label="Max Steps"
                                                    hint="Blank = default"
                                                    :compact="true" />
                                                <x-form-input
                                                    wire:model="editWorkerConstraints.{{ $agent->id }}.max_credits"
                                                    type="number" min="1"
                                                    label="Max Credits"
                                                    hint="Blank = no cap"
                                                    :compact="true" />
                                            </div>
                                        </div>
                                    @endif
                                </div>
                            @endif
                        @endforeach
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <x-form-input wire:model="editMaxIterations" type="number" label="Max Retries" min="1" max="10" :error="$errors->first('editMaxIterations')" />
                        <x-form-input wire:model="editQualityThreshold" type="number" label="Quality Threshold" min="0" max="1" step="0.05" :error="$errors->first('editQualityThreshold')" />
                        <x-form-input wire:model="editMaxCreditsPerRun" type="number" label="Max Credits per Run" min="1" hint="Leave empty for no per-run cap" :error="$errors->first('editMaxCreditsPerRun')" />
                    </div>
                </div>

                <div class="flex items-center justify-end gap-3">
                    <button type="button" wire:click="cancelEdit" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="submit" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700">Save Changes</button>
                </div>
            </form>
        @else
            <div class="rounded-xl border border-gray-200 bg-white p-6">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="text-sm font-semibold uppercase tracking-wider text-gray-500">Configuration</h3>
                    <button wire:click="startEdit" class="text-sm font-medium text-primary-600 hover:text-primary-800">Edit</button>
                </div>

                <dl class="grid grid-cols-2 gap-4 text-sm">
                    <div>
                        <dt class="text-gray-500">Process Type</dt>
                        <dd class="font-medium text-gray-900">{{ $crew->process_type->label() }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500">Status</dt>
                        <dd class="font-medium text-gray-900">{{ $crew->status->label() }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500">Max Task Retries</dt>
                        <dd class="font-medium text-gray-900">{{ $crew->max_task_iterations }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500">Max Credits per Run</dt>
                        <dd class="font-medium text-gray-900">{{ $crew->max_credits_per_run ? number_format($crew->max_credits_per_run) : 'No limit' }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500">Quality Threshold</dt>
                        <dd class="font-medium text-gray-900">{{ number_format($crew->quality_threshold * 100) }}%</dd>
                    </div>
                </dl>

                <div class="mt-6 border-t border-gray-200 pt-4">
                    <button wire:click="deleteCrew"
                        wire:confirm="Are you sure you want to delete this crew?"
                        class="text-sm font-medium text-red-600 hover:text-red-800">
                        Delete Crew
                    </button>
                </div>
            </div>
        @endif
    @endif

    {{-- Public link to one run's report --}}
    @if($shareRun)
        <x-modal id="crew-run-share-modal" title="Share run report" max-width="lg" on-close="$wire.closeShare()">
            <p class="mb-4 text-sm text-gray-500">Anyone with the link can read the goal, task outputs, QA feedback and final result. No sign-in is needed.</p>

            @error('share')
                <div role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ $message }}</div>
            @enderror

            @if($shareRun->isShared())
                <div class="mb-4" x-data="{ copied: false }">
                    <label for="share-url" class="mb-1 block text-sm font-medium text-gray-700">Public link</label>
                    <div class="flex gap-2">
                        <input id="share-url" x-ref="url" type="text" readonly
                            value="{{ route('crews.share', $shareRun->share_token) }}"
                            class="min-w-0 flex-1 rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-700">
                        <button type="button"
                            x-on:click="navigator.clipboard.writeText($refs.url.value); copied = true; setTimeout(() => copied = false, 2000)"
                            class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                            <span x-text="copied ? 'Copied' : 'Copy'">Copy</span>
                        </button>
                    </div>
                    <p class="mt-1 text-xs text-gray-500">
                        Expires on {{ $shareRun->share_expires_at->toFormattedDateString() }}.
                        Credits are {{ ($shareRun->share_config['show_costs'] ?? false) ? 'shown' : 'hidden' }}.
                    </p>
                </div>
            @endif

            <div class="grid grid-cols-1 items-end gap-4 sm:grid-cols-2">
                <x-form-select wire:model="shareExpiresInDays" label="Link expires after" :error="$errors->first('shareExpiresInDays')">
                    <option value="7">7 days</option>
                    <option value="30">30 days</option>
                    <option value="90">90 days</option>
                </x-form-select>
                <label class="flex min-h-10 items-center gap-2 text-sm text-gray-700">
                    <input type="checkbox" wire:model="shareShowCosts" class="rounded border-gray-300 text-primary-600">
                    Show credits
                </label>
            </div>

            @if($shareRun->isShared())
                <p class="mt-4 text-xs text-gray-500">When you create a new link, the old link stops working.</p>
            @endif

            <div class="mt-4 flex flex-wrap items-center justify-end gap-3">
                @if($shareRun->share_token)
                    <button type="button" wire:click="revokeShareLink"
                        wire:confirm="Revoke this link? People who have it can no longer open the report."
                        class="mr-auto text-sm font-medium text-red-600 hover:text-red-800">Revoke</button>
                @endif
                <button type="button" wire:click="createShareLink" wire:loading.attr="disabled" wire:target="createShareLink"
                    class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
                    {{ $shareRun->isShared() ? 'Create new link' : 'Create link' }}
                </button>
            </div>
        </x-modal>
    @endif

    {{-- Plugin extension point: inject custom content into crew detail --}}
    @stack('fleet.crew.detail')
</div>
