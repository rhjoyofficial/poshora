@use('App\Modules\Shopfront\Clock')
@if ($stars->count > 0)
<section id="reviews" aria-labelledby="reviews-title" class="wide pt-10 pb-14 md:px-14 md:pt-16">
    <h2 id="reviews-title" class="text-h2 font-bold">{{ __('shopfront.review.title') }}</h2>
    <p class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1">
        <b class="text-h1 font-bold tabular-nums">{{ number_format($stars->average, 1) }}</b>
        @include('shopfront.parts.stars', ['stars' => $stars->average])
        <span>{{ __('shopfront.review.count', ['count' => $stars->count]) }}</span>
    </p>
    <p class="mt-1 max-w-[60ch] text-small text-muted">{{ __('shopfront.review.real') }}@if ($stars->hidden > 0) {{ __('shopfront.review.hidden', ['count' => $stars->hidden]) }}@endif</p>
    <div class="mt-8 gap-x-12 md:columns-2">
        @foreach ($reviews as $one)
            <article class="mb-9 break-inside-avoid">
                @include('shopfront.parts.stars', ['stars' => $one->stars])
                @if ($one->words)<p class="mt-1 whitespace-pre-line wrap-anywhere">{{ $one->words }}</p>@endif
                @if ($one->photos !== [])
                    <p class="mt-3 flex gap-2">
                        @foreach ($one->photos as $which => $photo)<a href="/review/{{ $one->id }}/{{ $which }}" class="block"><img src="/review/{{ $one->id }}/{{ $which }}" alt="{{ __('shopfront.review.photo_of', ['name' => $one->name]) }}" loading="lazy" width="96" height="96" class="size-24 rounded-box object-cover"></a>@endforeach
                    </p>
                @endif
                <p class="mt-2 text-small text-muted wrap-anywhere"><span class="font-semibold text-ink">{{ $one->name }}</span>, {{ __('shopfront.review.bought', ['at' => Clock::day($one->created_at)]) }}@if ($one->order->state->value === 'returned'). {{ __('shopfront.review.returned') }}@endif</p>
                @if ($one->answer)<div class="mt-3 rounded-box bg-tint px-4 py-3"><p class="text-small font-semibold">{{ __('shopfront.review.shop_says', ['shop' => $shop->name]) }}</p><p class="whitespace-pre-line wrap-anywhere">{{ $one->answer }}</p></div>@endif
            </article>
        @endforeach
    </div>
    @if ($reviews->hasPages())
        <nav aria-label="{{ __('shopfront.review.title') }}" class="flex gap-3">
            @if ($reviews->previousPageUrl())<a rel="prev nofollow" href="{{ $reviews->previousPageUrl() }}" class="button button-plain">{{ __('shopfront.before') }}</a>@endif
            @if ($reviews->nextPageUrl())<a rel="next nofollow" href="{{ $reviews->nextPageUrl() }}" class="button button-plain">{{ __('shopfront.after') }}</a>@endif
        </nav>
    @endif
</section>
@endif
