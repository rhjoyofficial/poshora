@use('App\Support\Barcode')
@use('App\Support\Money')
@use('App\Support\Phone')
@php($amount = Money::show($order->toCollect()))
@php($size = match (true) { strlen($amount) > 12 => 'longest', strlen($amount) > 9 => 'long', default => '' })
<article class="sheet label{{ mb_strlen($order->name.$order->address) > (isset($parcels[$order->id]) ? 130 : 170) ? ' long' : '' }}">
    <p class="from">{{ $shop->name }}</p>
    @if ($parcel = $parcels[$order->id] ?? null)
        <div class="by"><p><b>{{ $parcel->courierLabel() }}</b><span>{{ $parcel->code }}</span></p>{!! Barcode::svg((string) $parcel->code) !!}</div>
    @endif
    <div class="to">
        <p class="name">{{ $order->name }}</p>
        <p class="phone">{{ Phone::local($order->phone) }}</p>
        @if ($order->phone2)<p class="address">{{ __('ui.order.phone2_short') }}: {{ Phone::local($order->phone2) }}</p>@endif
        <p class="address">{{ $order->address }}</p>
    </div>
    <div class="take">
        <p><span>{{ __('ui.order.collect') }}</span><b class="{{ $size }}">৳ {{ $amount }}</b></p>
        {{-- One barcode on a parcel. A rider with two of them scans the wrong one. --}}
        @unless ($parcel)<div>{!! Barcode::svg((string) $order->number) !!}<span>{{ $order->number }}</span></div>@endunless
    </div>
    {{-- What does not fit is counted in print.ts, so no line is lost without a word. --}}
    <ul data-more="{{ __('ui.order.more_goods', ['count' => '#']) }}">
        @foreach ($order->lines as $line)
            <li>{{ implode(', ', array_filter([$line->name, $line->label])) }} x {{ $line->quantity }}</li>
        @endforeach
    </ul>
    <footer>
        <p><b>{{ __('ui.order.number', ['number' => $order->number]) }}</b><b>{{ __('ui.order.all_pieces', ['count' => $order->lines->sum('quantity')]) }}</b></p>
        @if ($front->shown('address') || $front->shown('phone'))
            <p>{{ __('ui.order.return_to', ['where' => implode(', ', array_filter([$front->shown('address'), $front->shown('phone') ? Phone::local($front->shown('phone')) : null]))]) }}</p>
        @endif
    </footer>
</article>
