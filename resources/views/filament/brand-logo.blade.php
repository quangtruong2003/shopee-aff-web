@php
    $setting = null;
    try {
        $setting = \App\Models\AppSetting::current();
    } catch (\Throwable) {
        $setting = null;
    }

    $brandName = trim((string) ($setting?->brand_name ?: 'Shopee Cashback'));
    $brandBadge = ($setting && method_exists($setting, 'effectiveAdminBrandLabel'))
        ? $setting->effectiveAdminBrandLabel()
        : 'QUẢN TRỊ';
    $customLogo = ($setting && method_exists($setting, 'effectiveBrandLogoUrl'))
        ? $setting->effectiveBrandLogoUrl()
        : null;
    $logoUrl = filled($customLogo)
        ? $customLogo
        : \App\Support\PublicAsset::url('brand/logo-mark.svg');
@endphp
<div class="shopee-admin-brand">
    <img
        src="{{ $logoUrl }}"
        alt="{{ $brandName }}"
        width="32"
        height="32"
        decoding="async"
        class="shopee-admin-brand__mark"
    />
    <div class="shopee-admin-brand__copy">
        <span class="shopee-admin-brand__name">{{ $brandName }}</span>
        <span class="shopee-admin-brand__badge">{{ $brandBadge }}</span>
    </div>
</div>
