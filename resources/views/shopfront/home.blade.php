@extends('shopfront.shop', ['share' => $picture])

@section('title', $front->headline ? $front->headline.' | '.$shop->name : $shop->name)

@section('content')
    @foreach ($sections as $section)
        @if ($framed)<div id="s-{{ $section['id'] }}">@endif
        @if ($section['kind'] === 'main')
            @include("shopfront.looks.$front->look", ['headline' => $front->headline ?: $shop->name])
            @if ($cards === [] && $front->sells)
                <p class="wide py-10 text-h3 md:px-14">{{ __('shopfront.nothing_yet') }}</p>
            @endif
        @else
            @include("shopfront.sections.{$section['kind']}")
        @endif
        @if ($framed)</div>@endif
    @endforeach
@endsection
