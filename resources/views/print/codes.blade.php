@use('App\Support\Barcode')
@use('App\Support\Money')
@php($name = implode(', ', array_filter([$size->product->name, $size->label()])))
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $name }}</title>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    @vite(['resources/css/print.css', 'resources/js/print.ts'])
</head>
<body>
<header class="tools">
    <a href="{{ $back }}">{{ __('ui.back') }}</a>
    <h1>{{ $name }}</h1>
    <form method="get"><label for="count">{{ __('ui.count.how_many') }}</label> <input id="count" name="count" inputmode="numeric" maxlength="3" value="{{ $many }}"> <button type="submit" class="quiet">{{ __('ui.count.show') }}</button></form>
    <button type="button" data-print>{{ __('ui.count.print') }}</button>
</header>
<main class="codes">
    @for ($i = 0; $i < $many; $i++)
        <article class="sheet code"><p>{{ $name }}</p>{!! Barcode::svg($code) !!}<footer><span>{{ $code }}</span><b>৳ {{ Money::show($size->offer_price ?? $size->price) }}</b></footer></article>
    @endfor
</main>
</body>
</html>
