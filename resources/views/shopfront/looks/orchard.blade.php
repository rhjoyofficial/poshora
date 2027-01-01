<section class="md:grid md:grid-cols-2">
    <div class="top px-4 pt-2 pb-6 md:flex md:flex-col md:justify-center md:p-14">
        <h1 class="text-h1 font-bold lg:text-[3.75rem] lg:leading-[4.5rem]">{{ $headline }}</h1>
        @if ($front->intro)<p class="mt-2 md:text-h3">{{ $front->intro }}</p>@endif
    </div>
    @if ($picture)
        @include('shopfront.parts.picture', ['wide' => 50, 'phone' => 100, 'frame' => 390 / 360, 'wideFrame' => 1.25, 'first' => true, 'class' => 'aspect-[390/360] w-full object-cover md:max-h-[560px]'])
    @endif
</section>
@if ($cards !== [])
<div class="wide grid gap-10 py-6 md:grid-cols-2 md:px-14 md:py-14">
    @if ($first)
        <form method="post" action="/basket" @if ($counted) data-ad-goods="{{ json_encode(['id' => (string) $first->id, 'name' => $first->name, 'price' => $cards[0]->price / 100], JSON_THROW_ON_ERROR) }}" @endif class="grid content-start gap-3">
            <input type="hidden" name="product" value="{{ $first->id }}">
            @if ($front->picture && $cards[0]->picture)
                @include('shopfront.parts.picture', ['picture' => $cards[0]->picture, 'wide' => 45, 'phone' => 100, 'frame' => 0.8, 'first' => false, 'class' => 'aspect-[4/5] w-full rounded-box object-cover'])
            @endif
            <h2 class="text-h2 font-semibold"><a href="/product/{{ $first->id }}" class="hover:underline">{{ $first->name }}</a></h2>
            <p class="flex flex-wrap items-baseline gap-x-2 text-h3">@include('shopfront.parts.price', ['card' => $cards[0]])</p>
            @include('shopfront.parts.choose', ['product' => $first])
            @unless ($cards[0]->out)<button name="now" value="1" class="button w-full">{{ __('shopfront.order') }}</button>@endunless
            <p class="text-muted">@include('shopfront.parts.delivery')</p>
        </form>
    @endif
    <div class="grid grid-cols-2 content-start gap-x-4 gap-y-6">
        @foreach (array_slice($cards, $first ? 1 : 0) as $card)
            @include('shopfront.parts.card', ['wide' => 22, 'phone' => 46, 'frame' => null])
        @endforeach
    </div>
    @if ($more)<p class="md:col-span-2"><a href="{{ $all }}" class="button button-plain w-full md:w-auto">{{ __('shopfront.see_all') }}</a></p>@endif
</div>
@endif
