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
    'candidate_collection_enabled' => env('SEO_CANDIDATE_COLLECTION_ENABLED', true),
    'weekly_report_enabled' => env('SEO_WEEKLY_REPORT_ENABLED', true),
    'product_sync_limit' => (int) env('SEO_PRODUCT_SYNC_LIMIT', 5),
    'product_sync_interval_hours' => (int) env('SEO_PRODUCT_SYNC_INTERVAL_HOURS', 6),
    'ga4_measurement_id' => env('GA4_MEASUREMENT_ID'),
    'google_reporting_enabled' => env('SEO_GOOGLE_REPORTING_ENABLED', false),
    'google_reporting_credential_file' => storage_path('app/private/google-service-account.json'),
    'gsc_property' => env('SEO_GSC_PROPERTY', 'sc-domain:hoantienshopee.online'),
    'ga4_property_id' => env('SEO_GA4_PROPERTY_ID'),
    'ga4_enabled' => env('GA4_ENABLED', false),
    'ga4_dns_over_https' => env('GA4_DNS_OVER_HTTPS', false),
    'ga4_api_secret_file' => storage_path('app/private/ga4-api-secret'),
    'indexnow_key' => env('INDEXNOW_KEY'),
    'voucher_categories' => [
        'freeship' => [
            'category' => 'shipping',
            'title' => 'Mã miễn phí vận chuyển Shopee',
            'seo_title' => 'Mã Freeship Shopee Hôm Nay – Miễn Phí Vận Chuyển',
            'description' => 'Tra cứu mã freeship Shopee cập nhật mới nhất. Kiểm tra mức giảm phí vận chuyển tối đa, đơn tối thiểu và thời hạn áp dụng trước khi thanh toán.',
            'guide' => 'Kiểm tra mức giảm phí tối đa, giá trị đơn tối thiểu, địa chỉ giao hàng và phương thức vận chuyển. Mã có thể hết lượt trước hạn; hãy xem phí vận chuyển cuối cùng tại bước thanh toán.',
        ],
        'toan-san' => [
            'category' => 'platform',
            'title' => 'Mã giảm giá Shopee toàn sàn',
            'seo_title' => 'Mã Giảm Giá Shopee Toàn Sàn Hôm Nay – Cập Nhật Mới',
            'description' => 'Tổng hợp voucher Shopee toàn sàn còn hiệu lực hôm nay. Kiểm tra nhanh mức giảm tối đa, ngành hàng áp dụng và điều kiện dùng kèm voucher shop.',
            'guide' => 'Mã toàn sàn có thể giới hạn ngành hàng, hình thức thanh toán, tài khoản hoặc giá trị đơn. So sánh mức giảm tối đa với tổng đơn và kiểm tra khả năng áp dụng cùng voucher shop tại bước thanh toán.',
        ],
        'voucher-shop' => [
            'category' => 'shop',
            'title' => 'Voucher shop trên Shopee',
            'seo_title' => 'Voucher Shop Shopee Hôm Nay – Mã Giảm Từ Nhà Bán',
            'description' => 'Tra cứu voucher shop trên Shopee từ các gian hàng chính hãng và shop uy tín. Xem điều kiện đơn tối thiểu, thời hạn và lượt dùng trước khi đặt.',
            'guide' => 'Voucher shop thường chỉ áp dụng với sản phẩm của shop phát hành, có thể yêu cầu đơn tối thiểu hoặc sản phẩm cụ thể. Kiểm tra điều kiện và thời gian áp dụng trên trang shop trước khi mua.',
        ],
    ],
    'pages' => [
        'vouchers.category' => ['path' => '/ma-giam-gia-shopee'],
        'seo.price.index' => [
            'path' => '/lich-su-gia-shopee',
            'title' => 'Lịch Sử Giá Shopee – Tra Cứu Biểu Đồ Biến Động Giá',
            'description' => 'Tra cứu lịch sử giá sản phẩm Shopee theo các mốc dữ liệu thực tế trong 90 ngày gần đây, giúp bạn tránh giảm giá ảo và cân nhắc trước khi đặt mua.',
        ],
        'seo.price.show' => ['path' => '/lich-su-gia-shopee'],
        'seo.contact' => [
            'path' => '/lien-he',
            'title' => 'Liên Hệ Hỗ Trợ Hoàn Tiền Shopee – Kênh Zalo & Email',
            'description' => 'Kết nối với đội ngũ hỗ trợ Hoàn Tiền Shopee Online qua Zalo và Email. Hướng dẫn chuẩn bị mã đơn hàng khi cần đối soát hoàn tiền hoặc góp ý nội dung.',
        ],
        'seo.privacy' => [
            'path' => '/chinh-sach-bao-mat',
            'title' => 'Thông tin bảo mật và dữ liệu cá nhân',
            'description' => 'Tìm hiểu dữ liệu được dùng cho tài khoản, đối soát và rút tiền trên nền tảng Hoàn Tiền Shopee Online.',
        ],
        'seo.terms' => [
            'path' => '/dieu-khoan-su-dung',
            'title' => 'Điều khoản sử dụng nền tảng hoàn tiền',
            'description' => 'Thông tin về phạm vi dịch vụ, điều kiện sử dụng và trách nhiệm khi mua sắm qua liên kết tiếp thị.',
        ],
        'seo.about' => [
            'path' => '/gioi-thieu',
            'title' => 'Giới Thiệu Hoàn Tiền Shopee Online – Nền Tảng Độc Lập',
            'description' => 'Tìm hiểu về Hoàn Tiền Shopee Online: mô hình tiếp thị liên kết minh bạch, người phụ trách nội dung và bộ công cụ check giá, voucher, hoàn tiền miễn phí.',
        ],
        'seo.cashback-policy' => [
            'path' => '/chinh-sach-hoan-tien',
            'title' => 'Điều Kiện Nhận Hoàn Tiền Shopee & Quy Trình Rút Tiền',
            'description' => 'Tìm hiểu đầy đủ điều kiện ghi nhận đơn Shopee, trạng thái chờ đối soát, hạn mức rút tiền lần đầu, phí rút và cách nhận tiền hoàn về ngân hàng.',
        ],
        'articles.index' => [
            'path' => '/huong-dan',
            'title' => 'Hướng Dẫn Hoàn Tiền Shopee, Săn Sale & Dùng Voucher',
            'description' => 'Cẩm nang hướng dẫn tạo link hoàn tiền Shopee, theo dõi đơn hàng, đọc biểu đồ lịch sử giá và áp dụng mã giảm giá hiệu quả khi mua sắm trực tuyến.',
        ],
        'articles.show' => ['path' => '/huong-dan'],
        'articles.category' => ['path' => '/huong-dan/danh-muc'],
        'converter.index' => [
            'path' => '/',
            'title' => 'Hoàn Tiền Shopee Online – Đổi Link, Check Giá & Voucher',
            'description' => 'Dán link Shopee miễn phí để kiểm tra giá, xem lịch sử giá 90 ngày, tra cứu mã giảm giá và tạo link nhận hoàn tiền minh bạch rút về tài khoản ngân hàng.',
        ],
        'seo.check-price' => [
            'path' => '/check-gia-shopee',
            'title' => 'Check Giá Shopee Online – Dán Link Kiểm Tra Giá Miễn Phí',
            'description' => 'Dán link sản phẩm hoặc link rút gọn Shopee để check giá ghi nhận mới nhất, đối chiếu lịch sử biến động giá và kiểm tra ưu đãi miễn phí trước khi đặt hàng.',
        ],
        'seo.check-cashback' => [
            'path' => '/check-hoan-tien-shopee',
            'title' => 'Check Hoàn Tiền Shopee – Ước Tính Tiền Hoàn Miễn Phí',
            'description' => 'Dán link sản phẩm Shopee để ước tính tiền hoàn dự kiến trước khi mua. Tra cứu hoàn toàn miễn phí, không cần đăng nhập để kiểm tra mức hoàn tiền.',
        ],
        'deals.index' => [
            'path' => '/san-deal-shopee',
            'title' => 'Săn Deal Shopee Hôm Nay – Ưu Đãi Hot & Nhận Hoàn Tiền',
            'description' => 'Khám phá deal hot, chiến dịch và gian hàng Shopee cập nhật mỗi ngày. So sánh giá sản phẩm, xem lịch sử giá và kiểm tra điều kiện hoàn tiền trước khi mua.',
        ],
        'vouchers.index' => [
            'path' => '/ma-giam-gia-shopee',
            'title' => 'Mã Giảm Giá Shopee Hôm Nay – Tra Cứu Voucher & Freeship',
            'description' => 'Tổng hợp mã giảm giá Shopee, voucher toàn sàn, voucher shop và mã freeship cập nhật hàng ngày. Kiểm tra nhanh thời hạn, đơn tối thiểu và điều kiện áp dụng.',
        ],
    ],
];
