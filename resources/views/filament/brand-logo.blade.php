@php
    $brandName = \App\Models\AppSetting::current()->brand_name ?: 'Shopee Cashback';
@endphp
<div style="display: inline-flex; align-items: center; gap: 0.625rem;">
    <img
        src="{{ \App\Support\PublicAsset::url('brand/logo-mark.svg') }}"
        alt="{{ $brandName }}"
        style="width: 2rem; height: 2rem; border-radius: 0.55rem; flex-shrink: 0; box-shadow: 0 2px 8px rgba(238, 77, 45, 0.25);"
    />
    <div style="display: flex; flex-direction: column; line-height: 1.15; text-align: left;">
        <span style="font-weight: 700; font-size: 0.95rem; letter-spacing: -0.015em;">{{ $brandName }}</span>
        <span style="font-size: 0.68rem; font-weight: 600; opacity: 0.65; letter-spacing: 0.04em; text-transform: uppercase;">Admin</span>
    </div>
</div>
