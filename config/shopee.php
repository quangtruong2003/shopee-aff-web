<?php

return [
    // Fallback Affiliate ID nếu chưa tạo tài khoản active trong Filament Admin.
    'affiliate_id' => env('SHOPEE_AFFILIATE_ID'),

    // Optional env fallbacks (ưu tiên cấu hình trong Filament Admin -> Cài đặt hệ thống).
    'open_api_app_id' => env('SHOPEE_OPEN_API_APP_ID'),
    'open_api_secret' => env('SHOPEE_OPEN_API_SECRET'),
    'data_api_url' => env('SHOPEE_DATA_API_URL', 'https://data.addlivetag.com/product-data/product-data.php'),
    'data_api_key' => env('SHOPEE_DATA_API_KEY'),
    'addlivetag_data_base_url' => env('ADDLIVETAG_DATA_BASE_URL', 'https://data.addlivetag.com'),
    'addlivetag_api_base_url' => env('ADDLIVETAG_API_BASE_URL', 'https://addlivetag.com/api/v1'),

    // Opt-in only after the account holder verifies Shopee permits this workflow.
    'browser_shortlink' => [
        'enabled' => env('SHOPEE_BROWSER_SHORTLINK_ENABLED', false),
        'activation_required' => env('SHOPEE_BROWSER_SHORTLINK_ACTIVATION_REQUIRED', true),
        'diagnostic_product_url' => env('SHOPEE_BROWSER_DIAGNOSTIC_PRODUCT_URL', 'https://shopee.vn/product/1608621545/43363310862'),
        'url' => env('SHOPEE_BROWSER_SHORTLINK_URL', 'http://127.0.0.1:8765'),
        'token' => env('SHOPEE_BROWSER_SHORTLINK_TOKEN'),
        'busy_retry_ms' => (int) env('SHOPEE_BROWSER_SHORTLINK_BUSY_RETRY_MS', 24000),
        'busy_retry_interval_ms' => (int) env('SHOPEE_BROWSER_SHORTLINK_BUSY_RETRY_INTERVAL_MS', 400),
        'connection_retry_ms' => (int) env('SHOPEE_BROWSER_SHORTLINK_CONNECTION_RETRY_MS', 5000),
    ],

    'portal_canary' => [
        'enabled' => env('SHOPEE_PORTAL_CANARY_ENABLED', true),
    ],

    'resolve_timeout_seconds' => 8,
    'max_redirect_hops' => 8,

    // Cấu hình mặc định cho đồng bộ đơn hàng Shopee tự động (ưu tiên cấu hình trong Filament Admin).
    'order_sync' => [
        'enabled' => (bool) env('SHOPEE_ORDER_SYNC_ENABLED', true),
        'interval_minutes' => (int) env('SHOPEE_ORDER_SYNC_INTERVAL_MINUTES', 360),
        'provider' => (string) env('SHOPEE_ORDER_SYNC_PROVIDER', 'auto'),
        'lookback_days' => (int) env('SHOPEE_ORDER_SYNC_LOOKBACK_DAYS', 7),
        'reconcile_days' => (int) env('SHOPEE_ORDER_SYNC_RECONCILE_DAYS', 30),
    ],

    // Cấu hình giới hạn cho đối soát lịch sử đơn hàng & bổ sung hoa hồng Xtra.
    'historical_reconcile' => [
        'enabled' => (bool) env('SHOPEE_HISTORICAL_RECONCILE_ENABLED', true),
        'max_days' => (int) env('SHOPEE_HISTORICAL_RECONCILE_MAX_DAYS', 365),
        'batch_size' => (int) env('SHOPEE_HISTORICAL_RECONCILE_BATCH_SIZE', 100),
        'anomaly_max_row_delta_vnd' => (int) env('SHOPEE_HISTORICAL_RECONCILE_ANOMALY_MAX_ROW_DELTA_VND', 5_000_000),
        'anomaly_max_batch_delta_vnd' => (int) env('SHOPEE_HISTORICAL_RECONCILE_ANOMALY_MAX_BATCH_DELTA_VND', 50_000_000),
    ],

    // Domain an_redir chuẩn 2026 theo quốc gia.
    'countries' => [
        'vn' => ['storefront' => 'shopee.vn', 'redir' => 'https://s.shopee.vn/an_redir', 'label' => 'Việt Nam'],
        'id' => ['storefront' => 'shopee.co.id', 'redir' => 'https://s.shopee.co.id/an_redir', 'label' => 'Indonesia'],
        'th' => ['storefront' => 'shopee.co.th', 'redir' => 'https://s.shopee.co.th/an_redir', 'label' => 'Thái Lan'],
        'my' => ['storefront' => 'shopee.com.my', 'redir' => 'https://s.shopee.com.my/an_redir', 'label' => 'Malaysia'],
        'ph' => ['storefront' => 'shopee.ph', 'redir' => 'https://s.shopee.ph/an_redir', 'label' => 'Philippines'],
        'sg' => ['storefront' => 'shopee.sg', 'redir' => 'https://s.shopee.sg/an_redir', 'label' => 'Singapore'],
        'tw' => ['storefront' => 'shopee.tw', 'redir' => 'https://s.shopee.tw/an_redir', 'label' => 'Đài Loan'],
        'br' => ['storefront' => 'shopee.com.br', 'redir' => 'https://s.shopee.com.br/an_redir', 'label' => 'Brazil'],
        'mx' => ['storefront' => 'shopee.com.mx', 'redir' => 'https://s.shopee.com.mx/an_redir', 'label' => 'Mexico'],
        'cl' => ['storefront' => 'shopee.cl', 'redir' => 'https://s.shopee.cl/an_redir', 'label' => 'Chile'],
        'co' => ['storefront' => 'shopee.com.co', 'redir' => 'https://s.shopee.com.co/an_redir', 'label' => 'Colombia'],
    ],
];
