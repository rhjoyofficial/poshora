@extends('shopfront.shop')

@section('title', $shop->name)

@section('content')
<div class="wide max-w-3xl pt-6 pb-8 md:py-10">
    <h1 class="text-h1 font-bold">{{ __('shopfront.shut') }}</h1>
    <p class="mt-2 text-muted">{{ __('shopfront.shut_hint') }}</p>
    <p class="mt-6"><a href="/basket" class="button button-plain">{{ __('shopfront.shut_back') }}</a></p>
</div>
@endsection
