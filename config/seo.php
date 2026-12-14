<?php

return [
    'origin' => 'https://hoantienshopee.online',
    'site_name' => 'Hoàn Tiền Shopee Online',
    // Public contact and editorial information approved by the site operator.
    'identity' => [
        'operator' => 'Nguyễn Quang Trường',
        'author' => 'Nguyễn Quang Trường',
        'email' => 'nguyentruongk530042003@gmail.com',
        'zalo_number' => '0947890450',
    ],
    'google_verification' => env('GOOGLE_SITE_VERIFICATION'),
    'bing_verification' => env('BING_SITE_VERIFICATION'),
    'product_sync_enabled' => env('SEO_PRODUCT_SYNC_ENABLED', false),
    'ga4_measurement_id' => env('GA4_MEASUREMENT_ID'),
    'ga4_enabled' => env('GA4_ENABLED', false),
    'ga4_dns_over_https' => env('GA4_DNS_OVER_HTTPS', false),
    'ga4_api_secret_file' => storage_path('app/private/ga4-api-secret'),
    'indexnow_key' => env('INDEXNOW_KEY'),
    'voucher_categories' => [
        'freeship' => ['category' => 'shipping', 'title' => 'Mã miễn phí vận chuyển Shopee', 'description' => 'Tra cứu mã freeship và điều kiện giảm phí vận chuyển khi mua sắm.', 'guide' => 'Kiểm tra mức giảm phí tối đa, giá trị đơn tối thiểu, địa chỉ giao hàng và phương thức vận chuyển. Mã có thể hết lượt trước hạn; hãy xem phí vận chuyển cuối cùng tại bước thanh toán.'],
        'toan-san' => ['category' => 'platform', 'title' => 'Mã giảm giá Shopee toàn sàn', 'description' => 'Ưu đãi toàn sàn Shopee và điều kiện áp dụng trước khi đặt hàng.', 'guide' => 'Mã toàn sàn có thể giới hạn ngành hàng, hình thức thanh toán, tài khoản hoặc giá trị đơn. So sánh mức giảm tối đa với tổng đơn và kiểm tra khả năng áp dụng cùng voucher shop tại bước thanh toán.'],
        'voucher-shop' => ['category' => 'shop', 'title' => 'Voucher shop trên Shopee', 'description' => 'Tra cứu mã giảm giá từ nhà bán hàng và các điều kiện sử dụng.', 'guide' => 'Voucher shop thường chỉ áp dụng với sản phẩm của shop phát hành, có thể yêu cầu đơn tối thiểu hoặc sản phẩm cụ thể. Kiểm tra điều kiện và thời gian áp dụng trên trang shop trước khi mua.'],
    ],
    'pages' => [
        'vouchers.category' => ['path' => '/ma-giam-gia-shopee'],
        'seo.price.index' => ['path' => '/lich-su-gia-shopee', 'title' => 'Lịch sử giá Shopee – Kiểm tra biến động giá', 'description' => 'Tra cứu lịch sử giá sản phẩm Shopee từ các mốc dữ liệu thực tế để cân nhắc trước khi mua.'],
        'seo.price.show' => ['path' => '/lich-su-gia-shopee'],
        'seo.contact' => ['path' => '/lien-he', 'title' => 'Liên hệ hỗ trợ hoàn tiền Shopee', 'description' => 'Kênh hỗ trợ và hướng dẫn chuẩn bị thông tin khi cần kiểm tra đơn hoàn tiền.'],
        'seo.privacy' => ['path' => '/chinh-sach-bao-mat', 'title' => 'Thông tin bảo mật và dữ liệu cá nhân', 'description' => 'Tìm hiểu dữ liệu được dùng cho tài khoản, đối soát và rút tiền.'],
        'seo.terms' => ['path' => '/dieu-khoan-su-dung', 'title' => 'Điều khoản sử dụng nền tảng hoàn tiền', 'description' => 'Thông tin về phạm vi dịch vụ, điều kiện sử dụng và trách nhiệm khi mua sắm qua liên kết tiếp thị.'],
        'seo.about' => ['path' => '/gioi-thieu', 'title' => 'Giới thiệu nền tảng Hoàn Tiền Shopee', 'description' => 'Tìm hiểu mô hình tiếp thị liên kết, công cụ mua sắm và cách nền tảng hỗ trợ theo dõi tiền hoàn.'],
        'seo.cashback-policy' => ['path' => '/chinh-sach-hoan-tien', 'title' => 'Điều kiện nhận hoàn tiền Shopee', 'description' => 'Tìm hiểu điều kiện ghi nhận đơn, trạng thái tiền hoàn, đối soát và yêu cầu rút tiền về tài khoản ngân hàng.'],
        'articles.index' => ['path' => '/huong-dan', 'title' => 'Hướng dẫn mua sắm và hoàn tiền Shopee', 'description' => 'Tìm hiểu cách tạo link hoàn tiền, theo dõi đơn hàng và sử dụng voucher khi mua sắm Shopee.'],
        'articles.show' => ['path' => '/huong-dan'],
        'articles.category' => ['path' => '/huong-dan/danh-muc'],
        'converter.index' => ['path' => '/', 'title' => 'Hoàn Tiền Shopee Online – Check giá, Voucher & Hoàn tiền', 'description' => 'Dán link Shopee để kiểm tra giá, xem lịch sử giá, tìm voucher và ước tính tiền hoàn. Tạo link mua sắm để nhận hoàn tiền khi đủ điều kiện.'],
        'seo.check-price' => ['path' => '/check-gia-shopee', 'title' => 'Check giá Shopee – Dán link kiểm tra giá sản phẩm', 'description' => 'Dán link sản phẩm Shopee để tra cứu giá ghi nhận mới nhất, so sánh lịch sử giá và kiểm tra ưu đãi trước khi mua.'],
        'seo.check-cashback' => ['path' => '/check-hoan-tien-shopee', 'title' => 'Check hoàn tiền Shopee – Kiểm tra tiền hoàn dự kiến', 'description' => 'Dán link Shopee để ước tính tiền hoàn dự kiến theo sản phẩm. Tra cứu miễn phí, không cần đăng nhập để xem ước tính.'],
        'deals.index' => ['path' => '/san-deal-shopee', 'title' => 'Săn deal Shopee – Ưu đãi và hoàn tiền', 'description' => 'Khám phá ưu đãi mua sắm Shopee, so sánh thông tin sản phẩm và kiểm tra điều kiện hoàn tiền trước khi mua.'],
        'vouchers.index' => ['path' => '/ma-giam-gia-shopee', 'title' => 'Mã giảm giá Shopee – Tra cứu voucher', 'description' => 'Tra cứu voucher Shopee, mã giảm giá và miễn phí vận chuyển. Kiểm tra thời hạn, điều kiện áp dụng và trạng thái cập nhật.'],
    ],
];
