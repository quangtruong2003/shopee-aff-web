@php
    $shareSetting = $setting ?? $appSetting ?? \App\Models\AppSetting::current();
    $shareBrandName = $shareSetting->brand_name ?: config('seo.site_name', 'Hoàn Tiền Mua Sắm');
    $sharePrimaryColor = $shareSetting->effectiveBrandPrimaryColor();
    $shareUser = auth()->user();
    $shareReferralCode = ($shareUser !== null && $shareSetting->isReferralEnabled()) ? (string) $shareUser->referral_code : '';
    $shareReferralBase = $shareReferralCode !== '' ? url('/r/' . $shareReferralCode) : '';
@endphp
<dialog id="viral-share-card-dialog"
    class="order-detail-panel growth-dialog growth-share-dialog"
    aria-labelledby="viral-share-card-title"
    data-brand-name="{{ $shareBrandName }}"
    data-brand-primary="{{ $sharePrimaryColor }}"
    data-site-origin="{{ rtrim($shareSetting->effectiveSeoOrigin(), '/') }}"
    data-referral-code="{{ $shareReferralCode }}"
    data-referral-base="{{ $shareReferralBase }}">
    <header class="order-panel-head">
        <h2 id="viral-share-card-title">Tạo thẻ chia sẻ</h2>
        <button type="button" class="btn btn-ghost btn-icon" data-share-card-close aria-label="Đóng cửa sổ thẻ chia sẻ">
            <x-ui-icon name="close" />
        </button>
    </header>
    <div class="growth-dialog-body">
        <div class="growth-canvas-frame">
            <canvas id="viral-share-card-canvas" width="960" height="540" role="img" aria-label="Bản xem trước thẻ chia sẻ có mã QR"></canvas>
        </div>
        <div class="form-field">
            <label for="viral-share-card-url">Đường dẫn chia sẻ gắn mã QR</label>
            <div class="growth-copy-row">
                <input id="viral-share-card-url" type="text" readonly class="field-input num-tabular" value="" aria-label="Đường dẫn chia sẻ">
                <button type="button" class="btn btn-secondary" data-copy-target="#viral-share-card-url" data-copy-toast="Đã sao chép đường dẫn chia sẻ.">
                    <x-ui-icon name="copy" /> <span data-copy-label>Chép link</span>
                </button>
            </div>
            @if($shareReferralCode !== '')
                <p class="field-hint">Mã QR trên ảnh tự động gắn mã giới thiệu <strong class="num-tabular">{{ $shareReferralCode }}</strong> của bạn.</p>
            @else
                <p class="field-hint">Đăng nhập để tự động gắn mã giới thiệu cá nhân lên thẻ chia sẻ.</p>
            @endif
        </div>
        <div class="growth-dialog-actions">
            <button type="button" class="btn btn-secondary" data-share-card-native>
                <x-ui-icon name="share" /> Chia sẻ
            </button>
            <button type="button" class="btn btn-primary" data-share-card-download>
                <x-ui-icon name="download" /> Tải ảnh PNG
            </button>
        </div>
    </div>
</dialog>
