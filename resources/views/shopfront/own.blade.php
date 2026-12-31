@use('Illuminate\Support\Str')
@extends('shopfront.shop')

@section('title', $own['title'].' | '.$shop->name)
@section('about', Str::limit(Str::squish($own['text']), 150))

@section('content')
    <article class="wide py-6 md:px-14 md:py-14">
        <h1 class="max-w-[24ch] text-h1 font-bold">{{ $own['title'] }}</h1>
        <p class="mt-4 max-w-[65ch] whitespace-pre-line md:mt-6">{{ $own['text'] }}</p>
    </article>
@endsection
