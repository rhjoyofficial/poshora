@if ($logo !== null)
<img src="{{ $logo->small() }}" srcset="{{ $logo->set() }}" sizes="180px" width="{{ $logo->width }}" height="{{ $logo->height }}" alt="{{ $front->logo_alone ? $shop->name : '' }}" class="h-10 w-auto max-w-44 shrink-0 object-contain md:h-13 md:max-w-60">
@endif
@if ($logo === null || ! $front->logo_alone)<span class="truncate">{{ $shop->name }}</span>@endif
