<{{ $card->url ? 'a' : 'div' }} @if ($card->url) href="{{ $card->url }}" @endif class="group block">
    @if ($card->picture)
        @include('shopfront.parts.picture', ['picture' => $card->picture, 'wide' => $wide ?? 26, 'phone' => $phone ?? 46, 'frame' => $frame, 'wideFrame' => $wideFrame ?? null])
    @else
        <span class="blank grid place-items-center rounded-box bg-tint p-3 text-center text-small text-muted" aria-hidden="true">{{ __('shopfront.no_photo') }}</span>
    @endif
    <span class="mt-2 block group-hover:underline">{{ $card->name }}</span>
    <span class="flex flex-wrap items-baseline gap-x-2">@include('shopfront.parts.price')</span>
</{{ $card->url ? 'a' : 'div' }}>
