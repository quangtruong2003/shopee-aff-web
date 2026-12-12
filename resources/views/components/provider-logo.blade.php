@props(['provider'])
@if($provider === 'google')
<img src="{{ asset('brand/google-g.png') }}" class="provider-logo" width="20" height="20" alt="" aria-hidden="true">
@elseif($provider === 'telegram')
<img src="{{ asset('brand/telegram.svg') }}" class="provider-logo" width="20" height="20" alt="" aria-hidden="true">
@endif
