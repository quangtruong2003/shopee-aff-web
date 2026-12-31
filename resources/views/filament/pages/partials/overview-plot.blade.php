@php
    /** @var string $plotId */
    /** @var string $plotTitle */
    /** @var string $metricDisplay */
    /** @var list<array{date: string, amount: int}> $plotSeries */
    /** @var int $plotMax */
    /** @var string $plotFormat currency|number */
    $plotSeries = array_values($plotSeries);
    $count = max(1, count($plotSeries));
    $isCurrency = ($plotFormat ?? 'currency') === 'currency';
    $labels = collect($plotSeries)
        ->map(fn (array $day): string => $day['date'].' · '.number_format((int) $day['amount'], 0, ',', '.').($isCurrency ? ' ₫' : ' link'))
        ->values()
        ->all();
@endphp
<div class="admin-sheet admin-plotbox">
    <div class="admin-plotbox__metric">
        <div class="admin-small admin-mid">{{ $plotTitle }}</div>
        <div class="admin-metric">{{ $metricDisplay }}</div>
    </div>
    <div
        class="admin-plot"
        id="admin-plot-{{ $plotId }}"
        role="slider"
        tabindex="0"
        aria-label="{{ $plotTitle }} theo ngày"
        aria-valuemin="1"
        aria-valuemax="{{ $count }}"
        aria-valuenow="{{ $count }}"
        aria-valuetext="{{ $labels[$count - 1] ?? '' }}"
        data-admin-plot
        data-labels='@json($labels)'
        data-series='@json(array_map(fn (array $day): int => (int) $day['amount'], $plotSeries))'
        data-max="{{ max(1, (int) $plotMax) }}"
        data-format="{{ $plotFormat ?? 'currency' }}"
    >
        <svg class="admin-plot__svg" height="132" aria-hidden="true"></svg>
        <div class="admin-plot__tip" role="status" hidden></div>
    </div>
</div>
