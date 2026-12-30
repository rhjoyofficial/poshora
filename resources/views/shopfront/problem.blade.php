@extends('shopfront.page')

@section('title', __('shopfront.problem')[$status][0])

@section('page')
    <h1 class="text-h2 font-bold">{{ __('shopfront.problem')[$status][0] }}</h1>
    <p class="mt-2 text-muted">{{ __('shopfront.problem')[$status][1] }}</p>
    @if (request()->attributes->get('shop')?->status === 'live')
        <p class="mt-6"><a href="/" class="button">{{ __('shopfront.to_shop') }}</a></p>
    @endif
@endsection
