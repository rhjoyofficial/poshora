@use('App\Support\Money')
@extends('shopfront.shop', ['hidden' => true])

@section('title', __('shopfront.bag').' | '.$shop->name)

@section('content')
<div class="wide max-w-3xl py-6 md:py-10">
    <h1 class="text-h2 font-bold md:text-h1">{{ __('shopfront.bag') }}</h1>
    @if ($full && $quote->lines !== [])<p role="alert" class="mt-4 rounded-box bg-bad-soft px-4 py-3 text-bad">{{ __('shopfront.bag_full', ['most' => App\Modules\Orders\Basket::MOST_LINES]) }}</p>@endif
    @if ($quote->gone)
        <form method="post" action="/basket/tidy" class="mt-4 flex flex-wrap items-center justify-between gap-x-4 rounded-box bg-bad-soft px-4 py-2 text-bad">
            <span>{{ __('shopfront.gone') }}</span>
            <button class="min-h-11 font-semibold underline">{{ __('shopfront.gone_ok') }}</button>
        </form>
    @endif
    @if ($quote->lines === [])
        <p class="mt-4 text-h3">{{ __('shopfront.bag_empty') }}</p>
        <p class="mt-6"><a href="/products" class="button">{{ __('shopfront.see_all') }}</a></p>
    @else
        <ul class="mt-4">
            @foreach ($quote->lines as $line)
                @php($photo = $line->variant->product->photos->first())
                <li class="flex gap-3 border-b border-line py-4">
                    @if ($photo)<img src="{{ $photo->url(320) }}" alt="" width="56" height="70" class="h-[70px] w-14 shrink-0 rounded-box object-cover">@endif
                    <div class="min-w-0 grow">
                        <a href="/product/{{ $line->variant->product_id }}" class="flex min-h-11 items-center font-semibold hover:underline">{{ $line->variant->product->name }}</a>
                        @if ($line->variant->label() !== '')<p class="text-small text-muted">{{ $line->variant->label() }}</p>@endif
                        @if ($line->short())
                            <p class="text-small text-bad">{{ $line->free === 0 ? __('shopfront.now_sold_out') : __('shopfront.only_left', ['count' => $line->free]) }}</p>
                        @endif
                        <form method="post" action="/basket/change" class="mt-1 flex items-center">
                            <input type="hidden" name="variant" value="{{ $line->variant->id }}">
                            <button name="do" value="less" class="-ml-3 grid size-11 shrink-0 place-items-center" aria-label="{{ __('shopfront.less') }}">@include('icons.less')</button>
                            <span class="min-w-8 text-center font-semibold"><span class="sr-only">{{ __('shopfront.pieces') }}</span> {{ $line->quantity }}</span>
                            <button name="do" value="more" class="grid size-11 shrink-0 place-items-center" aria-label="{{ __('shopfront.more') }}">@include('icons.more')</button>
                            <button name="do" value="remove" class="ml-3 min-h-11 min-w-11 text-small underline">{{ __('shopfront.remove') }}</button>
                        </form>
                    </div>
                    <p class="font-semibold whitespace-nowrap">৳ {{ Money::show($line->total()) }}</p>
                </li>
            @endforeach
        </ul>
        <p class="mt-4 flex justify-between text-h3 font-semibold"><span>{{ __('shopfront.goods') }}</span><span>৳ {{ Money::show($quote->subtotal) }}</span></p>
        <p class="text-small text-muted">@include('shopfront.parts.delivery')</p>
        @unless ($quote->hasProblem())
            <p class="mt-6"><a href="/checkout" @if ($counted) data-ad-checkout="{{ json_encode(['value' => $quote->subtotal / 100, 'goods' => array_map(fn ($line) => ['id' => (string) $line->variant->product_id, 'quantity' => $line->quantity, 'price' => $line->total() / $line->quantity / 100], $quote->lines)], JSON_THROW_ON_ERROR) }}" @endif class="button w-full">{{ __('shopfront.order') }}</a></p>
        @endunless
    @endif
</div>
@endsection
