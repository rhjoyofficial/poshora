<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title')</title>
    <link rel="icon" href="data:,">
    @vite('resources/css/shop.css')
</head>
<body>
    <main class="mx-auto flex min-h-dvh max-w-xl flex-col justify-center px-4 py-10">
        @yield('page')
    </main>
</body>
</html>
