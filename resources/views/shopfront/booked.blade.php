@use('App\Support\Phone')
@extends('shopfront.shop')

@section('title', __('shopfront.book.done').' | '.$shop->name)

@section('content')
<div class="wide max-w-3xl py-6 md:py-14">
    <h1 class="text-h1 font-bold">{{ __('shopfront.book.done') }}</h1>
    <p class="mt-2 max-w-[52ch]">{{ __('shopfront.book.next', ['shop' => $shop->name]) }}</p>
    @if ($front->shown('phone'))<p class="mt-2">{{ __('shopfront.book.hurry') }} <a href="tel:{{ $front->shown('phone') }}" class="inline-flex min-h-11 items-center font-semibold underline">{{ Phone::local($front->shown('phone')) }}</a></p>@endif
    <p class="mt-6"><a href="/" class="button button-plain w-full md:w-auto">{{ __('shopfront.book.home') }}</a></p>
</div>
@endsection
