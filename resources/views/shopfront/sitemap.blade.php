{!! '<'.'?xml version="1.0" encoding="UTF-8"?'.'>' !!}
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
@foreach ($paths as $path => $changed)
    <url><loc>{{ App\Support\Hosts::url($host, $path) }}</loc>@if ($changed)<lastmod>{{ $changed->toDateString() }}</lastmod>@endif</url>
@endforeach
</urlset>
