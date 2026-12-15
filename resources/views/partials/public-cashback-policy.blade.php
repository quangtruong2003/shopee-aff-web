@php
    $settings = \App\Models\AppSetting::current();
    $sections = [
        'ghi-nhan' => '1. Ghi nhận đơn hàng',
        'rut-tien' => '2. Theo dõi trạng thái và rút tiền',
        'ho-tro' => '3. Khi cần hỗ trợ',
    ];
@endphp
<x-document-layout title="Điều kiện nhận hoàn tiền Shopee" :variant="($shell ?? false) ? 'cashback-policy' : null" :sections="$sections">
    <x-slot:description>Tìm hiểu cách đơn hàng được ghi nhận, xác nhận và chuyển vào số dư khả dụng.</x-slot:description>
    <section id="ghi-nhan" class="space-y-4">
        <h2 class="section-title">{{ $sections['ghi-nhan'] }}</h2>
        <p class="legal-paragraph">Đăng nhập trước khi tạo hoặc mở liên kết hoàn tiền. Đơn hàng cần được hệ thống tiếp thị liên kết ghi nhận và đối soát thành công. Tiền hoàn dự kiến không phải cam kết về khoản tiền cuối cùng.</p>
        <p class="legal-paragraph">Đơn bị hủy, trả hàng, không đủ điều kiện hoặc không được ghi nhận có thể không phát sinh tiền hoàn. Nếu dữ liệu đối soát thay đổi, trạng thái và số tiền hoàn có thể được điều chỉnh.</p>
    </section>
    <section id="rut-tien" class="space-y-4">
        <h2 class="section-title">{{ $sections['rut-tien'] }}</h2>
        <p class="legal-paragraph">Tiền hoàn có thể ở trạng thái chờ xác nhận trước khi chuyển sang số dư khả dụng. Yêu cầu rút tiền phụ thuộc vào số dư và điều kiện được hiển thị trong ví tại thời điểm thực hiện.</p>
        <p class="legal-paragraph">Thời điểm xác nhận phụ thuộc vào đối soát từ chương trình tiếp thị liên kết; không nên xem tiền hoàn đang chờ là số dư đã được xác nhận.</p>
        <div class="space-y-3 rounded-lg border border-[var(--border)] bg-[var(--muted)] p-4">
            <h3 class="font-semibold">Hạn mức và phí rút tiền</h3>
            <dl class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div class="rounded-md border border-[var(--border)] bg-[var(--card)] p-3">
                    <dt class="text-xs text-[var(--muted-foreground)]">Lần rút đầu tối thiểu</dt>
                    <dd class="mt-1 text-lg font-bold tabular-nums text-[var(--foreground)]">{{ number_format($settings->first_withdrawal_min_vnd, 0, ',', '.') }}đ</dd>
                </div>
                <div class="rounded-md border border-[var(--border)] bg-[var(--card)] p-3">
                    <dt class="text-xs text-[var(--muted-foreground)]">Các lần sau tối thiểu</dt>
                    <dd class="mt-1 text-lg font-bold tabular-nums text-[var(--foreground)]">{{ number_format($settings->subsequent_withdrawal_min_vnd, 0, ',', '.') }}đ</dd>
                </div>
                <div class="rounded-md border border-[var(--border)] bg-[var(--card)] p-3">
                    <dt class="text-xs text-[var(--muted-foreground)]">Phí rút tiền</dt>
                    <dd class="mt-1 text-lg font-bold tabular-nums text-[var(--foreground)]">{{ number_format($settings->withdrawal_fee_vnd, 0, ',', '.') }}đ</dd>
                </div>
            </dl>
            <p class="text-sm text-[var(--muted-foreground)]">Kiểm tra số tiền thực nhận hiển thị trong ví trước khi xác nhận rút tiền.</p>
        </div>
        <p class="legal-paragraph">Nếu có tranh chấp, bạn có thể yêu cầu kiểm tra tại <a class="text-link" href="{{ route('seo.privacy-center') }}">Trung tâm quyền riêng tư</a>. Xem thêm <a class="text-link" href="{{ route('seo.terms') }}">Điều khoản sử dụng</a>.</p>
        <nav class="flex flex-wrap gap-2" aria-label="Theo dõi tiền hoàn">
            <a class="btn btn-secondary" href="{{ route('orders.index') }}">Theo dõi đơn hàng</a>
            <a class="btn btn-secondary" href="{{ route('wallet.index') }}">Xem ví hoàn tiền</a>
        </nav>
    </section>
    <section id="ho-tro" class="space-y-4">
        <h2 class="section-title">{{ $sections['ho-tro'] }}</h2>
        <p class="legal-paragraph">Kiểm tra trạng thái đơn trong tài khoản và chuẩn bị mã đơn, thời điểm mua cùng thông tin liên quan. Không gửi mật khẩu hoặc OTP.</p>
        @if($settings->support_url)
            <a class="text-link inline-flex min-h-11 items-center gap-1.5" href="{{ $settings->support_url }}" target="_blank" rel="noopener noreferrer">Kênh hỗ trợ của nền tảng <x-ui-icon name="external" /></a>
        @endif
    </section>
    <nav class="flex flex-wrap gap-2 border-t border-[var(--border)] pt-5" aria-label="Bắt đầu sử dụng">
        <a class="btn btn-primary" href="{{ route('converter.index') }}">Tạo link hoàn tiền</a>
        <a class="btn btn-secondary" href="{{ route('deals.index') }}">Săn deal Shopee</a>
        <a class="btn btn-secondary" href="{{ route('seo.contact') }}">Liên hệ hỗ trợ</a>
    </nav>
</x-document-layout>
