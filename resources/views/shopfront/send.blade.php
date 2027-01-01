@use('App\Support\Money')
@extends('shopfront.shop', ['form' => 'send'])

@php
    $way = __("shopfront.by_hand.ways.$number->how");
    $bank = $number->how === 'bank';
    $facts = array_filter($bank && $ours ? ['bank' => $number->bank, 'holder' => $number->holder, 'branch' => $number->branch, 'routing' => $number->routing] : ['holder' => $ours ? $number->holder : null]);
@endphp

@section('title', __('shopfront.by_hand.title', ['amount' => $total, 'way' => $way]).' | '.$shop->name)

@section('content')
<form method="post" action="/o/{{ $order->token }}/send" novalidate class="wide max-w-3xl pt-2 pb-8 md:py-10">
    @foreach (['once', 'how', 'to', 'amount', 'charge'] as $kept)<input type="hidden" name="{{ $kept }}" value="{{ $typed[$kept] }}">@endforeach
    <h1 class="flex items-center gap-1 text-h3 font-semibold md:text-h2"><a href="/o/{{ $order->token }}#pay" class="-ml-2.5 grid size-11 shrink-0 place-items-center" aria-label="{{ __('shopfront.ask.back') }}">@include('icons.back')</a>{{ __('shopfront.by_hand.title', ['amount' => $total, 'way' => $way]) }}</h1>
    <div class="mt-4 rounded-box bg-tint px-4 py-5">
        <p>{{ __('shopfront.by_hand.do.'.($bank ? 'bank' : $number->kind), ['way' => $way]) }}</p>
        <p class="mt-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
            <span class="text-h2 font-bold break-all tabular-nums">{{ $typed['to'] }}</span>
            <button type="button" data-copy="{{ $typed['to'] }}" data-copied="{{ __('shopfront.by_hand.copied') }}" class="button button-plain cursor-pointer" hidden>{{ __('shopfront.by_hand.copy') }}</button>
        </p>
        @foreach ($facts as $name => $fact)<p class="mt-1 wrap-anywhere"><span class="text-muted">{{ __("shopfront.by_hand.$name") }}</span> {{ $fact }}</p>@endforeach
        <dl class="mt-4 grid gap-1 border-t border-line pt-4">
            @if ($typed['charge'] > 0)
                <div class="flex justify-between gap-3"><dt>{{ __('shopfront.by_hand.for_order') }}</dt><dd class="whitespace-nowrap">৳ {{ Money::show($typed['amount']) }}</dd></div>
                <div class="flex justify-between gap-3"><dt>{{ __('shopfront.by_hand.charge', ['way' => $way]) }}</dt><dd class="whitespace-nowrap">৳ {{ Money::show($typed['charge']) }}</dd></div>
            @endif
            <div class="flex justify-between gap-3 text-h3 font-semibold"><dt>{{ __('shopfront.by_hand.total') }}</dt><dd class="whitespace-nowrap">৳ {{ $total }}</dd></div>
        </dl>
    </div>
    <h2 class="mt-7 text-h3 font-semibold">{{ __('shopfront.by_hand.after') }}</h2>
    <p class="mt-1 mb-4 text-muted">{{ __($bank ? 'shopfront.by_hand.after_bank' : 'shopfront.by_hand.after_hint', ['way' => $way]) }}</p>
    <div class="grid gap-4 md:grid-cols-2">
        @foreach (['trx' => ['text', 'characters', 40], 'sender' => [$bank ? 'text' : 'tel', 'off', 20]] as $name => [$mode, $capitals, $most])
            <div>
                <label for="{{ $name }}" class="mb-1.5 block text-small font-semibold">{{ __('shopfront.by_hand.'.$name.($bank ? '_bank' : ''), ['way' => $way]) }}</label>
                <input id="{{ $name }}" name="{{ $name }}" type="text" inputmode="{{ $mode }}" autocapitalize="{{ $capitals }}" autocomplete="off" spellcheck="false" maxlength="{{ $most }}" value="{{ $typed[$name] }}" class="field"
                    @isset($problems[$name]) aria-invalid="true" aria-describedby="{{ $name }}-problem" @endisset @if ($wrong === $name) autofocus @endif>
                @include('shopfront.parts.wrong', ['name' => $name])
            </div>
        @endforeach
    </div>
    <button class="button mt-6 w-full cursor-pointer md:w-auto">{{ __('shopfront.by_hand.go') }}</button>
    <p class="mt-2 text-small text-muted">{{ __('shopfront.by_hand.then') }}</p>
</form>
@endsection
