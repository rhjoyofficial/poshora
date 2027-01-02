@use('App\Modules\Catalogue\PhotoStore')
@use('App\Support\Hosts')
@use('App\Support\Phone')
@php
    $here = Hosts::url($main, request()->path()).($query ?? '');
    // Already made safe for the page, like every text of a section.
    $about = trim($__env->yieldContent('about')) ?: e($front->intro ?: $shop->name);
    $other = app()->getLocale() === 'bn' ? 'en' : 'bn';
    $phone = $front->shown('phone');
    // Its other pages are gone, so nothing leads there.
    $closed = $shop->status === 'closed';
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" data-look="{{ $front->look }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title')</title>
    <meta name="description" content="{!! $about !!}">
@if ($hidden)
    <meta name="robots" content="noindex">
@else
    <link rel="canonical" href="{{ $here }}">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ $shop->name }}">
    <meta property="og:title" content="@yield('title')">
    <meta property="og:description" content="{!! $about !!}">
    <meta property="og:url" content="{{ $here }}">
@isset($share)
    <meta property="og:image" content="{{ url($share->large()) }}">
@elseif ($logo !== null)
    <meta property="og:image" content="{{ url($logo->large()) }}">
@endisset
@endif
@if ($logo !== null)
    <link rel="icon" type="image/png" sizes="180x180" href="{{ PhotoStore::iconUrl($front->logo) }}">
    <link rel="apple-touch-icon" href="{{ PhotoStore::iconUrl($front->logo) }}">
@else
    {{-- Else every browser asks for /favicon.ico and gets a 404. --}}
    <link rel="icon" href="data:,">
@endif
    @stack('head')
    @vite($framed ? ['resources/css/shop.css'] : ['resources/css/shop.css', 'resources/js/shop.ts'])
@if ($style)
    <style>{!! $style !!}</style>
@endif
@if ($counted)
    @vite('resources/js/ads.ts')
@endif
</head>
<body class="flex min-h-dvh flex-col" @if ($framed) inert @endif @if ($counted) data-ads="{{ json_encode(['codes' => $counted->codes, 'event' => $event], JSON_THROW_ON_ERROR) }}" @endif>
<a href="#content" class="sr-only focus:not-sr-only focus:p-4">{{ __('shopfront.skip') }}</a>
@if ($preview && ! $framed)
    <form method="post" action="/preview/end" class="wide flex flex-wrap items-center justify-between gap-x-4 bg-tint py-2 text-small md:px-14">
        <span>{{ __('shopfront.preview_on') }}</span>
        <button class="min-h-11 font-semibold underline">{{ __('shopfront.preview_end') }}</button>
    </form>
@endif
<header class="top">
    <div class="wide flex h-15 items-center gap-2 md:h-20 md:px-14">
        @if ($closed)
        <p class="mr-auto flex min-w-0 items-center gap-2.5 text-h3 leading-11! font-semibold md:text-h2">@include('shopfront.name')</p>
        @else
        <a href="/" class="mr-auto flex min-w-0 items-center gap-2.5 text-h3 leading-11! font-semibold md:text-h2">@include('shopfront.name')</a>
        <nav aria-label="{{ __($front->sells ? 'shopfront.kinds' : 'shopfront.own_pages') }}" class="hidden md:flex">
            @unless ($front->sells)
                @foreach (array_slice($foot, 0, 5) as $one)
                    <a href="/page/{{ $one['address'] }}" class="flex min-h-11 items-center px-4 whitespace-nowrap hover:underline">{{ $one['title'] }}</a>
                @endforeach
                @if ($news)<a href="/news" class="flex min-h-11 items-center px-4 whitespace-nowrap hover:underline">{{ __('shopfront.news.title') }}</a>@endif
                @if ($book)<a href="/book" class="flex min-h-11 max-w-60 items-center px-4 font-semibold hover:underline"><span class="truncate">{{ $book }}</span></a>@endif
            @endunless
            @foreach ($front->site->value === 'single' ? [] : $categories->take(5) as $kind)
                <a href="/products?category={{ $kind->id }}" class="flex min-h-11 items-center px-4 whitespace-nowrap hover:underline">{{ $kind->name }}</a>
            @endforeach
        </nav>
        @if ($front->sells)
        @if ($front->site->value !== 'single')<a href="/products" class="grid size-11 shrink-0 place-items-center" aria-label="{{ __('shopfront.search') }}">@include('icons.search')</a>@endif
        <a href="/basket" class="-mr-2 flex h-11 min-w-11 shrink-0 items-center justify-center gap-1 px-2" aria-label="{{ trans_choice('shopfront.bag_with', $pieces) }}">
            @include('icons.bag')
            @if ($pieces > 0)<span aria-hidden="true" class="font-semibold">{{ $pieces }}</span>@endif
        </a>
        @endif
        @endif
    </div>
