{{-- A row to push aside on a phone, a full row on a computer. The page look has no photos, so there it is a list. --}}
@php
    $many = count($section['cards']);
    [$columns, $part] = match (true) {
        $many % 4 === 0 => ['md:grid-cols-4', 22],
        $many % 3 === 0 => ['md:grid-cols-3', 30],
        $many % 5 === 0 => ['md:grid-cols-5', 18],
        default => ['md:grid-cols-4', 22],
    };
@endphp
<section class="wide py-8 md:px-14 md:py-12">
    <div class="flex items-end justify-between gap-4">
        @if ($section['title'] !== '')<h2 class="text-h2 font-semibold">{{ $section['title'] }}</h2>@endif
        @if ($section['more'])<a href="{{ $section['all'] }}" class="ml-auto flex min-h-11 shrink-0 items-center font-semibold underline">{{ __('shopfront.see_all') }}</a>@endif
    </div>
    @if ($front->look === 'reading')
        <ul class="mt-3 border-b border-ink md:grid md:grid-cols-2 md:gap-x-14">
            @foreach ($section['cards'] as $card)
                <li class="border-t border-ink">
                    <a href="{{ $card->url }}" class="flex items-start justify-between gap-4 py-3.5 hover:underline">
                        <span class="text-h3 font-semibold">{{ $card->name }}</span>
                        <span class="flex shrink-0 flex-col items-end pt-0.5">@include('shopfront.parts.price')</span>
                    </a>
                </li>
            @endforeach
        </ul>
    @else
        <ul class="row -mx-4 mt-4 flex snap-x scroll-px-4 gap-3.5 overflow-x-auto px-4 md:mx-0 md:grid md:gap-x-6 md:gap-y-10 md:overflow-visible md:px-0 {{ $columns }}">
            @foreach ($section['cards'] as $card)
                <li class="w-[42vw] shrink-0 snap-start md:w-auto">@include('shopfront.parts.card', ['wide' => $part, 'phone' => 42, 'frame' => 0.8])</li>
            @endforeach
        </ul>
    @endif
</section>
