@props([
    'target',
    'size' => 'medium',
    'align' => 'start',
    'intrinsicNeutral' => false,
    'pending' => null,
    'visible' => null,
])

@php
    $justifySelf = $align === 'end' ? 'end' : 'start';
    $hostPosition = $intrinsicNeutral ? ';position:relative' : '';
    $decorationLayout = $intrinsicNeutral
        ? 'position:absolute;inset-block-start:50%;inset-inline-'.$justifySelf.':0;transform:translateY(-50%);pointer-events:none'
        : 'grid-area:1/1;align-self:center;justify-self:'.$justifySelf;
    $inlineSize = match ($size) {
        'short' => '4em',
        'long' => '12em',
        default => '7em',
    };
@endphp

{{-- The existing value and its decorative mask share one line box. No data is requested by the mask. --}}
<span {{ $attributes }} data-admin-pending-value style="display:grid;min-inline-size:0;min-block-size:1lh;grid-template-columns:minmax(0,1fr){{ $hostPosition }}">
    <span style="grid-area:1/1;min-inline-size:0"
        @if ($pending !== null)
            x-bind:class="{{ $pending }} ? 'admin-pending-value-hidden' : ''"
        @else
            wire:loading.class="admin-pending-value-hidden"
            wire:target="{{ $target }}"
        @endif
    >{{ $slot }}</span>
    <span
        @if ($visible !== null)
            x-show="{{ $visible }}"
            x-cloak
        @else
            wire:loading.inline-block.delay.short
            wire:target="{{ $target }}"
        @endif
        class="admin-shimmer rounded-sm"
        style="{{ $decorationLayout }};inline-size:{{ $inlineSize }};max-inline-size:100%;block-size:.72em"
        aria-hidden="true"
    ></span>
</span>
