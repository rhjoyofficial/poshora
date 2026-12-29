{{-- picture, sizes, first (loads before the rest), class, alt --}}
<img src="{{ $picture->large() }}" srcset="{{ $picture->set() }}" sizes="{{ $sizes }}" width="{{ $picture->width }}" height="{{ $picture->height }}" alt="{{ $alt ?? '' }}" class="{{ $class ?? '' }}" @if ($first ?? false) fetchpriority="high" @else loading="lazy" @endif decoding="async">
