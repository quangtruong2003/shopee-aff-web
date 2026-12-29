@php
    $withdrawalFee = (int) \App\Models\AppSetting::current()->withdrawal_fee_vnd;
    $withdrawalFeeLabel = $withdrawalFee === 0 ? '0đ phí' : 'phí '.number_format($withdrawalFee, 0, ',', '.').'đ';
@endphp
<section class="sp-trust-strip" aria-label="Cam kết minh bạch">
    <h2 class="sr-only">Cam kết minh bạch</h2>
    <ul class="sp-trust-grid">
        <li class="sp-trust-item"><x-ui-icon name="shield" /> Miễn phí 100%, không thu phí ẩn</li>
        <li class="sp-trust-item"><x-ui-icon name="bank" /> Rút về ngân hàng {{ $withdrawalFeeLabel }}</li>
        <li class="sp-trust-item"><x-ui-icon name="tag" /> Giữ nguyên giá &amp; voucher mua sắm</li>
    </ul>
</section>
