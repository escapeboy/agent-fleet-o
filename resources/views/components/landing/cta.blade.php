@props([
    'heading'       => 'Ready to Put Your AI Agents to Work?',
    'subtext'       => 'Free and open source. AGPL-3.0 licensed. No cloud subscription required.',
    'ctaLabel'      => 'Get Started Free',
    'ctaHref'       => null,
    'ctaAnalyticsLabel' => null,
    'secondaryLabel' => 'View on GitHub',
    'secondaryHref'  => 'https://github.com/escapeboy/agent-fleet-o',
])

<section id="cta" class="bg-gradient-to-r from-primary-700 via-primary-600 to-violet-700 py-20 sm:py-28">
    <x-page-container>
    <div class="mx-auto max-w-4xl text-center">
        <h2 class="text-3xl font-bold tracking-tight text-white sm:text-4xl">
            {{ $heading }}
        </h2>
        <p class="mx-auto mt-4 max-w-xl text-lg text-primary-100">
            {{ $subtext }}
        </p>
        <div class="mt-10 flex items-center justify-center gap-x-6">
            <a href="{{ $ctaHref ?? (Route::has('register') ? route('register') : url('/')) }}"
               @if($ctaAnalyticsLabel) data-analytics-event="cta_click" data-analytics-label="{{ $ctaAnalyticsLabel }}" @endif
               class="rounded-lg bg-white px-6 py-3 text-sm font-semibold text-primary-600 shadow-sm transition hover:bg-primary-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white">
                {{ $ctaLabel }}
            </a>
            <a href="{{ $secondaryHref }}"
               class="text-sm font-semibold leading-6 text-white transition hover:text-primary-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
               @if(str_starts_with($secondaryHref, 'http')) target="_blank" rel="noopener noreferrer" @endif>
                {{ $secondaryLabel }} <span aria-hidden="true">&rarr;</span>
            </a>
        </div>
    </div>
    </x-page-container>
</section>
