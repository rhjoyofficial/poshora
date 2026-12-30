@use('App\Support\Barcode')
@use('App\Support\Money')
@use('App\Support\Phone')
<article class="sheet label">
    <p class="from">{{ $shop->name }}</p>
    <div class="to">
        <p class="name">{{ $order->name }}</p>
        <p class="phone">{{ Phone::local($order->phone) }}</p>
        <p class="address">{{ $order->address }}</p>
    </div>
    <div class="take">
        <p><span>{{ __('ui.order.collect') }}</span><b>৳ {{ Money::show($order->toCollect()) }}</b></p>
        <div>{!! Barcode::svg((string) $order->number) !!}<span>{{ $order->number }}</span></div>
    </div>
    <ul>
        @foreach ($order->lines->take(5) as $line)
            <li>{{ implode(', ', array_filter([$line->name, $line->label])) }} x {{ $line->quantity }}</li>
        @endforeach
        @if ($order->lines->count() > 5)<li>{{ __('ui.order.more_goods', ['count' => $order->lines->count() - 5]) }}</li>@endif
    </ul>
    <footer>
        <p><b>{{ __('ui.order.number', ['number' => $order->number]) }}</b></p>
        @if ($front->shown('address') || $front->shown('phone'))
            <p>{{ __('ui.order.return_to', ['where' => implode(', ', array_filter([$front->shown('address'), $front->shown('phone') ? Phone::local($front->shown('phone')) : null]))]) }}</p>
        @endif
    </footer>
</article>
