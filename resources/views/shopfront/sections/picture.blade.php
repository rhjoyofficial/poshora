@use('App\Modules\Shopfront\Picture')
@php
    $shown = Picture::of($section['photo']['path'], $section['photo']['width'], $section['photo']['height']);
    // On a computer it is at most 640 high, so a standing picture takes less of the row.
    $part = (int) min(66, round(640 * $shown->width / $shown->height / 14.4));
@endphp
<figure class="wide py-6 max-md:px-0 md:flex md:items-end md:gap-10 md:px-14 md:py-12">
    @include('shopfront.parts.picture', ['picture' => $shown, 'wide' => $part, 'phone' => 100, 'frame' => null, 'wideFrame' => null, 'first' => false, 'alt' => $section['text'] === '' ? __('shopfront.shop_photo', ['shop' => $shop->name]) : '', 'class' => 'h-auto w-full md:max-h-[640px] md:w-auto md:max-w-[66%] md:rounded-box'])
    @if ($section['text'] !== '')<figcaption class="mt-3 max-w-[40ch] px-4 md:mt-0 md:px-0 md:text-h3">{{ $section['text'] }}</figcaption>@endif
</figure>
