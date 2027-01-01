{{-- The pictures, the choice and the order button. Used by a product, by a landing page and by the first page of a shop for one product. --}}
@php
    $says = $landing->headline ?? $headline ?? null;
    $texts = array_filter([$landing->body ?? $intro ?? null, isset($landing->body) ? null : $product->description], filled(...));
@endphp
<form method="post" action="/basket" @if ($counted) data-ad-goods="{{ json_encode(['id' => (string) $product->id, 'name' => $product->name, 'price' => $card->price / 100], JSON_THROW_ON_ERROR) }}" @endif class="md:wide md:grid md:grid-cols-2 md:gap-14 md:px-14 md:py-10">
    <input type="hidden" name="product" value="{{ $product->id }}">
    @isset($landing)<input type="hidden" name="landing" value="{{ $landing->id }}">@endisset
    @if ($pictures !== [])
        <div class="flex snap-x snap-mandatory overflow-x-auto md:grid md:grid-cols-2 md:content-start md:gap-4 md:overflow-visible">
            @foreach ($pictures as $i => $picture)
                @include('shopfront.parts.picture', ['wide' => $i === 0 ? 50 : 25, 'phone' => 100, 'frame' => 1.0, 'first' => $i === 0, 'alt' => $i === 0 ? $product->name : '',
                    'class' => 'aspect-square w-full shrink-0 snap-start object-cover md:rounded-box '.($i === 0 ? 'md:col-span-2' : '')])
            @endforeach
        </div>
    @endif
    <div class="grid content-start gap-5 px-4 py-4 md:p-0">
        <div>
            @if (filled($says))
                <h1 class="text-h1 font-bold">{{ $says }}</h1>
                <p class="mt-2 text-h3 font-semibold">{{ $product->name }}</p>
            @else
                <h1 class="text-h2 font-semibold md:text-h1">{{ $product->name }}</h1>
            @endif
            <p class="flex flex-wrap items-baseline gap-x-3 text-h2">@include('shopfront.parts.price')</p>
            @if (! isset($landing) && $product->tags->isNotEmpty())
                <p class="mt-1 flex flex-wrap gap-x-4 text-small">
                    @foreach ($product->tags as $tag)<a href="/products?only={{ $tag->id }}" class="inline-flex min-h-11 min-w-11 items-center underline underline-offset-4">{{ $tag->name }}</a>@endforeach
                </p>
            @endif
        </div>
        @include('shopfront.parts.choose')
        @foreach ($texts as $text)
            <p class="max-w-[60ch] whitespace-pre-line text-muted">{{ $text }}</p>
        @endforeach
        <div class="fixed inset-x-0 bottom-0 z-10 border-t border-line bg-page px-4 pt-3 pb-4 md:static md:border-0 md:p-0">
            <p class="mb-2 text-small text-muted">@include('shopfront.parts.delivery')</p>
            @if ($card->out)
                <p class="font-semibold">{{ __('shopfront.all_sold_out') }}</p>
            @else
                <div class="grid grid-cols-[1fr_2fr] gap-2 md:max-w-md">
                    <button class="button button-plain px-2!">{{ __('shopfront.to_bag') }}</button>
                    <button name="now" value="1" class="button">{{ __('shopfront.order') }}</button>
                </div>
            @endif
        </div>
    </div>
</form>
