@php
    use Filament\Support\View\ComponentAttributeBag;
@endphp

<div
    role="status"
    aria-busy="true"
    aria-label="Đang tải chỉ số vận hành"
    data-admin-widget-skeleton="dashboard-stats"
    {{
        (new ComponentAttributeBag)
            ->gridColumn($columnSpan ?? 'full', $columnStart ?? [])
            ->class(['fi-wi-widget', 'fi-wi-stats-overview', 'admin-skel-region'])
    }}
>
    <span class="fi-sr-only">Đang tải chỉ số tài chính và vận hành…</span>

    <div aria-hidden="true" class="grid grid-cols-2 gap-6 lg:grid-cols-4">
        @foreach ([
            ['label' => 'w-28', 'value' => 'w-24', 'desc' => 'w-40'],
            ['label' => 'w-24', 'value' => 'w-32', 'desc' => 'w-44'],
            ['label' => 'w-32', 'value' => 'w-32', 'desc' => 'w-36'],
            ['label' => 'w-36', 'value' => 'w-32', 'desc' => 'w-40'],
        ] as $card)
            <div class="fi-wi-stats-overview-stat admin-shimmer--card" data-admin-kpi-skeleton="true">
                <div class="fi-wi-stats-overview-stat-content space-y-3">
                    <div class="fi-wi-stats-overview-stat-label-ctn flex items-center gap-2">
                        <span class="admin-shimmer admin-shimmer--circle h-5 w-5 shrink-0"></span>
                        <span class="admin-shimmer h-3.5 {{ $card['label'] }} max-w-full"></span>
                    </div>
                    <div class="admin-shimmer h-8 {{ $card['value'] }} max-w-full rounded-md"></div>
                    <div class="admin-shimmer h-3.5 {{ $card['desc'] }} max-w-full"></div>
                </div>
            </div>
        @endforeach
    </div>
</div>
