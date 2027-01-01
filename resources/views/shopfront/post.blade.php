@use('App\Modules\Shopfront\Clock')
@use('App\Support\Hosts')
@extends('shopfront.shop', $picture === null ? [] : ['share' => $picture])

@section('title', $post->title.' | '.$shop->name)
@section('about', $post->begins())

@push('head')
    <script type="application/ld+json">{!! json_encode([
        '@@context' => 'https://schema.org', '@type' => 'NewsArticle', 'headline' => $post->title, 'url' => Hosts::url($main, "/news/$post->id"),
        'datePublished' => $post->for_day, 'dateModified' => max($post->for_day, $post->updated_at->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d')),
        'author' => ['@type' => 'Organization', 'name' => $shop->name],
    ] + ($picture === null ? [] : ['image' => [url($picture->large())]]), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) !!}</script>
@endpush

@section('content')
<article class="wide py-6 md:px-14 md:py-14">
    <div class="mx-auto max-w-[65ch]">
        <h1 class="text-h1 font-bold wrap-anywhere">{{ $post->title }}</h1>
        <p class="mt-2 text-small text-muted"><time datetime="{{ $post->for_day }}">{{ Clock::day($post->day()) }}</time></p>
        @if ($picture !== null)
            @include('shopfront.parts.picture', ['wide' => 50, 'phone' => 92, 'frame' => null, 'first' => true, 'class' => 'mt-5 h-auto max-h-[75vh] w-full rounded-box object-contain'])
        @endif
        <div class="mt-5 whitespace-pre-line wrap-anywhere">{{ $post->text }}</div>
    </div>
</article>
@if ($others->isNotEmpty())
    <section class="wide pb-10 md:px-14 md:pb-16">
        <h2 class="mb-5 text-h2 font-semibold">{{ __('shopfront.news.more') }}</h2>
        @include('shopfront.parts.posts', ['posts' => $others])
        <p class="mt-8"><a href="/news" class="button button-plain">{{ __('shopfront.news.all') }}</a></p>
    </section>
@endif
@endsection
