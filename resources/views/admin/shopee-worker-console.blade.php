<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Đăng nhập Shopee trên LG</title>
    @vite('resources/js/lg-console.js')
    <style>
        *{box-sizing:border-box}body{margin:0;font-family:system-ui,sans-serif;background:#f6f6f6;color:#202020}
        header{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;padding:16px 24px;background:white;border-bottom:1px solid #ddd}
        h1{font-size:18px;margin:0 0 4px}p{font-size:14px;margin:0;color:#555}a,button{font:inherit;padding:10px 14px;border-radius:6px;border:1px solid #ccc;background:white;color:#222;text-decoration:none;cursor:pointer}
        main{max-width:1148px;margin:20px auto;padding:0 16px}#screen{width:100%;height:min(75vh,800px);min-height:320px;background:#161616;border-radius:6px;overflow:hidden}
        #status{margin:12px 0;line-height:1.5}button:focus-visible,a:focus-visible{outline:2px solid #d13d22;outline-offset:3px}
    </style>
</head>
<body>
<header><div><h1>Đăng nhập Shopee trên LG</h1><p>Trình duyệt đang chạy trên máy chủ, không phải trên máy của anh.</p></div>
<div><button id="retry" type="button">Kết nối lại</button> <a href="/admin/shopee-browser-worker">Về quản lý Worker</a></div></header>
<main>
<p id="status" role="status" aria-live="polite">Đang kết nối với LG…</p>
<div id="screen" aria-label="Trình duyệt Shopee trên LG"></div>
<p style="margin-top:12px">Đăng nhập trực tiếp trên trang Shopee. Màn hình sẽ tự ngắt khi worker nhận diện được phiên đăng nhập. Không cần AnyDesk hay nhập cookie. Nếu cần thêm thời gian, chọn Kết nối lại.</p>
</main>
</body>
</html>
