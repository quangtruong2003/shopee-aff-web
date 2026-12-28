@php
    $withdrawalFee = (int) \App\Models\AppSetting::current()->withdrawal_fee_vnd;
    $withdrawalFeeLabel = $withdrawalFee === 0 ? '0đ phí' : 'phí '.number_format($withdrawalFee, 0, ',', '.').'đ';
@endphp
<section class="sp-trust-strip" aria-label="Cam kết minh bạch">
    <h2 class="sr-only">Cam kết minh bạch</h2>
    <ul class="sp-trust-grid">
        <li class="sp-trust-item">
            <span class="sp-trust-icon" aria-hidden="true"><x-ui-icon name="shield" /></span>
            <div class="sp-trust-body">
                <h3>Miễn phí 100%, không thu phí ẩn</h3>
                <p>Không bao giờ yêu cầu nạp tiền, mua gói hay làm nhiệm vụ. Tiền hoàn được chia trực tiếp từ hoa hồng đối tác Shopee.</p>
            </div>
        </li>
        <li class="sp-trust-item">
            <span class="sp-trust-icon" aria-hidden="true"><x-ui-icon name="bank" /></span>
            <div class="sp-trust-body">
                <h3>Rút về ngân hàng {{ $withdrawalFeeLabel }}</h3>
                <p>Chuyển khoản trực tiếp qua VietQR tới mọi ngân hàng Việt Nam, lịch sử đối soát minh bạch từng đồng.</p>
            </div>
        </li>
        <li class="sp-trust-item">
            <span class="sp-trust-icon" aria-hidden="true"><x-ui-icon name="tag" /></span>
            <div class="sp-trust-body">
                <h3>Giữ nguyên giá &amp; voucher Shopee</h3>
                <p>Mua trực tiếp trên ứng dụng Shopee chính chủ, không tăng giá và vẫn dùng đủ mã giảm giá, Freeship.</p>
            </div>
        </li>
    </ul>
</section>
