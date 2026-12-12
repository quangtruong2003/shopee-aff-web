@props(['user'])

@php($avatars = $user->avatarUrls())
<span {{ $attributes->class('user-avatar') }} aria-hidden="true">
    <span class="user-avatar-initial">{{ mb_strtoupper(mb_substr(trim($user->name), 0, 1)) ?: '?' }}</span>
    @if (count($avatars))
        <img src="{{ $avatars[0] }}" @if(isset($avatars[1])) data-avatar-fallback="{{ $avatars[1] }}" @endif data-user-avatar alt="" width="44" height="44" decoding="async" referrerpolicy="no-referrer">
    @endif
</span>
