@extends('shopfront.shop', ['hidden' => $hidden || $words !== ''])

@section('title', ($category?->name ?? __('shopfront.all_products')).' | '.$shop->name)

@section('content')
<div class="wide py-6 md:px-14 md:py-10">
    <h1 class="text-h2 font-bold md:text-h1">{{ $category?->name ?? __('shopfront.all_products') }}</h1>
    <form action="/products" role="search" class="mt-4 flex max-w-xl gap-2">
        <label for="q" class="sr-only">{{ __('shopfront.search_label') }}</label>
        <input id="q" name="q" type="search" value="{{ $words }}" maxlength="60" placeholder="{{ __('shopfront.search_label') }}" class="field placeholder:text-muted">
        @if ($category)<input type="hidden" name="category" value="{{ $category->id }}">@endif
        <button class="button px-4" aria-label="{{ __('shopfront.search') }}">@include('icons.search')</button>
    </form>
    @if ($categories->count() > 1)
        <nav aria-label="{{ __('shopfront.kinds') }}" class="-mx-4 mt-4 flex gap-x-5 overflow-x-auto px-4 md:mx-0 md:flex-wrap md:px-0">
            <a href="/products" @if (! $category) aria-current="page" @endif class="flex min-h-11 items-center whitespace-nowrap aria-[current]:font-semibold aria-[current]:underline aria-[current]:decoration-2 aria-[current]:underline-offset-8">{{ __('shopfront.all') }}</a>
            @foreach ($categories as $kind)
                <a href="/products?category={{ $kind->id }}" @if ($category?->id === $kind->id) aria-current="page" @endif class="flex min-h-11 items-center whitespace-nowrap aria-[current]:font-semibold aria-[current]:underline aria-[current]:decoration-2 aria-[current]:underline-offset-8">{{ $kind->name }}</a>
            @endforeach
        </nav>
    @endif
    @if ($cards === [])
        <p class="mt-10 text-h3">{{ $words === '' ? __('shopfront.nothing_yet') : __('shopfront.not_found', ['words' => $words]) }}</p>
    @else
        <div class="mt-6 grid grid-cols-2 gap-x-4 gap-y-8 md:grid-cols-3 lg:grid-cols-4 [&_.blank]:aspect-[4/5] [&_img]:aspect-[4/5] [&_img]:w-full [&_img]:rounded-box [&_img]:object-cover">
            @foreach ($cards as $card)
                @include('shopfront.parts.card', ['frame' => 0.8])
            @endforeach
        </div>
    @endif
    @if ($found->hasPages())
        <nav aria-label="{{ __('shopfront.pages') }}" class="mt-10 flex gap-3">
            @if ($found->previousPageUrl())<a rel="prev" href="{{ $found->previousPageUrl() }}" class="button button-plain">{{ __('shopfront.before') }}</a>@endif
            @if ($found->nextPageUrl())<a rel="next" href="{{ $found->nextPageUrl() }}" class="button button-plain">{{ __('shopfront.after') }}</a>@endif
        </nav>
    @endif
</div>
@endsection
