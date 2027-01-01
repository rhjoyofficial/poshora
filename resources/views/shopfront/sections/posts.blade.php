<section>
    <div class="wide py-8 md:px-14 md:py-14">
        @if ($section['title'] !== '')<h2 class="mb-5 text-h2 font-semibold">{{ $section['title'] }}</h2>@endif
        @if ($section['posts']->isEmpty())
            <p class="text-muted">{{ __('shopfront.news.none') }}</p>
        @else
            @include('shopfront.parts.posts', ['posts' => $section['posts'], 'lead' => true])
            @if ($section['more'])<p class="mt-8"><a href="/news" class="button button-plain">{{ __('shopfront.news.all') }}</a></p>@endif
        @endif
    </div>
</section>
