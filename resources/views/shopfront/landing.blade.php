@extends('shopfront.shop', ['bar' => true, 'share' => $pictures[0] ?? null, 'hidden' => $hidden || ! $landing->live])

@section('title', $landing->headline.' | '.$shop->name)
@section('about', Str::limit((string) ($landing->body ?? $product->name), 150))

@section('content')
    @include('shopfront.parts.offer')
@endsection
