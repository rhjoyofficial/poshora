@extends('shopfront.shop', ['form' => 'book'])

@section('title', $section['title'].' | '.$shop->name)

@section('content')
<div class="wide max-w-3xl py-6 md:py-14">
    <h1 class="text-h1 font-bold">{{ $section['title'] }}</h1>
    @if ($section['text'] !== '')<p class="mt-2 whitespace-pre-line">{{ $section['text'] }}</p>@endif
    <div class="mt-6">@include('shopfront.parts.booking')</div>
</div>
@endsection
