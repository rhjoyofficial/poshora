@extends('shopfront.page')

@section('title', __('shopfront.problem')[$status][0])

@section('page')
    <h1 class="text-h2 font-bold">{{ __('shopfront.problem')[$status][0] }}</h1>
    <p class="mt-2 text-muted">{{ __('shopfront.problem')[$status][1] }}</p>
@endsection
