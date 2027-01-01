@use('App\Support\Money')
@extends('shopfront.shop')

@section('title', __('shopfront.order_number', ['number' => $order->number]).' | '.$shop->name)

@section('content')
<div class="wide max-w-3xl pt-6 pb-8 md:py-10">
    <h1 class="text-h1 font-bold">{{ __("shopfront.track.titles.{$order->state->value}") }}</h1>
    <p class="mt-1 text-muted">{{ __('shopfront.order_number', ['number' => $order->number]) }}</p>
    @if (Lang::has("shopfront.track.after.{$order->state->value}"))
        <p class="mt-5">@foreach (__("shopfront.track.after.{$order->state->value}") as $line){{ $line.__('shopfront.stop') }} @endforeach</p>
    @endif
    @if ($due > 0)<p class="mt-5 font-semibold">{{ __('shopfront.bkash.asked', ['amount' => Money::show($due)]) }} {{ __('shopfront.bkash.asked_where') }}</p>@endif
    @if ($order->state->isUnderWay() && $order->toCollect() > $due)
        <p class="mt-5 flex items-center justify-between gap-3 rounded-box bg-tint px-4 py-5 text-h3 font-semibold"><span>{{ __('shopfront.track.pay') }}</span><span class="whitespace-nowrap">৳ {{ Money::show($order->toCollect() - $due) }}</span></p>
    @endif
    <p class="mt-6"><a href="/thanks/order" class="button w-full md:w-auto">{{ __('shopfront.to_order') }}</a></p>
    <p class="mt-2 text-small text-muted">{{ __('shopfront.to_order_hint') }}</p>
</div>
@endsection
