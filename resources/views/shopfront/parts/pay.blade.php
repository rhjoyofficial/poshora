@use('App\Support\Money')
<section id="pay" class="mt-6 rounded-box border border-line px-4 py-5">
    @if ($pay['claim'])
        @php($words = __("shopfront.by_hand.said.{$pay['claim']['said']}", ['amount' => Money::show($pay['claim']['amount']), 'trx' => $pay['claim']['trx']]))
        <h2 class="text-h3 font-semibold wrap-anywhere">{{ $words[0] }}</h2>
        <p @class(['mt-1', 'mb-4' => $pay['said'] || $pay['sums']])>{{ $words[1] }}</p>
    @endif
    @if ($pay['said'])
        @php($words = __("shopfront.bkash.said.$pay[said]", ['amount' => Money::show($pay['amount'])]))
        <h2 class="text-h3 font-semibold">{{ $words[0] }}</h2>
        <p class="mt-1">{{ $words[1] }}</p>
        @if (! $pay['sure'])
            <form method="get" action="/o/{{ $order->token }}#pay"><button class="min-h-11 cursor-pointer font-semibold underline underline-offset-4">{{ __('shopfront.bkash.again') }}</button></form>
        @endif
    @endif
    @if ($pay['sums'])
        @if ($pay['due'] > 0)<p @class(['font-semibold', 'mt-4' => $pay['said']])>{{ __('shopfront.bkash.asked', ['amount' => Money::show($pay['due'])]) }}</p>@endif
        @if ($pay['page'])
        <div @class(['grid gap-3', 'mt-4' => $pay['said'] || $pay['due'] > 0])>
            @foreach ($pay['sums'] as $what => $amount)
                <form method="post" action="/o/{{ $order->token }}/pay">
                    <input type="hidden" name="once" value="{{ $pay['once'][$what] }}"><input type="hidden" name="what" value="{{ $what }}"><input type="hidden" name="amount" value="{{ $amount }}">
                    <button @class(['button w-full justify-between! px-4! py-2 text-left whitespace-normal! cursor-pointer', 'button-plain' => $what === 'all' && isset($pay['sums']['asked'])])>
                        <span>{{ __('shopfront.bkash.'.($what === 'asked' ? 'go_asked' : (isset($pay['sums']['asked']) ? 'go_all' : 'go'))) }}</span><span class="shrink-0 whitespace-nowrap">{{ __('shopfront.bkash.amount', ['amount' => Money::show($amount)]) }}</span>
                    </button>
                </form>
            @endforeach
        </div>
        @endif
        @if ($pay['ways'])
            <form method="get" action="/o/{{ $order->token }}/send" @class(['grid gap-3', 'mt-6' => $pay['page'], 'mt-4' => ! $pay['page'] && ($pay['said'] || $pay['due'] > 0)])>
                <p class="font-semibold">{{ __($pay['page'] ? 'shopfront.by_hand.or_self' : 'shopfront.by_hand.self') }}</p>
                @if (count($pay['sums']) > 1)
                    <div class="grid gap-2 md:grid-cols-2">
                        @foreach ($pay['sums'] as $what => $amount)
                            <label class="choice"><input type="radio" name="what" value="{{ $what }}" @checked($loop->first)><span class="grow">{{ __("shopfront.by_hand.$what") }}</span><span class="whitespace-nowrap">{{ __('shopfront.bkash.amount', ['amount' => Money::show($amount)]) }}</span></label>
                        @endforeach
                    </div>
                @else
                    <input type="hidden" name="what" value="{{ array_key_first($pay['sums']) }}">
                @endif
                <p class="-mb-1 text-small font-semibold">{{ __('shopfront.by_hand.from') }}</p>
                <div class="grid grid-cols-2 gap-2 md:grid-cols-3">
                    @foreach ($pay['ways'] as $way)<button name="how" value="{{ $way }}" class="button button-plain cursor-pointer">{{ __("shopfront.by_hand.ways.$way") }}</button>@endforeach
                </div>
            </form>
        @endif
        {{-- Where all of it is asked for first, nothing is left for the rider. --}}
        @if ($pay['due'] === 0 || isset($pay['sums']['asked']))<p class="mt-3 text-small text-muted">{{ __($pay['due'] > 0 ? 'shopfront.bkash.rest' : 'shopfront.bkash.or') }}</p>@endif
    @endif
</section>
