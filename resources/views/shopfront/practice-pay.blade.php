@use('App\Support\Money')
@extends('shopfront.shop')

@section('title', __('shopfront.bkash.practice.title'))

@section('content')
<div class="wide max-w-3xl pt-6 pb-8 md:py-10">
    <h1 class="text-h1 font-bold">{{ __('shopfront.bkash.practice.title') }}</h1>
    <p class="mt-1 text-muted">{{ __('shopfront.bkash.practice.lead') }}</p>
    <p class="mt-5 text-h2 font-semibold">৳ {{ Money::show($amount) }}</p>
    <form method="post" action="/practice-pay/{{ $id }}" class="mt-5 grid max-w-md gap-3">
        @foreach (['paid', 'broke', 'late', 'lost', 'leave'] as $end)
            <button name="end" value="{{ $end }}" @class(['button cursor-pointer whitespace-normal!', 'button-plain' => $end !== 'paid'])>{{ __("shopfront.bkash.practice.$end") }}</button>
        @endforeach
    </form>
</div>
@endsection
