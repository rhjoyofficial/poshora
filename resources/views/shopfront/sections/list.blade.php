@use('App\Support\Money')
{{-- A menu card: the groups flow over two columns on a computer, and no group is torn apart. --}}
@php($many = array_sum(array_map(fn ($group) => count($group['lines']), $section['groups'])))
<section class="wide py-8 md:px-14 md:py-12">
    @if ($section['title'] !== '')<h2 class="mb-5 text-h2 font-semibold md:mb-7">{{ $section['title'] }}</h2>@endif
    <div class="{{ $many > 5 ? 'gap-14 md:columns-2' : 'max-w-[62ch]' }}">
        @foreach ($section['groups'] as $group)
            <div class="{{ count($group['lines']) < 16 ? 'break-inside-avoid' : '' }} pb-7">
                @if ($group['name'] !== '')<h3 class="mb-2 border-b border-ink pb-2 text-h3 font-semibold">{{ $group['name'] }}</h3>@endif
                <ul class="grid gap-3.5 pt-1.5">
                    @foreach ($group['lines'] as $line)
                        <li class="flex break-inside-avoid items-baseline justify-between gap-5">
                            <span class="min-w-0"><span class="font-semibold wrap-anywhere">{{ $line['name'] }}</span>@if ($line['text'] !== '')<span class="block text-small text-muted wrap-anywhere">{{ $line['text'] }}</span>@endif</span>
                            @if ($line['price'] !== null)<span class="font-semibold whitespace-nowrap">৳ {{ Money::show($line['price']) }}</span>@endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </div>
</section>
