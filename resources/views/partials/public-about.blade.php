@php
    $setting = \App\Models\AppSetting::current();
    $sections = [
        'hoat-dong' => '1. Nền tảng hoạt động như thế nào?',
        'nguoi-phu-trach' => '2. Người vận hành và phụ trách nội dung',
        'uu-dai' => '3. Minh bạch về ưu đãi',
        'noi-dung' => '4. Nguyên tắc nội dung',
    ];
@endphp
<x-document-layout title="Giới thiệu nền tảng Mua Sắm Hoàn Tiền" :variant="($shell ?? false) ? 'about' : null" :sections="$sections">
    <x-slot:description>Công cụ hỗ trợ mua sắm và theo dõi tiền hoàn từ đơn hàng đủ điều kiện.</x-slot:description>
    <section id="hoat-dong" class="space-y-4">
        <h2 class="section-title">{{ $sections['hoat-dong'] }}</h2>
        <p class="legal-paragraph">Chúng tôi cung cấp công cụ tạo liên kết tiếp thị, tra cứu ưu đãi, kiểm tra thông tin giá sản phẩm và theo dõi đơn hoàn tiền. Việc mua hàng, thanh toán và giao nhận diễn ra trên sàn đối tác, không phải trên website này.</p>
        <p class="legal-paragraph">Website là nền tảng độc lập, không phải website chính thức của sàn đối tác. Các liên kết có thể là liên kết tiếp thị; khi đơn hàng được ghi nhận đủ điều kiện, nền tảng có thể nhận hoa hồng và chia lại một phần theo chính sách hoàn tiền.</p>
    </section>
    <section id="nguoi-phu-trach" class="space-y-4">
        <h2 class="section-title">{{ $sections['nguoi-phu-trach'] }}</h2>
        <dl class="grid gap-4 sm:grid-cols-2">
            <div class="border-l-2 border-[var(--border)] pl-3"><dt class="font-semibold">Đơn vị vận hành</dt><dd class="mt-1 text-sm leading-relaxed text-[var(--muted-foreground)]">{{ $setting->effectiveContactOperatorName() }}</dd></div>
            <div class="border-l-2 border-[var(--border)] pl-3"><dt class="font-semibold">Tác giả và người phụ trách nội dung</dt><dd class="mt-1 text-sm leading-relaxed text-[var(--muted-foreground)]">@if($shell ?? false)<span class="shimmer-soft page-skel-time" aria-hidden="true"></span>@else{{ $setting->effectiveContactAuthorName() }}@endif</dd></div>
            <div class="border-l-2 border-[var(--border)] pl-3"><dt class="font-semibold">Email hỗ trợ</dt><dd class="mt-1 break-all text-sm leading-relaxed text-[var(--muted-foreground)]"><a class="text-link" href="mailto:{{ $setting->effectiveContactEmail() }}">{{ $setting->effectiveContactEmail() }}</a></dd></div>
            <div class="border-l-2 border-[var(--border)] pl-3"><dt class="font-semibold">Zalo hỗ trợ</dt><dd class="mt-1 text-sm leading-relaxed text-[var(--muted-foreground)]"><a class="text-link inline-flex items-center gap-1" href="https://zalo.me/{{ $setting->effectiveContactZaloNumber() }}" target="_blank" rel="noopener noreferrer">{{ $setting->effectiveContactZaloNumber() }} <x-ui-icon name="external" /></a></dd></div>
        </dl>
        <p class="legal-paragraph">Người phụ trách nội dung tiếp nhận phản hồi về các hướng dẫn, thông tin giá và ưu đãi. Xem <a class="text-link" href="{{ route('seo.contact') }}">các kênh liên hệ</a> để gửi yêu cầu hỗ trợ hoặc đính chính.</p>
    </section>
    <section id="uu-dai" class="space-y-4">
        <h2 class="section-title">{{ $sections['uu-dai'] }}</h2>
        <p class="legal-paragraph">Thông tin giá, voucher và hoàn tiền dự kiến có thể thay đổi theo dữ liệu từ nguồn cung cấp. Hãy kiểm tra giá cuối cùng và điều kiện áp dụng trên sàn đối tác trước khi thanh toán.</p>
        <p class="legal-paragraph">Không cung cấp mật khẩu, OTP hoặc thông tin đăng nhập sàn đối tác cho người khác để nhận hoàn tiền.</p>
    </section>
    <section id="noi-dung" class="space-y-4">
        <h2 class="section-title">{{ $sections['noi-dung'] }}</h2>
        <p class="legal-paragraph">Hướng dẫn trên website giải thích cách sử dụng công cụ, đọc dữ liệu giá và kiểm tra ưu đãi. Ví dụ tính tiền chỉ để minh họa; không phải giao dịch hoặc tỷ lệ hoàn tiền thực tế. Các bài được công bố sau bước kiểm tra nội dung và có ngày cập nhật.</p>
        <p class="legal-paragraph">Giá và voucher có thể thiếu hoặc chậm cập nhật. Nếu thông tin chưa xác minh, không nên xem là ưu đãi chắc chắn. Khi phát hiện nội dung sai, hãy báo qua <a class="text-link" href="{{ route('seo.contact') }}">trang liên hệ</a> để kiểm tra và hiệu chỉnh.</p>
    </section>
    <nav class="flex flex-wrap gap-2 border-t border-[var(--border)] pt-5" aria-label="Tìm hiểu thêm">
        <a class="btn btn-primary" href="{{ route('converter.index') }}">Tạo link hoàn tiền</a>
        <a class="btn btn-secondary" href="{{ route('seo.cashback-policy') }}">Điều kiện hoàn tiền</a>
        <a class="btn btn-secondary" href="{{ route('articles.index') }}">Hướng dẫn</a>
    </nav>
</x-document-layout>
