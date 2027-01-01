@use('App\Modules\Bookings\Http\BookController')
{{-- What it is for stands on the left, the fields on the right. On a phone one under the other. --}}
<section class="{{ $front->look === 'orchard' ? 'bg-tint' : '' }}">
    <div class="wide grid gap-6 py-8 md:px-14 md:py-14 {{ ['loom' => 'md:grid-cols-[14fr_18fr]', 'orchard' => 'md:grid-cols-2', 'reading' => 'md:grid-cols-[2fr_3fr] md:gap-14'][$front->look] }}">
        <div>
            <h2 class="text-h2 font-semibold">{{ $section['title'] }}</h2>
            @if ($section['text'] !== '')<p class="mt-2 max-w-[42ch] whitespace-pre-line">{{ $section['text'] }}</p>@endif
        </div>
        <div class="max-w-[62ch]">@include('shopfront.parts.booking', ['typed' => BookController::empty(), 'problems' => []])</div>
    </div>
</section>
