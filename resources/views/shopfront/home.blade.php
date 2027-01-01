@extends('shopfront.shop', ['share' => $one ? ($pictures[0] ?? null) : $picture, 'bar' => $one])

@section('title', $front->headline ? $front->headline.' | '.$shop->name : $shop->name)

@if ($one)
@push('head')
    @include('shopfront.parts.for-search')
@endpush
@endif

@section('content')
    @foreach ($sections as $section)
        @if ($framed)<div id="s-{{ $section['id'] }}">@endif
        @if ($section['kind'] === 'main' && $one)
            @include('shopfront.parts.offer', ['headline' => $front->headline, 'intro' => $front->intro])
        @elseif ($section['kind'] === 'main')
            @include("shopfront.looks.$front->look", ['headline' => $front->headline ?: $shop->name])
            @if ($cards === [] && $front->sells && count($sections) === 1)
                <p class="wide py-10 text-h3 md:px-14">{{ __('shopfront.nothing_yet') }}</p>
            @endif
        @else
            @includeIf("shopfront.sections.{$section['kind']}")
        @endif
        @if ($framed)</div>@endif
    @endforeach
    @if ($one)
        @include('shopfront.parts.reviews')
    @endif
@endsection
