<article @if($shell ?? false) data-page-variant="about" @endif class="w-full mx-auto max-w-3xl space-y-6 leading-relaxed">
    <header>
        <h1 class="page-title">Giới thiệu nền tảng Hoàn Tiền Shopee</h1>
        <p class="page-description">Công cụ hỗ trợ mua sắm và theo dõi tiền hoàn từ đơn hàng đủ điều kiện.</p>
    </header>
    <section class="space-y-3">
        <h2 class="section-title">Nền tảng hoạt động như thế nào?</h2>
        <p>Chúng tôi cung cấp công cụ tạo liên kết tiếp thị, tra cứu ưu đãi, kiểm tra thông tin giá sản phẩm và theo dõi đơn hoàn tiền. Việc mua hàng, thanh toán và giao nhận diễn ra trên Shopee, không phải trên website này.</p>
        <p>Website là nền tảng độc lập, không phải website chính thức của Shopee. Các liên kết có thể là liên kết tiếp thị; khi đơn hàng được ghi nhận đủ điều kiện, nền tảng có thể nhận hoa hồng và chia lại một phần theo chính sách hoàn tiền.</p>
    </section>
    <section id="nguoi-phu-trach" class="space-y-3">
        <h2 class="section-title">Người vận hành và phụ trách nội dung</h2>
        <dl class="space-y-2">
            <div><dt class="font-semibold">Đơn vị vận hành</dt><dd>{{ config('seo.identity.operator') }}</dd></div>
            <div><dt class="font-semibold">Tác giả và người phụ trách nội dung</dt><dd>@if($shell ?? false)<span class="shimmer-soft page-skel-time" aria-hidden="true"></span>@else{{ config('seo.identity.author') }}@endif</dd></div>
            <div><dt class="font-semibold">Email hỗ trợ</dt><dd class="break-all"><a class="text-link" href="mailto:{{ config('seo.identity.email') }}">{{ config('seo.identity.email') }}</a></dd></div>
            <div><dt class="font-semibold">Zalo hỗ trợ</dt><dd><a class="text-link" href="https://zalo.me/{{ config('seo.identity.zalo_number') }}" target="_blank" rel="noopener noreferrer">{{ config('seo.identity.zalo_number') }}</a></dd></div>
        </dl>
        <p>Người phụ trách nội dung tiếp nhận phản hồi về các hướng dẫn, thông tin giá và ưu đãi. Xem <a class="text-link" href="{{ route('seo.contact') }}">các kênh liên hệ</a> để gửi yêu cầu hỗ trợ hoặc đính chính.</p>
    </section>
    <section class="space-y-3">
        <h2 class="section-title">Minh bạch về ưu đãi</h2>
        <p>Thông tin giá, voucher và hoàn tiền dự kiến có thể thay đổi theo dữ liệu từ nguồn cung cấp. Hãy kiểm tra giá cuối cùng và điều kiện áp dụng trên Shopee trước khi thanh toán.</p>
        <p>Không cung cấp mật khẩu, OTP hoặc thông tin đăng nhập Shopee cho người khác để nhận hoàn tiền.</p>
    </section>
    <section class="space-y-3">
        <h2 class="section-title">Nguyên tắc nội dung</h2>
        <p>Hướng dẫn trên website giải thích cách sử dụng công cụ, đọc dữ liệu giá và kiểm tra ưu đãi. Ví dụ tính tiền chỉ để minh họa; không phải giao dịch hoặc tỷ lệ hoàn tiền thực tế. Các bài được công bố sau bước kiểm tra nội dung và có ngày cập nhật.</p>
        <p>Giá và voucher có thể thiếu hoặc chậm cập nhật. Nếu thông tin chưa xác minh, không nên xem là ưu đãi chắc chắn. Khi phát hiện nội dung sai, hãy báo qua <a class="text-link" href="{{ route('seo.contact') }}">trang liên hệ</a> để kiểm tra và hiệu chỉnh.</p>
    </section>
    <nav class="flex flex-wrap gap-3" aria-label="Tìm hiểu thêm">
        <a class="btn btn-primary" href="{{ route('converter.index') }}">Tạo link hoàn tiền</a>
        <a class="btn btn-secondary" href="{{ route('seo.cashback-policy') }}">Điều kiện hoàn tiền</a>
        <a class="btn btn-secondary" href="{{ route('articles.index') }}">Hướng dẫn</a>
    </nav>
</article>
