<div class="mt-6 border-t border-(--color-theme-border) pt-4">
    <h3 class="mb-2 text-sm font-semibold text-(--color-on-surface)">Channels</h3>

    @if(! collect($channels)->contains('ready', true))
        <p role="alert" class="mb-3 rounded-lg border border-yellow-300 bg-yellow-50 p-3 text-sm text-yellow-800">
            No channel will receive approvals. Turning this on sends nothing until you connect one.
        </p>
    @endif

    @if($channels !== [])
        <div class="space-y-3">
            @foreach($channels as $channel)
                <div wire:key="approval-chat-{{ $channel['channel'] }}" class="rounded-lg border border-(--color-theme-border) p-3">
                    <div class="flex items-center justify-between">
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-2">
                                <a href="{{ route('outbound.'.$channel['channel']) }}" class="font-medium text-primary-600 hover:underline">{{ $channel['label'] }}</a>
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $channel['ready'] ? 'bg-green-100 text-green-700' : 'bg-yellow-100 text-yellow-800' }}">
                                    {{ $channel['ready'] ? 'Ready' : 'Setup incomplete' }}
                                </span>
                            </div>
                            <p class="mt-0.5 break-words text-sm {{ $channel['last_status'] === 'failed' ? 'text-red-600' : 'text-(--color-on-surface-muted)' }}">
                                @if($channel['last_status'] === 'failed')
                                    Last message failed {{ $channel['last_at']?->diffForHumans() }}: {{ $channel['last_error'] }}
                                @elseif($channel['last_status'] === 'succeeded')
                                    Last message sent {{ $channel['last_at']?->diffForHumans() }}
                                @else
                                    No messages sent yet
                                @endif
                            </p>
                        </div>
                        @if($canSend && $channel['ready'])
                            <button type="button" wire:click="sendTest('{{ $channel['channel'] }}')" wire:loading.attr="disabled" wire:target="sendTest('{{ $channel['channel'] }}')" class="ml-4 text-sm text-blue-600 hover:text-blue-700 disabled:opacity-50">
                                <span wire:loading.remove wire:target="sendTest('{{ $channel['channel'] }}')">Send test message</span>
                                <span wire:loading wire:target="sendTest('{{ $channel['channel'] }}')">Sending...</span>
                            </button>
                        @endif
                    </div>
                    @if(($testResult['channel'] ?? null) === $channel['channel'])
                        <p role="status" class="mt-2 text-sm {{ $testResult['ok'] ? 'text-green-600' : 'text-red-600' }}">
                            {{ $testResult['message'] }}
                        </p>
                    @endif
                </div>
            @endforeach
        </div>

        <p class="mt-3 text-xs text-(--color-on-surface-muted)">
            The last result includes test messages. Success means the chat service accepted the message, not that someone read it.
            WhatsApp free text only reaches numbers that wrote to you in the last 24 hours.
        </p>
    @endif
</div>
