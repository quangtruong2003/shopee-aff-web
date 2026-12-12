<article @if($shell ?? false) data-page-variant="cashback-policy" @endif class="w-full mx-auto max-w-3xl space-y-6 leading-relaxed">
    <header>
        <h1 class="page-title">Điều kiện nhận hoàn tiền Shopee</h1>
        <p class="page-description">Tìm hiểu cách đơn hàng được ghi nhận, xác nhận và chuyển vào số dư khả dụng.</p>
    </header>
    <section class="space-y-3">
        <h2 class="section-title">Ghi nhận đơn hàng</h2>
        <p>Đăng nhập trước khi tạo hoặc mở liên kết hoàn tiền. Đơn hàng cần được hệ thống tiếp thị liên kết ghi nhận và đối soát thành công. Tiền hoàn dự kiến không phải cam kết về khoản tiền cuối cùng.</p>
        <p>Đơn bị hủy, trả hàng, không đủ điều kiện hoặc không được ghi nhận có thể không phát sinh tiền hoàn. Nếu dữ liệu đối soát thay đổi, trạng thái và số tiền hoàn có thể được điều chỉnh.</p>
    </section>
    <section class="space-y-3">
        <h2 class="section-title">Theo dõi trạng thái và rút tiền</h2>
        <p>Tiền hoàn có thể ở trạng thái chờ xác nhận trước khi chuyển sang số dư khả dụng. Yêu cầu rút tiền phụ thuộc vào số dư và điều kiện được hiển thị trong ví tại thời điểm thực hiện.</p>
        <p>Thời điểm xác nhận phụ thuộc vào đối soát từ chương trình tiếp thị liên kết; không nên xem tiền hoàn đang chờ là số dư đã được xác nhận.</p>
        @php($settings = \App\Models\AppSetting::current())
        <p>Hạn mức đang áp dụng: lần rút đầu tối thiểu {{ number_format($settings->first_withdrawal_min_vnd, 0, ',', '.') }}đ, các lần sau tối thiểu {{ number_format($settings->subsequent_withdrawal_min_vnd, 0, ',', '.') }}đ. Phí rút đang cấu hình: {{ number_format($settings->withdrawal_fee_vnd, 0, ',', '.') }}đ. Kiểm tra số tiền thực nhận trước khi xác nhận.</p>
        <p>Nếu có tranh chấp, bạn có thể yêu cầu kiểm tra tại <a class="text-link" href="{{ route('seo.privacy-center') }}">Trung tâm quyền riêng tư</a>. Xem thêm <a class="text-link" href="{{ route('seo.terms') }}">Điều khoản sử dụng</a>.</p>
        <a class="text-link" href="{{ route('orders.index') }}">Theo dõi đơn hàng</a> · <a class="text-link" href="{{ route('wallet.index') }}">Xem ví hoàn tiền</a>
    </section>
    <section class="space-y-3">
        <h2 class="section-title">Khi cần hỗ trợ</h2>
        <p>Kiểm tra trạng thái đơn trong tài khoản và chuẩn bị mã đơn, thời điểm mua cùng thông tin liên quan. Không gửi mật khẩu hoặc OTP.</p>
        @php($support = \App\Models\AppSetting::current()->support_url)
        @if($support)
            <a class="text-link" href="{{ $support }}" target="_blank" rel="noopener noreferrer">Kênh hỗ trợ của nền tảng</a>
        @endif
    </section>
    <a class="btn btn-primary" href="{{ route('converter.index') }}">Tạo link hoàn tiền</a>
</article>
