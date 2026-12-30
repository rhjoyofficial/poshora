@use('App\Support\Money')
@if ($front->delivers())
{{ __('shopfront.delivery_line', ['dhaka' => Money::show($front->delivery_dhaka), 'outside' => Money::show($front->delivery_outside)]) }}
@if ($front->free_from) {{ __('shopfront.free_from', ['sum' => Money::show($front->free_from)]) }}@endif
@endif
