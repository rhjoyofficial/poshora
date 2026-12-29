@use('App\Support\Money')
<span class="font-semibold whitespace-nowrap">{{ $card->from ? __('shopfront.from', ['price' => '৳ '.Money::show($card->price)]) : '৳ '.Money::show($card->price) }}</span>
@if ($card->was)<s class="text-small text-muted whitespace-nowrap"><span class="sr-only">{{ __('shopfront.was') }}</span> {{ Money::show($card->was) }}</s>@endif
@if ($card->out)<span class="text-small text-muted">{{ __('shopfront.sold_out') }}</span>@endif
