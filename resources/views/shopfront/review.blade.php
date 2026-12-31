@use('App\Modules\Catalogue\PhotoStore')
@extends('shopfront.shop', ['form' => 'review'])

@section('title', __('shopfront.review.write').' | '.$shop->name)

@php
    $wrong = array_key_first($problems);
    $photo = $about->photos()->orderBy('position')->first();
@endphp

@section('content')
<form method="post" action="/o/{{ $order->token }}/review/{{ $about->id }}" enctype="multipart/form-data" novalidate class="wide max-w-3xl pt-2 pb-8 md:py-10">
    <h1 class="flex items-center gap-1 text-h3 font-semibold md:text-h2"><a href="/o/{{ $order->token }}" class="-ml-2.5 grid size-11 place-items-center" aria-label="{{ __('shopfront.ask.back') }}">@include('icons.back')</a>{{ __('shopfront.review.write') }}</h1>
    <p class="mt-3 mb-6 flex items-center gap-3">
        @if ($photo)<img src="{{ PhotoStore::url($photo->path, 320) }}" alt="" width="48" height="60" class="h-15 w-12 shrink-0 rounded-box object-cover">@endif
        <span class="font-semibold wrap-anywhere">{{ $about->name }}</span>
    </p>
    <div class="grid gap-7">
        <fieldset @isset($problems['stars']) aria-describedby="stars-problem" @endisset>
            <legend class="mb-1.5 text-small font-semibold">{{ __('shopfront.review.how') }}</legend>
            <div class="grid gap-2">
                @foreach ([5, 4, 3, 2, 1] as $many)
                    <label class="choice"><input type="radio" name="stars" value="{{ $many }}" @checked($typed['stars'] === $many) @if ($wrong === 'stars' && $loop->first) autofocus @endif><span class="grow">{{ __("shopfront.review.words.$many") }}</span>@include('shopfront.parts.stars', ['stars' => $many])</label>
                @endforeach
            </div>
            @include('shopfront.parts.wrong', ['name' => 'stars'])
        </fieldset>
        <div>
            <label for="body" class="mb-1.5 block text-small font-semibold">{{ __('shopfront.review.tell') }}</label>
            <textarea id="body" name="body" rows="4" maxlength="600" class="field" aria-describedby="{{ isset($problems['body']) ? 'body-problem' : 'body-help' }}" @isset($problems['body']) aria-invalid="true" @endisset @if ($wrong === 'body') autofocus @endif>{{ $typed['body'] }}</textarea>
            @if (isset($problems['body'])) @include('shopfront.parts.wrong', ['name' => 'body']) @else <p id="body-help" class="mt-1.5 text-small text-muted">{{ __('shopfront.review.tell_help') }}</p> @endif
        </div>
        <div>
            <label for="photos" class="mb-1.5 block text-small font-semibold">{{ __('shopfront.ask.photos') }}</label>
            <input id="photos" type="file" name="photos[]" multiple accept="image/jpeg,image/png,image/webp" class="field file:mr-3 file:border-0 file:bg-transparent file:font-semibold file:text-ink file:underline file:underline-offset-4" aria-describedby="{{ isset($problems['photos']) ? 'photos-problem' : 'photos-help' }}" @isset($problems['photos']) aria-invalid="true" @endisset @if ($wrong === 'photos') autofocus @endif>
            @if (isset($problems['photos'])) @include('shopfront.parts.wrong', ['name' => 'photos']) @else <p id="photos-help" class="mt-1.5 text-small text-muted">{{ __($again ? 'shopfront.ask.photos_again' : 'shopfront.review.photos_help') }}</p> @endif
        </div>
        <div>
            <label for="name" class="mb-1.5 block text-small font-semibold">{{ __('shopfront.review.name') }}</label>
            <input id="name" name="name" value="{{ $typed['name'] }}" maxlength="40" autocomplete="off" class="field" aria-describedby="{{ isset($problems['name']) ? 'name-problem' : 'name-help' }}" @isset($problems['name']) aria-invalid="true" @endisset @if ($wrong === 'name') autofocus @endif>
            @if (isset($problems['name'])) @include('shopfront.parts.wrong', ['name' => 'name']) @else <p id="name-help" class="mt-1.5 text-small text-muted">{{ __('shopfront.review.name_help') }}</p> @endif
        </div>
        <button class="button w-full justify-self-start md:w-auto">{{ __('shopfront.review.send') }}</button>
    </div>
</form>
@endsection
