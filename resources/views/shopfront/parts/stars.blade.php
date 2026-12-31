{{-- The number stands in words for whoever cannot see the picture. --}}
<span class="inline-flex" role="img" aria-label="{{ __('shopfront.review.of_five', ['count' => $stars]) }}">@for ($i = 1; $i <= 5; $i++)<span class="{{ $i <= round($stars) ? '' : 'text-line' }}">@include('icons.star')</span>@endfor</span>
