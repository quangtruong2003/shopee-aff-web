@php
    $sections = [
        'lien-he' => '1. Thông tin liên hệ',
        'chuan-bi' => '2. Chuẩn bị thông tin khi cần hỗ trợ',
    ];
@endphp
<x-document-layout title="Liên hệ hỗ trợ" :variant="$shell ? 'contact' : null" :sections="$sections">
    <x-slot:description>Kênh hỗ trợ của nền tảng Hoàn Tiền Shopee.</x-slot:description>
    <section id="lien-he" class="space-y-4">
        <h2 class="section-title">{{ $sections['lien-he'] }}</h2>
        <p class="legal-paragraph">Người vận hành: <a class="text-link" href="{{ route('seo.about') }}#nguoi-phu-trach">{{ config('seo.identity.operator') }}</a></p>
        <div class="grid gap-4 sm:grid-cols-2">
            <section class="legal-panel space-y-2">
                <h3 class="font-semibold">Zalo</h3>
                <p class="legal-paragraph">{{ config('seo.identity.zalo_number') }}</p>
                <a class="btn btn-secondary" href="https://zalo.me/{{ config('seo.identity.zalo_number') }}" rel="noopener noreferrer" target="_blank">Nhắn tin qua Zalo</a>
            </section>
            <section class="legal-panel space-y-2">
                <h3 class="font-semibold">Email</h3>
                <a class="text-link break-all" href="mailto:{{ config('seo.identity.email') }}">{{ config('seo.identity.email') }}</a>
            </section>
        </div>
    </section>
    <section id="chuan-bi" class="space-y-4">
        <h2 class="section-title">{{ $sections['chuan-bi'] }}</h2>
        <p class="legal-paragraph">Để kiểm tra đơn hoàn tiền, chuẩn bị mã đơn, ngày đặt hàng và trạng thái ghi nhận trong tài khoản. Khi báo lỗi nội dung, gửi đường dẫn bài viết và mô tả thông tin cần đính chính.</p>
        <p class="legal-paragraph">Không cung cấp OTP, mật khẩu hoặc toàn bộ thông tin ngân hàng qua tin nhắn.</p>
        <a class="text-link" href="{{ route('seo.cashback-policy') }}">Xem điều kiện hoàn tiền</a>
    </section>
</x-document-layout>
