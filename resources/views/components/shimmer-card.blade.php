@props([
    'id' => null,
    'hidden' => false,
])

<div
    @if ($id) id="{{ $id }}" @endif
    @if ($hidden) hidden @endif
    {{ $attributes->class('converter-result') }}
    aria-hidden="true"
>
    <div class="result-heading">
        <span class="shimmer h-4 w-40 max-w-[52%]"></span>
        <span class="shimmer-soft h-4 w-24 max-w-[38%]"></span>
    </div>
    <div class="result-product">
        <div class="result-thumb shimmer"></div>
        <div class="space-y-2 py-1">
            <div class="shimmer-soft h-3 w-28 max-w-full"></div>
            <div class="shimmer h-4 w-full"></div>
            <div class="shimmer h-4 w-3/4"></div>
            <div class="shimmer-soft h-4 w-20 max-w-full"></div>
        </div>
    </div>
    <div class="result-actions">
        <div class="shimmer h-11"></div>
        <div class="shimmer-soft h-11 w-24"></div>
    </div>
</div>
