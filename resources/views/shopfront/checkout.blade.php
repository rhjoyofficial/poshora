@use('App\Support\Money')
@extends('shopfront.shop', ['form' => 'checkout'])

@section('title', __('shopfront.checkout').' | '.$shop->name)

@php
    $quotes = ['dhaka' => $dhaka, 'outside' => $outside];
    $wrong = array_key_first(array_diff_key($problems, ['top' => 1]));
@endphp

@section('content')
<form id="checkout" method="post" action="/checkout" novalidate class="group wide max-w-3xl pt-2 md:py-10">
    {{-- Enter in a text field presses the first button of a form, and that must be "send". --}}
    <button class="hidden" tabindex="-1" aria-hidden="true"></button>
    <input type="hidden" name="key" value="{{ $typed['key'] }}">
    <input type="hidden" name="seen_dhaka" value="{{ $dhaka->total() }}">
    <input type="hidden" name="seen_outside" value="{{ $outside->total() }}">
    <input type="hidden" name="seen_code" value="{{ $dhaka->coupon?->code }}">
    <h1 class="flex items-center gap-1 text-h3 font-semibold md:text-h2"><a href="/basket" class="-ml-2.5 grid size-11 place-items-center" aria-label="{{ __('shopfront.back_to_bag') }}">@include('icons.back')</a>{{ __('shopfront.checkout') }}</h1>
    @isset($problems['top'])<p role="alert" class="my-2 rounded-box bg-bad-soft px-4 py-3 text-bad">{{ $problems['top'] }}</p>@endisset
    <ul class="mb-4">
        @foreach ($dhaka->lines as $line)
            @php($photo = $line->variant->product->photos->first())
            <li class="flex items-center gap-3 py-2">
                @if ($photo)<img src="{{ $photo->url(320) }}" alt="" width="56" height="70" class="h-[70px] w-14 shrink-0 rounded-box object-cover">@endif
                <span class="min-w-0 grow">
                    <span class="block font-semibold">{{ implode(', ', array_filter([$line->variant->product->name, $line->variant->label()])) }}</span>
                    <span class="block text-small text-muted">{{ __('shopfront.count', ['count' => $line->quantity]) }}</span>
                </span>
                <span class="font-semibold whitespace-nowrap">{{ Money::show($line->total()) }}</span>
            </li>
        @endforeach
    </ul>
    <div class="grid gap-5">
        @include('shopfront.parts.field', ['name' => 'name', 'complete' => 'name', 'most' => 80, 'help' => __('shopfront.name_help')])
        <div>
            @if ($front->keep_unfinished)<p id="keep" class="mb-3 text-small text-muted">{{ __('shopfront.keep_notice') }}</p>@endif
            @include('shopfront.parts.field', ['name' => 'phone', 'type' => 'tel', 'complete' => 'tel', 'most' => 30, 'keep' => $front->keep_unfinished])
            @if ($front->ask_phone2) @include('shopfront.parts.field', ['name' => 'phone2', 'type' => 'tel', 'complete' => 'off', 'most' => 30]) @endif
        </div>
        @include('shopfront.parts.field', ['name' => 'address', 'complete' => 'street-address', 'most' => 300, 'help' => __('shopfront.address_help')])
        <fieldset @isset($problems['area']) aria-describedby="area-problem" @endisset>
            <legend class="mb-1.5 text-small font-semibold">{{ __('shopfront.field.area') }}</legend>
            <div class="grid gap-2 md:grid-cols-2">
                @foreach ($quotes as $area => $quote)
                    <label class="choice">
                        <input type="radio" name="area" id="area-{{ $area }}" value="{{ $area }}" @checked($typed['area'] === $area) @if ($wrong === 'area' && $loop->first) autofocus @endif>
                        <span class="grow">{{ __("shopfront.area.$area") }}</span>
                        <span class="whitespace-nowrap">{{ $quote->delivery === null ? '' : ($quote->delivery === 0 ? __('shopfront.free') : '৳ '.Money::show($quote->delivery)) }}</span>
                    </label>
                @endforeach
            </div>
            @isset($problems['area'])<p id="area-problem" class="mt-1.5 text-small text-bad">{{ $problems['area'] }}</p>@endisset
        </fieldset>
        @include('shopfront.parts.field', ['name' => 'note', 'complete' => 'off', 'most' => 300])
        <div>
            <label for="code" class="mb-1.5 block text-small font-semibold">{{ __('shopfront.field.code') }}</label>
            <div class="flex gap-2">
                <input id="code" name="code" value="{{ $typed['code'] }}" maxlength="20" autocomplete="off" autocapitalize="characters" class="field uppercase" @if ($dhaka->couponProblem) aria-invalid="true" aria-describedby="code-problem" @endif @if ($wrong === 'code') autofocus @endif>
                <button name="do" value="code" formaction="/checkout#code" class="button button-plain">{{ __('shopfront.use_code') }}</button>
            </div>
            @if ($dhaka->couponProblem)
                <p id="code-problem" class="mt-1.5 text-small text-bad">{{ __("shopfront.coupon.$dhaka->couponProblem") }}@isset($problems['code']) {{ $problems['code'] }}@endisset</p>
            @elseif ($dhaka->coupon)
                <p class="mt-1.5 text-small font-semibold">{{ __('shopfront.coupon.taken', ['sum' => Money::show($dhaka->discount)]) }}</p>
            @endif
        </div>
        <p class="flex items-center gap-3 rounded-box bg-tint px-4 py-3 font-semibold">@include('icons.check') {{ __('shopfront.cash') }}</p>
    </div>
    <div class="sticky bottom-0 -mx-4 mt-6 border-t border-line bg-page px-4 pt-3 pb-4 md:static md:mx-0 md:px-0">
        {{-- The sum follows the chosen area by style rules alone. --}}
        <p class="flex justify-between gap-3 font-semibold group-has-[[name=area]:checked]:hidden"><span>{{ __('shopfront.goods') }}</span><span class="whitespace-nowrap">৳ {{ Money::show($dhaka->subtotal - $dhaka->discount) }}</span></p>
        @foreach ($quotes as $area => $quote)
            <p class="hidden justify-between gap-3 font-semibold {{ $area === 'dhaka' ? 'group-has-[#area-dhaka:checked]:flex' : 'group-has-[#area-outside:checked]:flex' }}">
                <span>{{ __('shopfront.sum', ['goods' => Money::show($quote->subtotal - $quote->discount), 'delivery' => Money::show($quote->delivery ?? 0)]) }}</span>
                <span class="whitespace-nowrap">৳ {{ Money::show($quote->total()) }}</span>
            </p>
        @endforeach
        <button class="button mt-2 w-full">{{ __('shopfront.send') }}</button>
    </div>
</form>
@endsection
