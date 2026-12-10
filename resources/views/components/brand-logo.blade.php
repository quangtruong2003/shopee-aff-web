@props([
    'size' => 'md',
    'showText' => true,
    'name' => null,
    'subtitle' => null,
])

@php
    $brandName = $name ?: (class_exists(\App\Models\AppSetting::class) ? \App\Models\AppSetting::current()->brand_name : config('app.name', 'Shopee Cashback'));
    $boxClass = match ($size) {
        'sm' => 'w-8 h-8',
        'lg' => 'w-11 h-11',
        'xl' => 'w-14 h-14',
        default => 'w-9 h-9',
    };
    $textClass = match ($size) {
        'sm' => 'text-[15px]',
        'lg' => 'text-lg',
        'xl' => 'text-xl',
        default => 'text-[15px]',
    };
@endphp

<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-2.5 select-none']) }}>
    <img
        src="{{ asset('brand/logo-mark.svg') }}"
        alt="{{ $brandName }}"
        class="{{ $boxClass }} shrink-0 rounded-[26%] shadow-sm shadow-[#EE4D2D]/25 transition-transform duration-200 group-hover:scale-[1.03]"
        decoding="async"
    />
    @if ($showText)
        <span class="flex flex-col leading-tight min-w-0">
            <span class="font-bold {{ $textClass }} tracking-tight text-slate-900 truncate">{{ $brandName }}</span>
            @if ($subtitle)
                <span class="text-[11px] font-medium text-slate-500 truncate">{{ $subtitle }}</span>
            @endif
        </span>
    @endif
</span>
