<x-filament::section :heading="$heading" class="admin-skel-report-range">
    <div class="shopee-admin-analytics__range-form">
        <div class="shopee-admin-analytics__presets">
            @foreach ([4.5, 4, 4, 5] as $w)
                <span class="admin-shimmer" style="width: {{ $w }}rem; height: 2.25rem;"></span>
            @endforeach
        </div>
        <div class="shopee-admin-analytics__range-fields">
            @foreach ([0, 1] as $field)
                <div class="admin-skel-field">
                    <span class="admin-shimmer" style="width: 4rem; height: .8rem;"></span>
                    <span class="admin-shimmer" style="width: 100%; height: 2.25rem;"></span>
                </div>
            @endforeach
            <span class="admin-shimmer" style="height: 2.25rem;"></span>
            <span class="admin-shimmer" style="height: 2.25rem;"></span>
        </div>
    </div>
</x-filament::section>
