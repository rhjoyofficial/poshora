@use('App\Support\Money')
@extends('shopfront.shop')

@section('title', __('shopfront.order_number', ['number' => $order->number]).' | '.$shop->name)

@section('content')
<div class="wide max-w-3xl pt-2 pb-8 md:py-10">
    <h1 class="text-h1 font-bold">{{ __('shopfront.track.title') }}</h1>
    {{-- First name and area only: this link may be passed on. --}}
    <p class="mt-1 text-muted">{{ __('shopfront.track.for', ['number' => $order->number, 'name' => Str::before($order->name, ' '), 'area' => __("shopfront.area.$order->area")]) }}</p>
    <ol class="mt-6 grid gap-5">
        @foreach ($order->events as $event)
            <li class="flex gap-3.5">
                <span class="mt-1.5 grid size-7 shrink-0 place-items-center rounded-box bg-brand text-on-brand [&_svg]:size-4">@include('icons.check')</span>
                <span><span class="block font-semibold">{{ __("shopfront.event.$event->kind") }}</span><span class="block text-small text-muted">{{ App\Modules\Shopfront\Clock::show($event->created_at) }}</span></span>
            </li>
        @endforeach
        <li class="flex gap-3.5">
            <span class="mt-1.5 size-7 shrink-0 rounded-box bg-tint"></span>
            <span><span class="block text-muted">{{ __('shopfront.track.next') }}</span><span class="block text-small text-muted">{{ __('shopfront.track.next_help') }}</span></span>
        </li>
    </ol>
    <p class="mt-6 flex items-center justify-between gap-3 rounded-box bg-tint px-4 py-5 text-h3 font-semibold"><span>{{ __('shopfront.track.pay') }}</span><span class="whitespace-nowrap">৳ {{ Money::show($order->total) }}</span></p>
    <ul class="mt-4">
        @foreach ($order->lines as $line)
            <li class="flex justify-between gap-3 py-1"><span>{{ implode(', ', array_filter([$line->name, $line->label])) }} x {{ $line->quantity }}</span><span class="whitespace-nowrap">{{ Money::show($line->price * $line->quantity) }}</span></li>
        @endforeach
        @if ($order->discount > 0)<li class="flex justify-between gap-3 py-1"><span>{{ __('shopfront.discount', ['code' => $order->coupon_code]) }}</span><span class="whitespace-nowrap">- {{ Money::show($order->discount) }}</span></li>@endif
        <li class="flex justify-between gap-3 py-1"><span>{{ __('shopfront.delivery') }}</span><span class="whitespace-nowrap">{{ $order->delivery === 0 ? __('shopfront.free') : Money::show($order->delivery) }}</span></li>
    </ul>
    <p class="mt-4 text-small text-muted">{{ __('shopfront.track.link') }}</p>
    @if ($front->shown('phone'))
        <p class="mt-6"><a href="tel:{{ $front->shown('phone') }}" class="button w-full md:w-auto">@include('icons.phone') {{ __('shopfront.call') }}</a></p>
    @endif
</div>
@endsection
