@use('App\Modules\Bookings\Booking')
@use('App\Modules\Shopfront\Site')
@use('Illuminate\Support\Carbon')
@php
    $wrong = array_key_first(array_diff_key($problems, ['top' => 1]));
    $ask = $section['ask'];
    $today = Carbon::now('Asia/Dhaka');
@endphp
<form id="book" method="post" action="/book" novalidate class="grid gap-5">
    {{-- Enter in a text field presses the first button of a form, and that must be "send". --}}
    <button class="hidden" tabindex="-1" aria-hidden="true"></button>
    @isset($problems['top'])<p role="alert" class="rounded-box bg-bad-soft px-4 py-3 text-bad">{{ $problems['top'] }}</p>@endisset
    @include('shopfront.parts.field', ['name' => 'name', 'complete' => 'name', 'most' => 80])
    @include('shopfront.parts.field', ['name' => 'phone', 'type' => 'tel', 'complete' => 'tel', 'most' => 30])
    @if (in_array('date', $ask, true) || in_array('time', $ask, true))
        <div class="grid gap-5 {{ in_array('date', $ask, true) && in_array('time', $ask, true) ? 'sm:grid-cols-2' : '' }}">
            @if (in_array('date', $ask, true)) @include('shopfront.parts.field', ['name' => 'day', 'type' => 'date', 'complete' => 'off', 'most' => 10, 'from' => $today->format('Y-m-d'), 'to' => Booking::lastDay()]) @endif
            @if (in_array('time', $ask, true)) @include('shopfront.parts.field', ['name' => 'at', 'type' => 'time', 'complete' => 'off', 'most' => 5]) @endif
        </div>
    @endif
    @if (in_array('people', $ask, true)) @include('shopfront.parts.field', ['name' => 'people', 'complete' => 'off', 'most' => 5, 'keys' => 'numeric']) @endif
    @if (in_array('message', $ask, true))
        <div>
            <label for="message" class="mb-1.5 block text-small font-semibold">{{ __('shopfront.field.message') }}</label>
            <textarea id="message" name="message" rows="3" maxlength="500" class="field" @if ($front->site === Site::Doctor) aria-describedby="message-help" @endif>{{ $typed['message'] }}</textarea>
            @if ($front->site === Site::Doctor)<p id="message-help" class="mt-1.5 text-small text-muted">{{ __('shopfront.book.illness') }}</p>@endif
        </div>
    @endif
    <div>
        <button class="button w-full md:w-auto">{{ __('shopfront.book.send') }}</button>
        <p class="mt-2 text-small text-muted">{{ __('shopfront.book.calls') }}</p>
    </div>
</form>
