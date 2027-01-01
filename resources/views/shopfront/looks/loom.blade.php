<section class="{{ $picture ? 'md:grid md:min-h-[min(620px,80dvh)] md:grid-cols-[3fr_2fr]' : '' }}">
    @if ($picture)
        <div class="relative">
            @include('shopfront.parts.picture', ['wide' => 60, 'phone' => 100, 'frame' => 390 / 440, 'wideFrame' => 1.35, 'first' => true, 'class' => 'aspect-[390/440] w-full object-cover md:absolute md:inset-0 md:aspect-auto md:h-full'])
        </div>
    @endif
    <div class="px-4 pt-5 pb-6 md:flex md:flex-col md:justify-end md:bg-brand md:p-14 md:text-on-brand">
        <h1 class="text-h1 font-bold lg:text-[4.25rem] lg:leading-[5rem]">{{ $headline }}</h1>
        <p class="mt-1 text-muted md:mt-4 md:text-h3 md:text-on-brand">@if ($front->intro){{ $front->intro }}@elseif ($front->sells) @include('shopfront.parts.delivery')@endif</p>
        @if ($cards !== [])
            <p class="mt-8 hidden md:block"><a href="/products" class="button bg-page! text-brand!">{{ __('shopfront.see_all') }}</a></p>
        @endif
    </div>
</section>
@if ($cards !== [])
<div class="wide pb-8 md:px-14 md:py-14">
    <div class="weave">
        @foreach ($cards as $card)
            {{-- The same columns as .weave in the style sheet. A picture is not loaded larger than it is shown. --}}
            @include('shopfront.parts.card', [
                'wide' => $loop->iteration % 3 === 1 ? 40 : 26,
                'wideFrame' => $loop->iteration % 3 === 1 ? 560 / 520 : 360 / 380,
                'phone' => match ($loop->iteration % 3) { 1 => $loop->last ? 92 : 55, 2 => 38, default => 92 },
                'frame' => match ($loop->iteration % 3) { 1 => $loop->last ? 358 / 250 : 204 / 260, 2 => 140 / 220, default => 358 / 250 },
            ])
        @endforeach
    </div>
    @if ($more)<p class="mt-8 md:hidden"><a href="{{ $all }}" class="button w-full">{{ __('shopfront.see_all') }}</a></p>@endif
</div>
@endif
