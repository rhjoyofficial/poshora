@use('App\Support\Money')
{{-- Which size or colour. Works without scripts: the choice is plain form fields. --}}
@php
    $kinds = $product->variants;
    $first = $kinds->first(fn ($kind) => $kind->free() !== 0);
    $same = $kinds->map(fn ($kind) => $kind->offer_price ?? $kind->price)->unique()->count() === 1;
    $option = implode(', ', array_filter([$product->option1_name, $product->option2_name]));
@endphp
@if ($kinds->count() === 1)
    <input type="hidden" name="variant" value="{{ $kinds[0]->id }}">
    @if ($kinds[0]->free() !== null && $kinds[0]->free() > 0 && $kinds[0]->free() <= 5)
        <p class="text-small text-muted">{{ __('shopfront.left', ['count' => $kinds[0]->free()]) }}</p>
    @endif
@else
    <fieldset class="min-w-0">
        <legend class="mb-2 max-w-full font-semibold wrap-anywhere">{{ $option ?: __('shopfront.which') }}</legend>
        <div class="{{ $same ? 'flex flex-wrap gap-2' : 'grid gap-3' }}">
            @foreach ($kinds as $kind)
                @php($free = $kind->free())
                <label class="choice">
                    <input type="radio" name="variant" value="{{ $kind->id }}" @checked($first?->id === $kind->id) @disabled($free === 0)>
                    <span class="min-w-0 grow wrap-anywhere">
                        {{ $kind->label() }}
                        @if ($free === 0)
                            <span class="block text-small font-normal">{{ __('shopfront.sold_out') }}</span>
                        @elseif ($free !== null && $free <= 5)
                            <span class="block text-small font-normal text-muted">{{ __('shopfront.left', ['count' => $free]) }}</span>
                        @endif
                    </span>
                    @unless ($same)<span class="font-semibold whitespace-nowrap">৳ {{ Money::show($kind->offer_price ?? $kind->price) }}</span>@endunless
                </label>
            @endforeach
        </div>
    </fieldset>
@endif
