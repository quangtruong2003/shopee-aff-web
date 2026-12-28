@props([
    'size' => 'md',
    'showText' => true,
    'name' => null,
    'subtitle' => null,
])

@php
    $setting = class_exists(\App\Models\AppSetting::class) ? \App\Models\AppSetting::current() : null;
    $brandName = $name ?: ($setting?->brand_name ?: config('seo.site_name', 'Hoàn Tiền Mua Sắm'));
    $logoUrl = $setting?->effectiveBrandLogoUrl() ?: \App\Support\PublicAsset::url('brand/logo-mark.svg');
    $boxClass = match ($size) {
        'sm' => 'size-8',
        'lg' => 'size-11',
        'xl' => 'size-14',
        default => 'size-9',
    };
    $pixelSize = match ($size) {
        'sm' => 32,
        'lg' => 44,
        'xl' => 56,
        default => 36,
    };
    $textClass = match ($size) {
        'sm' => 'text-[15px]',
        'lg' => 'text-lg',
        'xl' => 'text-xl',
        default => 'text-[15px]',
    };
@endphp

<span {{ $attributes->class('inline-flex min-w-0 items-center gap-2 select-none') }}>
    <img
        src="{{ $logoUrl }}"
        alt="{{ $showText ? '' : $brandName }}"
        @if ($showText) aria-hidden="true" @endif
        width="{{ $pixelSize }}"
        height="{{ $pixelSize }}"
        class="{{ $boxClass }} shrink-0 rounded-md"
        decoding="async"
    />
    @if ($showText)
        <span class="flex flex-col leading-tight min-w-0">
            <span class="truncate font-bold {{ $textClass }} tracking-tight text-foreground">{{ $brandName }}</span>
            @if ($subtitle)
                <span class="truncate text-[11px] font-medium text-muted-foreground">{{ $subtitle }}</span>
            @endif
        </span>
    @endif
</span>
