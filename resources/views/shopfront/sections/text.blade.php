{{-- It stands on the same columns as the goods of its look. --}}
<section class="{{ $front->look === 'orchard' ? 'bg-tint' : '' }}">
    <div class="wide py-8 md:grid md:px-14 md:py-14 {{ ['loom' => 'md:grid-cols-[14fr_18fr] md:gap-6', 'orchard' => 'md:grid-cols-[2fr_1fr]', 'reading' => 'md:grid-cols-[2fr_3fr] md:gap-14'][$front->look] }}">
        <div class="max-w-[62ch] {{ $front->look === 'orchard' ? '' : 'md:col-start-2' }}">
            @if ($section['title'] !== '')<h2 class="text-h2 font-semibold">{{ $section['title'] }}</h2>@endif
            <p class="{{ $section['title'] === '' ? '' : 'mt-2' }} whitespace-pre-line">{{ $section['text'] }}</p>
        </div>
    </div>
</section>
