<div class="mb-4 rounded-xl border border-gray-200 bg-white p-4">
    <h3 class="text-sm font-semibold text-gray-900">Argument rules</h3>
    <p class="max-w-3xl text-xs text-gray-500">
        Rules are checked against a call's arguments, in order. The first matching enforcing rule wins. Log-only rules
        never affect the outcome. A rule applies to every function of the tool that has an argument with that name.
    </p>

    @if($tools->isEmpty())
        <p class="mt-3 text-sm text-gray-400">Attach a tool to add rules.</p>
    @else
        <div class="mt-3 grid gap-4 md:grid-cols-2 lg:grid-cols-3">
            <x-form-select wire:model.live="selectedToolId" label="Tool" :error="$errors->first('selectedToolId')" compact>
                @foreach($tools as $tool)
                    <option value="{{ $tool->id }}">
                        {{ $tool->name }} ({{ count(is_array($tool->pivot->approval_conditions) ? $tool->pivot->approval_conditions : []) }} rules)
                    </option>
                @endforeach
            </x-form-select>
        </div>

        @if($errors->has('ruleConflict'))
            <p role="alert" class="mt-3 text-sm text-red-600">{{ $errors->first('ruleConflict') }}</p>
        @endif

        @if($selected)
            @if($mode === \App\Domain\Tool\Enums\ToolApprovalMode::Ask)
                <p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">Every call to this tool already needs approval, so these rules have no effect.</p>
            @elseif($mode === \App\Domain\Tool\Enums\ToolApprovalMode::Deny)
                <p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">The agent never gets this tool, so these rules have no effect.</p>
            @endif
            @if(! $canRun)
                <p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">This agent cannot run with its current model or data classification settings, so these rules have no effect.</p>
            @elseif(! $enforced)
                <p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">This agent runs on a local CLI or bridge provider. These rules are not enforced there.</p>
            @endif

            @if($savedRules === [])
                <p class="mt-3 text-sm text-gray-400">No rules for this tool.</p>
            @else
                <ol class="mt-3 divide-y divide-gray-100 rounded-lg border border-gray-200">
                    @foreach($savedRules as $index => $rule)
                        @php
                            $rule = is_array($rule) ? $rule : [];
                            $value = $rule['value'] ?? null;
                        @endphp
                        <li wire:key="tool-rule-{{ $selectedToolId }}-{{ $index }}" class="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                            <div class="min-w-0 text-sm text-gray-700">
                                <span class="text-gray-400">{{ $index + 1 }}.</span>
                                <span class="break-all font-mono">
                                    {{ $rule['arg'] ?? '' }}
                                    @if(! empty($rule['transform'])) ({{ $rule['transform'] }}) @endif
                                    {{ $rule['op'] ?? '' }}
                                    {{ is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}
                                </span>
                                <span class="ml-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600">{{ $rule['action'] ?? 'block' }}</span>
                                @if(! empty($rule['reason']))
                                    <span class="block text-xs text-gray-500">{{ $rule['reason'] }}</span>
                                @endif
                            </div>
                            @if($canEdit)
                                <div class="flex items-center gap-1">
                                    <button type="button" wire:click="moveUp({{ $index }})" @disabled($loop->first)
                                        aria-label="Move rule {{ $index + 1 }} up"
                                        class="rounded p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-600 disabled:opacity-30">
                                        <i class="fa-solid fa-arrow-up text-sm" aria-hidden="true"></i>
                                    </button>
                                    <button type="button" wire:click="moveDown({{ $index }})" @disabled($loop->last)
                                        aria-label="Move rule {{ $index + 1 }} down"
                                        class="rounded p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-600 disabled:opacity-30">
                                        <i class="fa-solid fa-arrow-down text-sm" aria-hidden="true"></i>
                                    </button>
                                    <button type="button" wire:click="startEdit({{ $index }})"
                                        aria-label="Edit rule {{ $index + 1 }}"
                                        class="rounded p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-600">
                                        <i class="fa-solid fa-pen text-sm" aria-hidden="true"></i>
                                    </button>
                                    <button type="button" wire:click="removeRule({{ $index }})" wire:confirm="Remove this rule?"
                                        aria-label="Remove rule {{ $index + 1 }}"
                                        class="rounded p-1.5 text-gray-400 hover:bg-gray-100 hover:text-red-600">
                                        <i class="fa-solid fa-trash text-sm" aria-hidden="true"></i>
                                    </button>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ol>
            @endif

            @if($canEdit)
                @if($formOpen)
                    <form wire:submit="save" class="mt-3 rounded-lg border border-gray-200 bg-gray-50 p-3">
                        <h4 class="mb-2 text-sm font-medium text-gray-900">{{ $editingIndex === null ? 'New rule' : 'Edit rule '.($editingIndex + 1) }}</h4>
                        <div class="grid items-start gap-3 md:grid-cols-3">
                            <x-form-input wire:model="ruleArg" label="Argument" maxlength="100" :error="$errors->first('ruleArg')" compact />
                            <x-form-select wire:model="ruleTransform" label="Transform" :error="$errors->first('ruleTransform')" compact>
                                <option value="">None</option>
                                @foreach(\App\Domain\Agent\Support\AgentToolApprovalRuleValidator::TRANSFORMS as $transform)
                                    <option value="{{ $transform }}">{{ $transform }}</option>
                                @endforeach
                            </x-form-select>
                            <x-form-select wire:model.live="ruleOp" label="Operator" :error="$errors->first('ruleOp')" compact>
                                @foreach(\App\Domain\Agent\Support\AgentToolApprovalRuleValidator::OPS as $op)
                                    <option value="{{ $op }}">{{ $op }}</option>
                                @endforeach
                            </x-form-select>
                            @if($ruleOp === 'domain_not_in')
                                <x-form-textarea wire:model="ruleValue" label="Allowed domains" rows="2" hint="Separate with commas or new lines." :error="$errors->first('ruleValue')" />
                            @else
                                <x-form-input wire:model="ruleValue" label="Value" :error="$errors->first('ruleValue')" compact />
                            @endif
                            <x-form-select wire:model="ruleAction" label="Action" :error="$errors->first('ruleAction')" compact>
                                @foreach(\App\Domain\Agent\Support\AgentToolApprovalRuleValidator::ACTIONS as $action)
                                    <option value="{{ $action }}">{{ $action }}</option>
                                @endforeach
                            </x-form-select>
                            <x-form-input wire:model="ruleReason" label="Reason (optional)" maxlength="300" :error="$errors->first('ruleReason')" compact />
                        </div>
                        @if($errors->has('ruleForm'))
                            <p role="alert" class="mt-2 text-xs text-red-600">{{ $errors->first('ruleForm') }}</p>
                        @endif
                        <div class="mt-3 flex justify-end gap-2">
                            <button type="button" wire:click="cancel" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-100">Cancel</button>
                            <button type="submit" wire:loading.attr="disabled" wire:target="save" class="rounded-lg bg-primary-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">Save rule</button>
                        </div>
                    </form>
                @elseif(count($savedRules) < \App\Domain\Agent\Support\AgentToolApprovalRuleValidator::MAX_RULES)
                    <button type="button" wire:click="startAdd" class="mt-3 rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">Add rule</button>
                @endif

                <div class="mt-4 max-w-3xl">
                    <x-form-textarea wire:model="testInput" label="Test arguments" rows="3" mono
                        placeholder='{"amount": 100}'
                        hint="Uses the saved rules. No tool runs and nothing is stored."
                        :error="$errors->first('testInput')" />
                    <button type="button" wire:click="testRules" class="mt-2 rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">Test rules</button>

                    @if($testResult !== null)
                        @php
                            $rulesApply = $enforced && $mode === \App\Domain\Tool\Enums\ToolApprovalMode::Auto;
                        @endphp
                        <div role="status" class="mt-2 space-y-1 text-sm text-gray-700">
                            @if($testResult['logOnly'] !== null)
                                <p>Log only: rule {{ $testResult['logOnly'] }} {{ $rulesApply ? 'would record a match.' : 'matches.' }}</p>
                            @endif
                            @if($testResult['number'] !== null)
                                <p class="font-medium">
                                    @if(! $rulesApply)
                                        Rule {{ $testResult['number'] }} ({{ $testResult['action'] }}) matches.
                                    @elseif($testResult['action'] === 'require_approval')
                                        Rule {{ $testResult['number'] }} would hold the call for approval.
                                    @elseif($testResult['action'] === 'require_justification')
                                        Rule {{ $testResult['number'] }} would let the call run only with a written justification.
                                    @else
                                        Rule {{ $testResult['number'] }} would block the call.
                                    @endif
                                </p>
                                <p class="text-xs text-gray-500">{{ $testResult['reason'] }}</p>
                            @elseif($rulesApply)
                                <p class="font-medium">No rule would stop this call. It would run.</p>
                            @else
                                <p>No enforcing rule matched.</p>
                            @endif
                            @if($mode !== \App\Domain\Tool\Enums\ToolApprovalMode::Auto)
                                <p>The tool's mode decides the outcome, not the rules.</p>
                            @elseif(! $enforced)
                                <p>The rules have no effect on this agent's calls. See the notice above.</p>
                            @endif
                        </div>
                    @endif
                </div>
            @endif
        @endif
    @endif
</div>
