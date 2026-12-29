@extends('shopfront.page')

@section('title', $shop->name)

@section('page')
    <h1 class="text-h1 font-bold break-words">{{ $shop->name }}</h1>
    <p class="mt-4 border-t-2 border-ink pt-4 text-h3">{{ __('shopfront.'.($shop->status === 'paused' ? 'paused' : 'soon')) }}</p>
@endsection
