@use('App\Modules\Catalogue\PhotoStore')
@use('App\Modules\Shopfront\Clock')
@use('App\Support\Money')
@use('App\Support\Phone')
<article class="sheet {{ $paper }}">
    <header>
        @if ($front->logo)<img src="{{ PhotoStore::url($front->logo, 480) }}" alt="{{ $front->logo_alone ? $shop->name : '' }}" class="logo">@endif
        @if (! $front->logo || ! $front->logo_alone)<h2>{{ $shop->name }}</h2>@endif
        @if ($front->motto)<p>{{ $front->motto }}</p>@endif
        @if ($front->shown('address'))<p>{{ $front->shown('address') }}</p>@endif
        @if ($front->shown('phone'))<p>{{ Phone::local($front->shown('phone')) }}</p>@endif
        @if ($front->shown('licence'))<p>{{ __('ui.contact.licence') }}: {{ $front->shown('licence') }}</p>@endif
    </header>
    <section class="who">
        <p><span>{{ __('ui.order.number', ['number' => $order->number]) }}</span><span>{{ Clock::day($order->created_at) }}, {{ Clock::hour($order->created_at) }}</span></p>
        <p><span>{{ $order->name }}</span><span>{{ Phone::local($order->phone) }}</span></p>
        @if ($paper === 'a4')<p><span>{{ $order->address }}</span></p>@endif
    </section>
    <table>
        <thead><tr><th>{{ __('ui.order.goods') }}</th><th>{{ __('ui.order.pieces') }}</th><th>{{ __('ui.col_price') }}</th><th>{{ __('ui.order.total') }}</th></tr></thead>
        <tbody>
            @foreach ($order->lines as $line)
                <tr>
                    <td>{{ implode(', ', array_filter([$line->name, $line->label])) }}</td>
                    <td>{{ $line->quantity }}</td>
                    <td>{{ Money::show($line->price) }}</td>
                    <td>{{ Money::show($line->price * $line->quantity) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <dl>
        <div><dt>{{ __('ui.order.goods') }}</dt><dd>{{ Money::show($order->subtotal) }}</dd></div>
        @if ($order->discount > 0)<div><dt>{{ __('ui.order.coupon', ['code' => $order->coupon_code]) }}</dt><dd>- {{ Money::show($order->discount) }}</dd></div>@endif
        @if ($order->lowered > 0)<div><dt>{{ __('ui.order.bill_off') }}</dt><dd>- {{ Money::show($order->lowered) }}</dd></div>@endif
        <div><dt>{{ __('ui.order.delivery') }}</dt><dd>{{ Money::show($order->delivery) }}</dd></div>
        @if ($order->untaken > 0)<div><dt>{{ __('shopfront.untaken') }}</dt><dd>- {{ Money::show($order->untaken) }}</dd></div>@endif
        <div class="total"><dt>{{ __('ui.order.total') }}</dt><dd>৳ {{ Money::show($order->total) }}</dd></div>
        @if ($order->paid > 0)
            <div><dt>{{ __('ui.order.paid') }}</dt><dd>- {{ Money::show($order->paid) }}</dd></div>
            <div class="total"><dt>{{ __('ui.order.bill_left') }}</dt><dd>৳ {{ Money::show($order->toCollect()) }}</dd></div>
        @endif
    </dl>
    @if ($front->bill_foot)<footer>{{ $front->bill_foot }}</footer>@endif
</article>
