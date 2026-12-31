<div class="admin-report-plot__mobile-axis" aria-hidden="true">
    @foreach ($ticks as $index => $tick)
        @if ($loop->first || $loop->last || $index === intdiv(count($ticks), 2))
            <span style="--tick-top: {{ round(100 * $tick['y'] / $canvasHeight, 3) }}%">{{ $tick['label'] }}</span>
        @endif
    @endforeach
</div>