</header>
<main id="content" class="flex-1">
    @yield('content')
</main>
<footer class="foot {{ ($bar ?? false) ? 'mb-32 md:mb-0' : '' }}">
    <div class="wide grid gap-x-10 gap-y-1 py-6 md:grid-cols-[1fr_auto] md:px-14 md:py-10">
        <div>
            <p class="text-h3 font-semibold">{{ $shop->name }}</p>
            @if ($front->motto)<p>{{ $front->motto }}</p>@endif
            @if ($front->shown('address'))<p>{{ $front->shown('address') }}</p>@endif
            @if ($front->shown('hours'))<p>{{ $front->shown('hours') }}</p>@endif
            @if ($front->map)<p><a href="{{ $front->map }}" rel="noopener nofollow" target="_blank" class="inline-flex min-h-11 items-center underline">{{ __('shopfront.on_map') }}</a></p>@endif
            @if ($front->shown('licence'))<p>{{ __('shopfront.licence', ['number' => $front->shown('licence')]) }}</p>@endif
        </div>
        <div class="md:text-right">
            @if ($phone)<p><a href="tel:{{ $phone }}" class="inline-flex min-h-11 items-center font-semibold md:text-h3">{{ Phone::local($phone) }}</a></p>@endif
            @if ($front->shown('email'))<p><a href="mailto:{{ $front->shown('email') }}" class="inline-flex min-h-11 items-center">{{ $front->shown('email') }}</a></p>@endif
            @isset($form)
                <button form="{{ $form }}" name="do" value="language" class="min-h-11 min-w-11 underline" lang="{{ $other }}">{{ __('shopfront.other_language') }}</button>
            @else
                <form method="post" action="/language">
                    <input type="hidden" name="back" value="{{ request()->isMethod('get') ? request()->getRequestUri() : '/' }}">
                    <button name="language" value="{{ $other }}" class="min-h-11 min-w-11 underline" lang="{{ $other }}">{{ __('shopfront.other_language') }}</button>
                </form>
            @endisset
        </div>
        @if ($front->links !== [] && ! $closed)
            <nav aria-label="{{ __('shopfront.elsewhere') }}" class="flex flex-wrap gap-x-6 md:col-span-2">
                @foreach ($front->links as $place => $address)
                    <a href="{{ $address }}" rel="me noopener nofollow" target="_blank" class="inline-flex min-h-11 items-center underline">{{ __("ui.details.place.$place") }}</a>
                @endforeach
            </nav>
        @endif
        @if (($foot !== [] || $book || $news) && ! $closed)
            <nav aria-label="{{ __('shopfront.own_pages') }}" class="flex flex-wrap gap-x-6 md:col-span-2">
                @foreach ($foot as $one)
                    <a href="/page/{{ $one['address'] }}" class="inline-flex min-h-11 items-center underline">{{ $one['title'] }}</a>
                @endforeach
                @if ($news)<a href="/news" class="inline-flex min-h-11 items-center underline">{{ __('shopfront.news.title') }}</a>@endif
                @if ($book)<a href="/book" class="inline-flex min-h-11 items-center underline">{{ $book }}</a>@endif
            </nav>
        @endif
        @if ($ads)<p class="mt-2 max-w-[60ch] text-small md:col-span-2">{{ $ads->told((bool) $front->ads_match) }}</p>@endif
    </div>
</footer>
</body>
</html>
