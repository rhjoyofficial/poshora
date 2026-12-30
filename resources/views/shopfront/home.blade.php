@extends('shopfront.shop', ['share' => $picture])

@section('title', $front->headline ? $front->headline.' | '.$shop->name : $shop->name)

@section('content')
    @include("shopfront.looks.$front->look", ['headline' => $front->headline ?: $shop->name])
    @if ($cards === [])
        <p class="wide py-10 text-h3 md:px-14">{{ __('shopfront.nothing_yet') }}</p>
    @endif
@endsection
