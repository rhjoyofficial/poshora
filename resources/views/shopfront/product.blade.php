@extends('shopfront.shop', ['bar' => true, 'share' => $pictures[0] ?? null])

@section('title', $product->name.' | '.$shop->name)
@section('about', $card->note)

@push('head')
    {{-- For search engines. "<" is written as a code, so a name cannot end the block. --}}
    <script type="application/ld+json">{!! json_encode([
        '@@context' => 'https://schema.org', '@type' => 'Product', 'name' => $product->name,
        'description' => (string) $product->description, 'image' => array_map(fn ($picture) => url($picture->large()), $pictures),
        'offers' => $product->variants->map(fn ($kind) => [
            '@type' => 'Offer', 'name' => $kind->label() ?: $product->name, 'priceCurrency' => 'BDT',
            'price' => number_format(($kind->offer_price ?? $kind->price) / 100, 2, '.', ''),
            'availability' => 'https://schema.org/'.($kind->free() === 0 ? 'OutOfStock' : 'InStock'),
            'url' => App\Support\Hosts::url($main, "/product/$product->id"),
        ])->all(),
    ] + ($stars->count === 0 ? [] : ['aggregateRating' => ['@type' => 'AggregateRating', 'ratingValue' => $stars->average, 'reviewCount' => $stars->count]]), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) !!}</script>
@endpush

@section('content')
    @include('shopfront.parts.offer')
    @include('shopfront.parts.reviews')
@endsection
