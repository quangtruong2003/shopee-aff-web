@props([
    'rows' => 4,
    'variant' => 'order',
])

<div {{ $attributes->merge(['class' => 'space-y-3']) }} aria-hidden="true">
    @for ($i = 0; $i < (int) $rows; $i++)
        @if ($variant === 'compact')
            <div class="flex items-center justify-between gap-3 p-3.5 rounded-xl border border-slate-200/80 bg-white">
                <div class="min-w-0 flex-1 space-y-2">
                    <div class="shimmer h-4 w-3/4 max-w-[240px]"></div>
                    <div class="shimmer-soft h-3 w-1/2 max-w-[160px]"></div>
                </div>
                <div class="shimmer h-9 w-24 rounded-lg shrink-0"></div>
            </div>
        @elseif ($variant === 'ledger')
            <div class="flex items-center justify-between gap-4 p-4 rounded-xl border border-slate-200/80 bg-white">
                <div class="flex items-center gap-3 min-w-0 flex-1">
                    <div class="shimmer w-9 h-9 rounded-xl shrink-0"></div>
                    <div class="space-y-2 min-w-0 flex-1">
                        <div class="shimmer h-4 w-48 max-w-full"></div>
                        <div class="shimmer-soft h-3 w-32 max-w-full"></div>
                    </div>
                </div>
                <div class="space-y-2 text-right shrink-0">
                    <div class="shimmer h-4 w-20 ml-auto"></div>
                    <div class="shimmer-soft h-3 w-16 ml-auto"></div>
                </div>
            </div>
        @else
            <div class="p-4 rounded-xl border border-slate-200/80 bg-white space-y-3">
                <div class="flex items-start justify-between gap-3">
                    <div class="space-y-2 min-w-0 flex-1">
                        <div class="shimmer h-4 w-4/5 max-w-[300px]"></div>
                        <div class="shimmer-soft h-3 w-36 max-w-full"></div>
                    </div>
                    <div class="shimmer h-6 w-24 rounded-full shrink-0"></div>
                </div>
                <div class="flex items-center justify-between pt-2 border-t border-slate-100">
                    <div class="shimmer-soft h-3.5 w-28"></div>
                    <div class="shimmer h-4 w-24"></div>
                </div>
            </div>
        @endif
    @endfor
</div>
