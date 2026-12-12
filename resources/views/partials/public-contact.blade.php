<section @if($shell ?? false) data-page-variant="contact" @endif class="w-full mx-auto max-w-3xl space-y-5">
    <header class="space-y-2">
        <h1 class="page-title">Liên hệ hỗ trợ</h1>
        <p class="page-description">Kênh hỗ trợ của nền tảng Hoàn Tiền Shopee.</p>
    </header>
    <section class="space-y-3">
        <h2 class="section-title">Thông tin liên hệ</h2>
        <p>Người vận hành: <a class="text-link" href="{{ route('seo.about') }}#nguoi-phu-trach">{{ config('seo.identity.operator') }}</a></p>
        <div class="border rounded-md p-4 space-y-2">
            <h3 class="font-semibold">Zalo</h3>
            <p>{{ config('seo.identity.zalo_number') }}</p>
            <a class="btn btn-primary" href="https://zalo.me/{{ config('seo.identity.zalo_number') }}" rel="noopener noreferrer" target="_blank">Nhắn tin qua Zalo</a>
        </div>
        <div class="border rounded-md p-4 space-y-2">
            <h3 class="font-semibold">Email</h3>
            <a class="text-link break-all" href="mailto:{{ config('seo.identity.email') }}">{{ config('seo.identity.email') }}</a>
        </div>
    </section>
    <section class="space-y-3">
        <h2 class="section-title">Chuẩn bị thông tin khi cần hỗ trợ</h2>
        <p>Để kiểm tra đơn hoàn tiền, chuẩn bị mã đơn, ngày đặt hàng và trạng thái ghi nhận trong tài khoản. Khi báo lỗi nội dung, gửi đường dẫn bài viết và mô tả thông tin cần đính chính.</p>
        <p>Không cung cấp OTP, mật khẩu hoặc toàn bộ thông tin ngân hàng qua tin nhắn.</p>
        <a class="text-link" href="{{ route('seo.cashback-policy') }}">Xem điều kiện hoàn tiền</a>
    </section>
</section>
