<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $orders->count() === 1 ? __('ui.order.number', ['number' => $orders[0]->number]) : __('ui.order.print_many', ['count' => $orders->count()]) }}</title>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    @vite(['resources/css/print.css', 'resources/js/print.ts'])
</head>
<body class="on-{{ $paper }}">
<header class="tools">
    <a href="{{ $back }}">{{ __('ui.back') }}</a>
    <h1>{{ $orders->count() === 1 ? __('ui.order.number', ['number' => $orders[0]->number]) : __('ui.order.print_title', ['count' => $orders->count()]) }}</h1>
    <nav aria-label="{{ __('ui.order.paper') }}">
        @foreach (count($papers) > 1 ? $papers : [] as $one)
            <a href="{{ $link($one) }}" @if ($one === $paper) aria-current="page" @endif>{{ __("ui.order.papers.$one") }}</a>
        @endforeach
    </nav>
    <button type="button" data-print>{{ $orders->count() === 1 ? __('ui.order.print') : __('ui.order.print_many', ['count' => $orders->count()]) }}</button>
</header>
<main>
    @foreach ($orders as $order)
        @include($paper === 'label' ? 'print.label' : 'print.bill')
    @endforeach
</main>
</body>
</html>
