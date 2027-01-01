@use('App\Support\Money')
@extends('shopfront.shop')

@section('title', __('shopfront.order_number', ['number' => $order->number]).' | '.$shop->name)

@section('content')
<div class="wide max-w-3xl pt-2 pb-8 md:py-10">
    <h1 class="text-h1 font-bold">{{ __("shopfront.track.titles.{$order->state->value}") }}</h1>
    {{-- First name and area only: this link may be passed on. --}}
    <p class="mt-1 text-muted">{{ __('shopfront.track.for', ['number' => $order->number, 'name' => Str::before($order->name, ' '), 'area' => __("shopfront.area.$order->area")]) }}</p>
    @if ($shop->status === 'closed')
        <div id="closed" class="mt-5 rounded-box bg-tint px-4 py-4">
            <p class="font-semibold">{{ __('shopfront.track.closed.0') }}</p>
            <p class="mt-1">{{ __('shopfront.track.closed.1', ['day' => App\Modules\Shopfront\Clock::day($shop->lastDay())]) }}@if ($front->shown('phone')) {{ __('shopfront.track.closed.2') }}@endif</p>
        </div>
    @endif
    <ol class="mt-6 grid gap-5">
        @foreach ($steps as $step => $moment)
            <li class="flex gap-3.5">
                <span class="mt-1.5 grid size-7 shrink-0 place-items-center rounded-box bg-brand text-on-brand [&_svg]:size-4">@include('icons.check')</span>
                <span><span class="block font-semibold">{{ __("shopfront.event.$step") }}</span><span class="block text-small text-muted">{{ App\Modules\Shopfront\Clock::show($moment) }}</span></span>
            </li>
        @endforeach
        {{-- A closed shop confirms and packs nothing more. What is with the courier still comes. --}}
        @if (Lang::has("shopfront.track.after.{$order->state->value}") && ($shop->status !== 'closed' || $parcel))
            <li class="flex gap-3.5">
                <span class="mt-1.5 size-7 shrink-0 rounded-box bg-tint"></span>
                <span><span class="block text-muted">{{ __("shopfront.track.after.{$order->state->value}.0") }}</span><span class="block text-small text-muted">{{ __("shopfront.track.after.{$order->state->value}.1") }}</span></span>
            </li>
        @endif
    </ol>
    @if ($parcel)
        <p class="mt-6 border-t border-line pt-4">
            <span class="block font-semibold">{{ $parcel->courierLabel() }}</span>
            <span class="block text-small break-all text-muted">{{ __('shopfront.track.code', ['code' => $parcel->code]) }}</span>
            @if ($follow)<a href="{{ $follow }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{{ __('shopfront.track.follow') }}</a>@endif
        </p>
    @endif
    @if ($asked->isNotEmpty() || $may_ask)
        <div id="asked" class="mt-6 grid gap-4 border-t border-line pt-4">
            @foreach ($asked as $one)
                <div>
                    <p class="font-semibold">{{ __("shopfront.ask.said.$one->state") }}</p>
                    @if ($one->answer)<p class="whitespace-pre-line">{{ $one->answer }}</p>@endif
                    <p class="text-small text-muted">{{ __("shopfront.ask.you.$one->kind", ['at' => App\Modules\Shopfront\Clock::show($one->created_at)]) }}</p>
                </div>
            @endforeach
            @if ($may_ask)
                <div>
                    @if ($asked->isEmpty())<p>{{ __('shopfront.ask.problem') }}</p>@endif
                    <a href="/o/{{ $order->token }}/return" class="inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{{ __($asked->isEmpty() ? 'shopfront.ask.go' : 'shopfront.ask.go_again') }}</a>
                </div>
            @endif
        </div>
    @endif
    @if ($to_review->isNotEmpty() || $reviewed > 0)
        <div id="review" class="mt-6 border-t border-line pt-4">
            @if ($reviewed > 0)<p class="font-semibold">{{ __('shopfront.review.thanks') }}</p>@endif
            @if ($to_review->isNotEmpty())
                <p>{{ __('shopfront.review.ask') }}</p>
                @foreach ($to_review as $one)<a href="/o/{{ $order->token }}/review/{{ $one->id }}" class="flex min-h-11 items-center font-semibold underline underline-offset-4 wrap-anywhere">{{ __('shopfront.review.about', ['name' => $one->name]) }}</a>@endforeach
            @endif
        </div>
    @endif
    @if ($pay)@include('shopfront.parts.pay')@endif
    @if ($order->state->isUnderWay() && ($pay['rider'] ?? true) && ($shop->status !== 'closed' || $parcel))
        <p class="mt-6 flex items-center justify-between gap-3 rounded-box bg-tint px-4 py-5 text-h3 font-semibold"><span>{{ __('shopfront.track.pay') }}</span><span class="whitespace-nowrap">৳ {{ Money::show($order->toCollect() - ($pay['due'] ?? 0)) }}</span></p>
    @endif
    <ul class="mt-4">
        @foreach ($order->lines as $line)
            <li class="flex justify-between gap-3 py-1"><span>{{ implode(', ', array_filter([$line->name, $line->label])) }} x {{ $line->quantity }}@if (isset($order->came_back[$line->variant_id])) <span class="block text-small text-muted">{{ __('shopfront.went_back', ['count' => $order->came_back[$line->variant_id]]) }}</span>@endif</span><span class="whitespace-nowrap">{{ Money::show($line->price * $line->quantity) }}</span></li>
        @endforeach
        @if ($order->discount > 0)<li class="flex justify-between gap-3 py-1"><span>{{ __('shopfront.discount', ['code' => $order->coupon_code]) }}</span><span class="whitespace-nowrap">- {{ Money::show($order->discount) }}</span></li>@endif
        @if ($order->lowered > 0)<li class="flex justify-between gap-3 py-1"><span>{{ __('shopfront.lowered') }}</span><span class="whitespace-nowrap">- {{ Money::show($order->lowered) }}</span></li>@endif
        <li class="flex justify-between gap-3 py-1"><span>{{ __('shopfront.delivery') }}</span><span class="whitespace-nowrap">{{ $order->delivery === 0 ? __('shopfront.free') : Money::show($order->delivery) }}</span></li>
        @if ($order->untaken > 0)<li class="flex justify-between gap-3 py-1"><span>{{ __('shopfront.untaken') }}</span><span class="whitespace-nowrap">- {{ Money::show($order->untaken) }}</span></li>@endif
        <li class="flex justify-between gap-3 border-t border-line py-1 font-semibold"><span>{{ __('shopfront.total') }}</span><span class="whitespace-nowrap">{{ Money::show($order->total) }}</span></li>
        @if ($order->paid > 0)<li class="flex justify-between gap-3 py-1"><span>{{ __('shopfront.paid') }}</span><span class="whitespace-nowrap">- {{ Money::show($order->paid) }}</span></li>@endif
    </ul>
    @if ($shop->status !== 'closed')
    <p class="mt-4 text-small text-muted">{{ __('shopfront.track.link') }}</p>
    <form id="sms" method="post" action="/o/{{ $order->token }}/sms" class="mt-1 flex flex-wrap items-center gap-x-3 text-small text-muted">
        <span>{{ __($silent ? 'shopfront.track.sms_off' : 'shopfront.track.sms_on') }}</span>
        @if (! $silent || $undo)<button name="sms" value="{{ $silent ? 'on' : 'off' }}" class="min-h-11 cursor-pointer font-semibold text-ink underline underline-offset-4">{{ __($silent ? 'shopfront.track.sms_start' : 'shopfront.track.sms_stop') }}</button>@endif
    </form>
    @endif
    @if ($front->shown('phone'))
        <p class="mt-6"><a href="tel:{{ $front->shown('phone') }}" class="button w-full md:w-auto">@include('icons.phone') {{ __('shopfront.call') }}</a></p>
    @endif
</div>
@endsection
