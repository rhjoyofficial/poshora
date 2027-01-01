<div class="wide py-2 pb-6 md:grid md:grid-cols-[2fr_3fr] md:gap-14 md:px-14 md:py-10">
    <section>
        <h1 class="text-h1 font-bold lg:text-[3.75rem] lg:leading-[4.5rem]">{{ $headline }}</h1>
        <div class="mt-4 flex items-start gap-4 md:block">
            @if ($picture)
                @include('shopfront.parts.picture', ['wide' => 35, 'phone' => 45, 'frame' => 170 / 230, 'wideFrame' => 0.8, 'first' => true, 'class' => 'aspect-[170/230] w-[170px] shrink-0 rounded-box object-cover md:aspect-[4/5] md:w-full'])
            @endif
            <p class="text-muted md:mt-4">@if ($front->intro){{ $front->intro }}@elseif ($front->sells) @include('shopfront.parts.delivery')@endif</p>
        </div>
    </section>
    @if ($cards !== [])
    <section class="mt-6 md:mt-0">
        <ul class="border-b border-ink">
            @foreach ($cards as $card)
                <li class="border-t border-ink">
                    <{{ $card->url ? 'a' : 'div' }} @if ($card->url) href="{{ $card->url }}" @endif class="flex items-start justify-between gap-4 py-3.5 hover:underline">
                        <span>
                            <span class="block text-h3 font-semibold">{{ $card->name }}</span>
                            @if ($card->note !== '')<span class="block text-small text-muted">{{ $card->note }}</span>@endif
                        </span>
                        <span class="flex shrink-0 flex-col items-end pt-0.5">@include('shopfront.parts.price')</span>
                    </{{ $card->url ? 'a' : 'div' }}>
                </li>
            @endforeach
        </ul>
        @if ($more)<p class="mt-5"><a href="{{ $all }}" class="button w-full">{{ __('shopfront.see_all') }}</a></p>@endif
    </section>
    @endif
</div>
