@props(['usage', 'raiseUrl' => null])

@if (! empty($usage))
    <div {{ $attributes }}>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            @foreach ($usage as $row)
                @php($label = $row['period'] === 'daily' ? 'Today' : 'This month')
                <div>
                    <div class="flex items-baseline justify-between gap-2">
                        <p class="text-sm font-medium text-gray-900">{{ $label }}</p>
                        <p class="text-sm text-gray-500">{{ $row['percent'] }}%</p>
                    </div>
                    <p class="text-sm text-gray-700">{{ number_format($row['spent']) }} of {{ number_format($row['cap']) }} credits</p>
                    <div class="mt-1 h-2 w-full overflow-hidden rounded-full bg-gray-100"
                         role="progressbar"
                         aria-label="{{ $label }}: team spend limit used"
                         aria-valuemin="0"
                         aria-valuemax="100"
                         aria-valuenow="{{ min($row['percent'], 100) }}"
                         aria-valuetext="{{ $row['percent'] }}%, {{ number_format($row['spent']) }} of {{ number_format($row['cap']) }} credits">
                        <div @class([
                            'h-full rounded-full',
                            'bg-primary-600' => $row['state'] === 'ok',
                            'bg-amber-500' => $row['state'] === 'warning',
                            'bg-red-600' => $row['state'] === 'reached',
                        ]) style="width: {{ min($row['percent'], 100) }}%"></div>
                    </div>
                    <p class="mt-1 text-xs text-gray-500">Resets {{ \Illuminate\Support\Carbon::parse($row['resets_at'])->utc()->format('j M Y, H:i') }} UTC</p>
                    @if ($row['state'] === 'reached')
                        <p class="mt-1 text-xs font-medium text-red-600">Limit reached. AI calls are paused until the reset or until the limit is raised.</p>
                    @elseif ($row['state'] === 'warning')
                        <p class="mt-1 text-xs font-medium text-amber-700">Close to the limit. AI calls that could go over it are blocked.</p>
                    @endif
                </div>
            @endforeach
        </div>

        @if ($raiseUrl)
            <a href="{{ $raiseUrl }}" class="mt-2 inline-block py-1 text-xs text-primary-600 hover:text-primary-800">Raise limit</a>
        @endif
    </div>
@endif
