{{-- Code that nobody of us has written. It runs in a box that has no part in this page. --}}
<section class="wide py-8 md:px-14 md:py-12">
    <h2 class="text-h2 font-semibold">{{ $section['title'] }}</h2>
    @if ($framed)
        <p class="mt-3 max-w-[44rem] rounded-box bg-tint p-4">{{ __('shopfront.tool_try') }}</p>
    @else
        <iframe data-tool src="{{ $section['address'] }}" title="{{ $section['title'] }}" sandbox="allow-scripts" referrerpolicy="no-referrer" loading="lazy" height="420" class="mt-4 block w-full max-w-[44rem]"></iframe>
        <p class="mt-3 max-w-[44rem] text-small text-muted">{{ __('shopfront.tool_note') }}</p>
    @endif
</section>
