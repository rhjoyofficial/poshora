@extends('shopfront.shop', ['bar' => true, 'share' => $pictures[0] ?? null])

@section('title', $product->name.' | '.$shop->name)
@section('about', $card->note)

@push('head')
    @include('shopfront.parts.for-search')
@endpush

@section('content')
    @include('shopfront.parts.offer')
    @include('shopfront.parts.reviews')
@endsection
