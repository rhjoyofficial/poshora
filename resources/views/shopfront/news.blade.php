@extends('shopfront.shop')

@section('title', __('shopfront.news.title').' | '.$shop->name)

@section('content')
<div class="wide py-6 md:px-14 md:py-14">
    <h1 class="text-h2 font-semibold">{{ __('shopfront.news.title') }}</h1>
    <div class="mt-5">
        @if ($posts === [])
            <p>{{ __('shopfront.news.none') }}</p>
        @else
            @include('shopfront.parts.posts', ['lead' => $found->onFirstPage(), 'first' => true])
        @endif
    </div>
    @if ($found->hasPages())
        <nav aria-label="{{ __('shopfront.pages') }}" class="mt-10 flex gap-3">
            @if ($found->previousPageUrl())<a rel="prev" href="{{ $found->currentPage() === 2 ? '/news' : '/news?page='.($found->currentPage() - 1) }}" class="button button-plain">{{ __('shopfront.before') }}</a>@endif
            @if ($found->hasMorePages())<a rel="next" href="/news?page={{ $found->currentPage() + 1 }}" class="button button-plain">{{ __('shopfront.after') }}</a>@endif
        </nav>
    @endif
</div>
@endsection
