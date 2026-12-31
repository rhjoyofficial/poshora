@use('App\Support\Money')
<section id="pay" class="mt-6 rounded-box border border-line px-4 py-5">
    @if ($pay['said'])
        @php($words = __("shopfront.bkash.said.$pay[said]", ['amount' => Money::show($pay['amount'])]))
        <h2 class="text-h3 font-semibold">{{ $words[0] }}</h2>
        <p class="mt-1">{{ $words[1] }}</p>
        @if (! $pay['sure'])
            <form method="get" action="/o/{{ $order->token }}#pay"><button class="min-h-11 cursor-pointer font-semibold underline underline-offset-4">{{ __('shopfront.bkash.again') }}</button></form>
        @endif
    @endif
    @if ($pay['sums'])
        @isset ($pay['sums']['asked'])<p @class(['font-semibold', 'mt-4' => $pay['said']])>{{ __('shopfront.bkash.asked', ['amount' => Money::show($pay['sums']['asked'])]) }}</p>@endisset
        <div @class(['grid gap-3', 'mt-4' => $pay['said'] || isset($pay['sums']['asked'])])>
            @foreach ($pay['sums'] as $what => $amount)
                <form method="post" action="/o/{{ $order->token }}/pay">
                    <input type="hidden" name="once" value="{{ $pay['once'][$what] }}"><input type="hidden" name="what" value="{{ $what }}"><input type="hidden" name="amount" value="{{ $amount }}">
                    <button @class(['button w-full justify-between! px-4! py-2 text-left whitespace-normal! cursor-pointer', 'button-plain' => $what === 'all' && isset($pay['sums']['asked'])])>
                        <span>{{ __('shopfront.bkash.'.($what === 'asked' ? 'go_asked' : (isset($pay['sums']['asked']) ? 'go_all' : 'go'))) }}</span><span class="shrink-0 whitespace-nowrap">{{ __('shopfront.bkash.amount', ['amount' => Money::show($amount)]) }}</span>
                    </button>
                </form>
            @endforeach
        </div>
        <p class="mt-3 text-small text-muted">{{ __(isset($pay['sums']['asked']) ? 'shopfront.bkash.rest' : 'shopfront.bkash.or') }}</p>
    @endif
</section>
