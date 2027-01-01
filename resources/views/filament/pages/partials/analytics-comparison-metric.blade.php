@php
    $pending = $pending ?? false;
    $change = $prior > 0 ? round(($current - $prior) / $prior * 100, 1) : null;
    $tone = $current > $prior ? 'up' : ($current < $prior ? 'down' : 'flat');
    $comparison = $change === null
        ? ($current > 0 ? 'Mới phát sinh' : 'Không phát sinh')
        : (($change > 0 ? '+' : '').number_format($change, 1, ',', '.').'%');
@endphp
<x-filament::section class="shopee-admin-analytics__metric">
    <p class="shopee-admin-analytics__metric-label">{{ $label }}</p>
    <p class="shopee-admin-analytics__metric-value">
        @if ($pending)
            <span class="admin-shimmer inline-block h-6 w-20 align-middle" aria-hidden="true"></span>
        @else
            <span class="admin-report-value" @isset($rangeTargets) wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}" @endisset><span>{{ number_format($current, 0, ',', '.') }}</span></span>
        @endif
    </p>
    <p class="shopee-admin-analytics__metric-previous">
        Kỳ trước:
        @if ($pending)
            <span class="admin-shimmer inline-block h-3 w-12 align-middle" aria-hidden="true"></span>
            <span class="admin-shimmer inline-block h-4 w-16 align-middle" aria-hidden="true"></span>
        @else
            <span class="admin-report-value" @isset($rangeTargets) wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}" @endisset><span>{{ number_format($prior, 0, ',', '.') }}</span></span>
            <span class="admin-report-value shopee-admin-analytics__delta shopee-admin-analytics__delta--{{ $tone }}" @isset($rangeTargets) wire:loading.class.delay.short="admin-report-value-loading" wire:target="{{ $rangeTargets }}" @endisset><span>{{ $comparison }}</span></span>
        @endif
    </p>
</x-filament::section>
