@use('App\Modules\Shopfront\Clock')
{{-- posts; lead: the first one stands large --}}
@php [$top, $rest] = ($lead ?? false) ? [collect($posts)->first(), collect($posts)->slice(1)] : [null, collect($posts)]; @endphp
@if ($top)
    <article>
        <a href="/news/{{ $top->id }}" class="group grid gap-4 {{ $top->photo === null ? '' : 'md:grid-cols-[18fr_14fr] md:gap-8' }}">
            @if ($top->photo !== null)
                @include('shopfront.parts.picture', ['picture' => $top->picture(), 'wide' => 52, 'phone' => 92, 'frame' => 1.5, 'first' => $first ?? false, 'class' => 'aspect-3/2 w-full rounded-box object-cover'])
            @endif
            <span class="block self-center">
                <span class="block max-w-[24ch] text-h1 font-bold wrap-anywhere group-hover:underline">{{ $top->title }}</span>
                <span class="mt-2 block max-w-[60ch] wrap-anywhere">{{ $top->begins() }}</span>
                <span class="mt-2 block text-small text-muted">{{ Clock::day($top->day()) }}</span>
            </span>
        </a>
    </article>
@endif
@if ($rest->isNotEmpty())
    <div class="grid gap-x-8 gap-y-7 md:grid-cols-2 {{ $top ? 'mt-9 md:mt-12' : '' }}">
        @foreach ($rest as $one)
            <article>
                <a href="/news/{{ $one->id }}" class="group grid items-start gap-4 {{ $one->photo === null ? '' : 'grid-cols-[6.5rem_1fr] md:grid-cols-[9rem_1fr]' }}">
                    @if ($one->photo !== null)
                        @include('shopfront.parts.picture', ['picture' => $one->picture(), 'wide' => 12, 'phone' => 28, 'frame' => 1, 'class' => 'aspect-square w-full rounded-box object-cover'])
                    @endif
                    <span class="block min-w-0">
                        <span class="line-clamp-3 text-h3 font-semibold wrap-anywhere group-hover:underline">{{ $one->title }}</span>
                        @if ($one->photo === null)<span class="mt-1 line-clamp-2 wrap-anywhere">{{ $one->begins() }}</span>@endif
                        <span class="mt-1 block text-small text-muted">{{ Clock::day($one->day()) }}</span>
                    </span>
                </a>
            </article>
        @endforeach
    </div>
@endif
