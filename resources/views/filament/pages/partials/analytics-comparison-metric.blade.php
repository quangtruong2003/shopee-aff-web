@php
    $change = $prior > 0 ? round(($current - $prior) / $prior * 100, 1) : null;
    $tone = $current > $prior ? 'up' : ($current < $prior ? 'down' : 'flat');
    $comparison = $change === null
        ? ($current > 0 ? 'Mới phát sinh' : 'Không phát sinh')
        : (($change > 0 ? '+' : '').number_format($change, 1, ',', '.').'%');
@endphp
<x-filament::section class="shopee-admin-analytics__metric">
    <p class="shopee-admin-analytics__metric-label">{{ $label }}</p>
    <p class="shopee-admin-analytics__metric-value">{{ number_format($current, 0, ',', '.') }}</p>
    <p class="shopee-admin-analytics__metric-previous">
        Kỳ trước: {{ number_format($prior, 0, ',', '.') }}
        <span class="shopee-admin-analytics__delta shopee-admin-analytics__delta--{{ $tone }}">{{ $comparison }}</span>
    </p>
</x-filament::section>
