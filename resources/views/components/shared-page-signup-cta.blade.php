@props(['source'])

@if(auth()->guest() && Route::has('register'))
    <div data-cta-location="{{ $source }}" {{ $attributes->class('rounded-xl border border-gray-200 bg-white p-6 text-center') }}>
        <p class="text-sm text-gray-600">Build and run your own AI agents with {{ config('app.name') }}.</p>
        <a href="{{ route('register', ['utm_source' => $source, 'utm_medium' => 'share', 'utm_campaign' => 'public_share']) }}"
           data-analytics-event="cta_click" data-analytics-label="{{ $source }}"
           class="mt-4 inline-block rounded-lg bg-primary-600 px-4 py-2 text-center text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600">
            Create your own, start free
        </a>
    </div>
@endif
