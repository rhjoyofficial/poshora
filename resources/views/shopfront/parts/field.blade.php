@php($problem = $problems[$name] ?? null)
<div>
    <label for="{{ $name }}" class="mb-1.5 block text-small font-semibold">{{ __("shopfront.field.$name") }}</label>
    <input id="{{ $name }}" name="{{ $name }}" type="{{ $type ?? 'text' }}" value="{{ $typed[$name] }}" maxlength="{{ $most }}" autocomplete="{{ $complete }}" class="field" @isset($keys) inputmode="{{ $keys }}" @endisset @isset($from) min="{{ $from }}" max="{{ $to }}" @endisset
        @if ($problem) aria-invalid="true" @endif @if ($problem || isset($help) || ($keep ?? false)) aria-describedby="{{ $problem ? "$name-problem" : (isset($help) ? "$name-help" : 'keep') }}" @endif
        @if ($wrong === $name) autofocus @endif @if ($keep ?? false) data-keep @endif>
    @if ($problem)
        <p id="{{ $name }}-problem" class="mt-1.5 text-small text-bad">{{ $problem }}</p>
    @elseif (isset($help))
        <p id="{{ $name }}-help" class="mt-1.5 text-small text-muted">{{ $help }}</p>
    @endif
</div>
