@php
    $setting = \App\Models\AppSetting::current();
    $isShell = (bool) ($shell ?? false);
    $sections = [
        'hoat-dong' => '1. Nền tảng hoạt động như thế nào?',
        'nguoi-phu-trach' => '2. Người vận hành và phụ trách nội dung',
        'uu-dai' => '3. Minh bạch về ưu đãi',
        'noi-dung' => '4. Nguyên tắc nội dung',
    ];
@endphp
<x-document-layout
    title="Giới thiệu nền tảng Mua Sắm Hoàn Tiền"
    :variant="$isShell ? 'about' : null"
    :sections="$sections"
    :illustration="$isShell ? null : 'guides'"
    :hero-compact="true"
>
    <x-slot:description>Công cụ hỗ trợ mua sắm và theo dõi tiền hoàn từ đơn hàng đủ điều kiện.</x-slot:description>

    <section id="hoat-dong" class="space-y-4">
        <h2 class="section-title">{{ $sections['hoat-dong'] }}</h2>
        <p class="legal-paragraph">Chúng tôi cung cấp công cụ tạo liên kết tiếp thị, tra cứu ưu đãi, kiểm tra thông tin giá sản phẩm và theo dõi đơn hoàn tiền. Việc mua hàng, thanh toán và giao nhận diễn ra trên sàn đối tác, không phải trên website này.</p>
        <p class="legal-paragraph">Website là nền tảng độc lập, không phải website chính thức của sàn đối tác. Các liên kết có thể là liên kết tiếp thị; khi đơn hàng được ghi nhận đủ điều kiện, nền tảng có thể nhận hoa hồng và chia lại một phần theo chính sách hoàn tiền.</p>
    </section>

    <section id="nguoi-phu-trach" class="space-y-4 border-t border-[var(--border)] pt-6">
        <h2 class="section-title">{{ $sections['nguoi-phu-trach'] }}</h2>
        <dl class="grid gap-3 sm:grid-cols-2">
            <div class="stone-card space-y-1">
                <dt class="text-xs font-medium text-[var(--muted-foreground)]">Đơn vị vận hành</dt>
                <dd class="text-sm font-semibold text-[var(--foreground)]">{{ $setting->effectiveContactOperatorName() }}</dd>
            </div>
            <div class="stone-card space-y-1">
                <dt class="text-xs font-medium text-[var(--muted-foreground)]">Tác giả và người phụ trách nội dung</dt>
                <dd class="text-sm font-semibold text-[var(--foreground)]">@if($isShell)<span class="shimmer-soft page-skel-time" aria-hidden="true"></span>@else{{ $setting->effectiveContactAuthorName() }}@endif</dd>
            </div>
            <div class="stone-card space-y-1">
                <dt class="text-xs font-medium text-[var(--muted-foreground)]">Email hỗ trợ</dt>
                <dd class="break-all text-sm font-medium"><a class="text-link" href="mailto:{{ $setting->effectiveContactEmail() }}">{{ $setting->effectiveContactEmail() }}</a></dd>
            </div>
            <div class="stone-card space-y-1">
                <dt class="text-xs font-medium text-[var(--muted-foreground)]">Zalo hỗ trợ</dt>
                <dd class="text-sm font-medium tabular-nums"><a class="text-link inline-flex items-center gap-1" href="https://zalo.me/{{ $setting->effectiveContactZaloNumber() }}" target="_blank" rel="noopener noreferrer">{{ $setting->effectiveContactZaloNumber() }} <x-ui-icon name="external" /></a></dd>
            </div>
        </dl>
        <p class="legal-paragraph">Người phụ trách nội dung tiếp nhận phản hồi về các hướng dẫn, thông tin giá và ưu đãi. Xem <a class="text-link" href="{{ route('seo.contact') }}">các kênh liên hệ</a> để gửi yêu cầu hỗ trợ hoặc đính chính.</p>
    </section>

    <section id="uu-dai" class="space-y-4 border-t border-[var(--border)] pt-6">
        <h2 class="section-title">{{ $sections['uu-dai'] }}</h2>
        <p class="legal-paragraph">Thông tin giá, voucher và hoàn tiền dự kiến có thể thay đổi theo dữ liệu từ nguồn cung cấp. Hãy kiểm tra giá cuối cùng và điều kiện áp dụng trên sàn đối tác trước khi thanh toán.</p>
        <div class="stone-alert" data-tone="warning">
            <x-ui-icon name="shield-alert" />
            <p>Không cung cấp mật khẩu, OTP hoặc thông tin đăng nhập sàn đối tác cho người khác để nhận hoàn tiền.</p>
        </div>
    </section>

    <section id="noi-dung" class="space-y-4 border-t border-[var(--border)] pt-6">
        <h2 class="section-title">{{ $sections['noi-dung'] }}</h2>
        <p class="legal-paragraph">Hướng dẫn trên website giải thích cách sử dụng công cụ, đọc dữ liệu giá và kiểm tra ưu đãi. Ví dụ tính tiền chỉ để minh họa; không phải giao dịch hoặc tỷ lệ hoàn tiền thực tế. Các bài được công bố sau bước kiểm tra nội dung và có ngày cập nhật.</p>
        <p class="legal-paragraph">Giá và voucher có thể thiếu hoặc chậm cập nhật. Nếu thông tin chưa xác minh, không nên xem là ưu đãi chắc chắn. Khi phát hiện nội dung sai, hãy báo qua <a class="text-link" href="{{ route('seo.contact') }}">trang liên hệ</a> để kiểm tra và hiệu chỉnh.</p>
    </section>

    <nav class="flex flex-wrap gap-2.5 border-t border-[var(--border)] pt-6" aria-label="Tìm hiểu thêm">
        <a class="btn btn-primary" href="{{ route('converter.index') }}">Tạo link hoàn tiền <x-ui-icon name="arrow" /></a>
        <a class="btn btn-secondary" href="{{ route('seo.cashback-policy') }}">Điều kiện hoàn tiền</a>
        <a class="btn btn-secondary" href="{{ route('articles.index') }}">Hướng dẫn</a>
    </nav>
</x-document-layout>
