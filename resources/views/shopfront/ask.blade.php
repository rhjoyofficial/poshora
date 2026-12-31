@use('App\Modules\Catalogue\PhotoStore')
@use('App\Modules\Returns\Models\ReturnRequest')
@extends('shopfront.shop', ['form' => 'ask'])

@section('title', __('shopfront.ask.title').' | '.$shop->name)

@php
    $wrong = array_key_first($problems);
    $said = fn (string $name) => isset($problems[$name]) ? "aria-describedby=\"$name-problem\"" : '';
@endphp

@section('content')
<form method="post" action="/o/{{ $order->token }}/return" enctype="multipart/form-data" novalidate class="wide max-w-3xl pt-2 pb-8 md:py-10">
    <h1 class="flex items-center gap-1 text-h3 font-semibold md:text-h2"><a href="/o/{{ $order->token }}" class="-ml-2.5 grid size-11 place-items-center" aria-label="{{ __('shopfront.ask.back') }}">@include('icons.back')</a>{{ __('shopfront.ask.title') }}</h1>
    <p class="mt-1 mb-6 text-muted">{{ __('shopfront.ask.lead', ['number' => $order->number]) }}</p>
    <div class="grid gap-7">
        <fieldset {!! $said('pieces') !!}>
            <legend class="mb-1.5 text-small font-semibold">{{ __('shopfront.ask.which') }}</legend>
            <ul class="grid gap-2">
                @foreach ($order->lines->filter(fn ($line) => $order->kept()[$line->variant_id] > 0) as $line)
                    @php($most = $sold[$line->variant_id])
                    <li>
                        <label class="choice">
                            @if ($line->photo)<img src="{{ PhotoStore::url($line->photo, 320) }}" alt="" width="48" height="60" class="h-15 w-12 shrink-0 rounded-box object-cover">@endif
                            <span class="min-w-0 grow">{{ implode(', ', array_filter([$line->name, $line->label])) }}@if ($most > 1)<span class="block text-small font-normal text-muted">{{ __('shopfront.ask.bought', ['count' => $most]) }}</span>@endif</span>
                            @if ($most === 1)
                                <input type="checkbox" name="pieces[{{ $line->variant_id }}]" value="1" @checked($typed['pieces'][$line->variant_id] === 1) @if ($wrong === 'pieces' && $loop->first) autofocus @endif>
                            @else
                                <input type="text" inputmode="numeric" name="pieces[{{ $line->variant_id }}]" value="{{ $typed['pieces'][$line->variant_id] ?: '' }}" placeholder="0" maxlength="7" autocomplete="off" aria-label="{{ __('shopfront.ask.how_many', ['name' => $line->name]) }}" class="field w-20! text-center" @if ($wrong === 'pieces' && $loop->first) autofocus @endif>
                            @endif
                        </label>
                    </li>
                @endforeach
            </ul>
            @include('shopfront.parts.wrong', ['name' => 'pieces'])
        </fieldset>
        <fieldset {!! $said('kind') !!}>
            <legend class="mb-1.5 text-small font-semibold">{{ __('shopfront.ask.want') }}</legend>
            <div class="grid gap-2 md:grid-cols-2">
                @foreach (ReturnRequest::KINDS as $kind)
                    <label class="choice"><input type="radio" name="kind" value="{{ $kind }}" @checked($typed['kind'] === $kind) @if ($wrong === 'kind' && $loop->first) autofocus @endif>{{ __("shopfront.ask.kinds.$kind") }}</label>
                @endforeach
            </div>
            @include('shopfront.parts.wrong', ['name' => 'kind'])
        </fieldset>
        <fieldset {!! $said('reason') !!}>
            <legend class="mb-1.5 text-small font-semibold">{{ __('shopfront.ask.why') }}</legend>
            <div class="grid gap-2 md:grid-cols-2">
                @foreach (ReturnRequest::REASONS as $reason)
                    <label class="choice"><input type="radio" name="reason" value="{{ $reason }}" @checked($typed['reason'] === $reason) @if ($wrong === 'reason' && $loop->first) autofocus @endif>{{ __("shopfront.ask.reasons.$reason") }}</label>
                @endforeach
            </div>
            @include('shopfront.parts.wrong', ['name' => 'reason'])
        </fieldset>
        <div>
            <label for="body" class="mb-1.5 block text-small font-semibold">{{ __('shopfront.ask.words') }}</label>
            <textarea id="body" name="body" rows="3" maxlength="300" class="field" @isset($problems['body']) aria-invalid="true" aria-describedby="body-problem" @endisset @if ($wrong === 'body') autofocus @endif>{{ $typed['body'] }}</textarea>
            @include('shopfront.parts.wrong', ['name' => 'body'])
        </div>
        <div>
            <label for="photos" class="mb-1.5 block text-small font-semibold">{{ __('shopfront.ask.photos') }}</label>
            <input id="photos" type="file" name="photos[]" multiple accept="image/jpeg,image/png,image/webp" class="field file:mr-3 file:border-0 file:bg-transparent file:font-semibold file:text-ink file:underline file:underline-offset-4" aria-describedby="{{ isset($problems['photos']) ? 'photos-problem' : 'photos-help' }}" @isset($problems['photos']) aria-invalid="true" @endisset @if ($wrong === 'photos') autofocus @endif>
            @if (isset($problems['photos']))
                @include('shopfront.parts.wrong', ['name' => 'photos'])
            @else
                <p id="photos-help" class="mt-1.5 text-small text-muted">{{ __($again ? 'shopfront.ask.photos_again' : 'shopfront.ask.photos_help') }}</p>
            @endif
        </div>
        <div>
            <button class="button w-full md:w-auto">{{ __('shopfront.ask.send') }}</button>
            <p class="mt-2 text-small text-muted">{{ __('shopfront.ask.then') }}</p>
        </div>
    </div>
</form>
@endsection
