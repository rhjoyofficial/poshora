@use('App\Modules\Design\Colour')
@php
    // The same colours as in shop.css.
    [$ink, $muted, $brand, $onBrand, $tint, $line, $field] = [
        'loom' => ['#19203f', '#555b75', '#25357f', '#fdfefd', '#e6e9f4', '#d3d8e2', '#7c8496'],
        'orchard' => ['#17301f', '#4c6152', '#1f6b3a', '#fdfefd', '#dcebc6', '#c9d8b8', '#6f8272'],
        'reading' => ['#1c2226', '#566068', '#1c2226', '#f2f4f5', '#dde3e6', '#c6ced2', '#747e85'],
    ][$look];
    $page = Colour::PAGES[$look];
    if ($colour) {
        [$brand, $onBrand, $tint] = [$colour->hex, $page, $colour->soft];
    }
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('shopfront.tool') }}</title>
<style>
@font-face { font-family: Letters; font-weight: 100 800; font-display: swap; src: url({{ $fonts }}bengali) format('woff2'); unicode-range: U+951-952, U+964-965, U+980-9FE, U+200C-200D, U+20B9, U+25CC; }
@font-face { font-family: Letters; font-weight: 100 800; font-display: swap; src: url({{ $fonts }}latin) format('woff2'); unicode-range: U+0-FF, U+2000-206F, U+20AC, U+2122, U+2212; }
:root { --page: {{ $page }}; --ink: {{ $ink }}; --muted: {{ $muted }}; --brand: {{ $brand }}; --on-brand: {{ $onBrand }}; --tint: {{ $tint }}; --line: {{ $line }}; --field: {{ $field }}; --radius: 6px; color-scheme: light; }
*, ::before, ::after { box-sizing: border-box; }
body { margin: 0; padding: 2px; background: var(--page); color: var(--ink); font: 400 1rem/1.625rem Letters, system-ui, sans-serif; overflow-wrap: anywhere; }
h2, h3, h4 { margin: 0 0 .5rem; font-size: 1.25rem; line-height: 1.8125rem; font-weight: 600; }
p, ul, ol, dl, table, fieldset { margin: 0 0 1rem; }
fieldset { padding: 0; border: 0; min-width: 0; }
legend, label { display: block; padding: 0; margin-bottom: .375rem; font-weight: 600; }
input[type=number], input[type=date], select { display: block; width: 100%; max-width: 22rem; min-height: 48px; margin-bottom: 1rem; border: 1px solid var(--field); border-radius: var(--radius); padding: .625rem .875rem; background: transparent; color: inherit; font: inherit; }
input[type=range] { display: block; width: 100%; height: 44px; margin: 0; max-width: 22rem; accent-color: var(--brand); }
label:has(> input[type=radio]), label:has(> input[type=checkbox]) { display: flex; align-items: center; gap: .75rem; min-height: 48px; margin: 0 0 .5rem; border: 1px solid var(--field); border-radius: var(--radius); padding: .5rem 1rem; font-weight: 400; cursor: pointer; }
label:has(> :checked) { border-color: var(--ink); box-shadow: inset 0 0 0 1px var(--ink); font-weight: 600; }
input[type=radio], input[type=checkbox] { flex: none; width: 1.125rem; height: 1.125rem; margin: 0; accent-color: var(--ink); }
button { min-height: 48px; border: 0; border-radius: var(--radius); padding: .5rem 1.5rem; background: var(--brand); color: var(--on-brand); font: inherit; font-weight: 600; cursor: pointer; }
button:active { transform: translateY(1px); }
button:disabled { opacity: .5; cursor: not-allowed; }
output { display: block; font-size: 1.25rem; line-height: 1.8125rem; font-weight: 600; }
table { width: 100%; border-collapse: collapse; }
th, td { padding: .5rem .75rem .5rem 0; border-bottom: 1px solid var(--line); text-align: left; font-variant-numeric: tabular-nums; }
:focus-visible { outline: 2px solid var(--ink); outline-offset: 2px; }
[hidden] { display: none !important; }
{!! $tool->css !!}
html, body { height: auto !important; min-height: 0 !important; }
@media (prefers-reduced-motion: reduce) { *, ::before, ::after { transition-duration: .01ms !important; animation-duration: .01ms !important; } }
</style>
</head>
<body>
{!! $tool->html !!}
<script>
(() => {
    // The one way to talk to a stranger that no rule of the page covers.
    ['RTCPeerConnection', 'webkitRTCPeerConnection'].forEach((name) => delete window[name]);
    const shop = window.parent;
    const tell = () => shop.postMessage({ toolHeight: Math.ceil(document.body.getBoundingClientRect().height) }, '*');
    new ResizeObserver(tell).observe(document.body);
})();
</script>
<script>
{!! $tool->script !!}
</script>
</body>
</html>
