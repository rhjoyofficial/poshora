<{{ $card->url ? 'a' : 'div' }} @if ($card->url) href="{{ $card->url }}" @endif class="group block">
    @if ($card->picture)
        @include('shopfront.parts.picture', ['picture' => $card->picture, 'sizes' => '(min-width: 48rem) 40vw, 60vw'])
    @else
        <span class="grid aspect-square place-items-center rounded-box bg-tint p-3 text-center text-small text-muted" aria-hidden="true">{{ __('shopfront.no_photo') }}</span>
    @endif
    <span class="mt-2 block group-hover:underline">{{ $card->name }}</span>
    <span class="flex flex-wrap items-baseline gap-x-2">@include('shopfront.parts.price')</span>
</{{ $card->url ? 'a' : 'div' }}>
