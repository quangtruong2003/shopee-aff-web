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
        <div class="admin-metric">
            @if ($plotId === 'credited')
                <span style="display:grid;min-inline-size:0">
                    <span style="grid-area:1/1;min-inline-size:0">
                        <x-admin.pending-value :intrinsic-neutral="true" target="setDays,$refresh" size="medium" pending="checking" visible="showPending && !longPending">{{ $metricDisplay }}</x-admin.pending-value>
                    </span>
                    <span x-cloak x-show="checking && longPending" aria-hidden="true" style="grid-area:1/1;align-self:center;font-size:.68em;line-height:1">Vẫn đang chờ</span>
                </span>
            @else
                <x-admin.pending-value :intrinsic-neutral="true" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">{{ $metricDisplay }}</x-admin.pending-value>
            @endif
        </div>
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
        x-bind:inert="checking"
        x-bind:aria-hidden="checking ? 'true' : null"
    >
        <svg class="admin-plot__svg" height="132" aria-hidden="true" x-bind:style="checking ? { visibility: 'hidden' } : {}"></svg>
        <div class="admin-plot__tip" role="status" hidden x-bind:style="checking ? { visibility: 'hidden' } : {}"></div>
        <span class="admin-shimmer rounded-sm" x-cloak x-show="showPending" aria-hidden="true" style="position:absolute;inset:0;pointer-events:none"></span>
    </div>
</div>
