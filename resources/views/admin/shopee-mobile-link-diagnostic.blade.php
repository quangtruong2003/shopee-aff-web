<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Kiểm thử mở Shopee trên mobile</title>
    <style>
        *{box-sizing:border-box}
        body{margin:0;background:#f7f7f6;color:#222;font:15px/1.55 system-ui,sans-serif}
        main{max-width:760px;margin:auto;padding:24px 16px 40px}
        a{color:#b93620}
        h1{font-size:24px;line-height:1.25;margin:12px 0}
        h2{font-size:17px;margin:0 0 6px}
        p{margin:0 0 12px;color:#555}
        section,form{background:white;border:1px solid #dededb;border-radius:8px;padding:16px;margin:12px 0}
        label{font-weight:600;display:block;margin-bottom:6px}
        input{font:inherit;width:100%;padding:10px;border:1px solid #aaa;border-radius:4px}
        .fields{display:grid;grid-template-columns:1fr 1fr;gap:12px}
        .button{display:inline-block;border:1px solid #bd3821;background:#bd3821;color:#fff;text-decoration:none;padding:10px 16px;border-radius:5px;font:inherit;font-weight:600;cursor:pointer}
        button{margin-top:12px}
        code{font-size:12px;overflow-wrap:anywhere}
        .meta{color:#666;font-size:13px;margin:12px 0 0}
        a:focus-visible,button:focus-visible,input:focus-visible{outline:3px solid #d13d22;outline-offset:3px}
    </style>
</head>
<body>
<main>
    <a href="/admin/shopee-browser-worker">← Về quản lý Worker</a>
    <h1>Kiểm thử mở Shopee trên mobile</h1>
    <p>Thử trên điện thoại đã cài Shopee. Mỗi lần bấm, ghi nhận ứng dụng mở trang chi tiết sản phẩm, danh sách hay trình duyệt. Không cần đăng nhập Shopee trên VPS.</p>
    <form method="get" action="/admin/shopee-mobile-link-diagnostic">
        <div class="fields">
            <div><label for="shop">Shop ID</label><input id="shop" name="shop" inputmode="numeric" pattern="[0-9]{1,20}" maxlength="20" value="{{ $shop }}" required></div>
            <div><label for="item">Item ID</label><input id="item" name="item" inputmode="numeric" pattern="[0-9]{1,20}" maxlength="20" value="{{ $item }}" required></div>
        </div>
        <button class="button" type="submit">Tạo bộ link kiểm thử</button>
        <p class="meta">Affiliate ID: {{ $affiliate }} · Mã thử: {{ $tag }}</p>
    </form>
    @foreach ($variants as $variant)
        <section>
            <h2>{{ $variant['title'] }}</h2>
            <p>{{ $variant['description'] }}</p>
            <a class="button" href="{{ $variant['url'] }}" target="_blank" rel="noopener noreferrer">Mở Shopee</a>
            <p class="meta">Sub ID: <code>{{ $variant['subId'] }}</code></p>
        </section>
    @endforeach
    <p>Chỉ dành cho Admin. Không tự động mở link, không tạo giao dịch hoàn tiền và không thay đổi luồng production của khách hàng. Link B có hiệu lực trong phiên Admin tối đa 30 phút. Nếu hết hạn, tạo lại bộ link. Kết quả mở app không đồng nghĩa với ghi nhận hoa hồng.</p>
</main>
</body>
</html>
