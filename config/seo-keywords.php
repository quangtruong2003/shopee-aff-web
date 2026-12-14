<?php

$clusters = [
    'check-price' => [
        'label' => 'Tra cứu giá',
        'route' => 'seo.check-price',
        'intent' => 'transactional',
        'terms' => [
            'check giá Shopee',
            'kiểm tra giá Shopee',
            'tra giá Shopee',
            'check giá sản phẩm Shopee',
            'dán link Shopee check giá',
            'kiểm tra giá bằng link Shopee',
            'công cụ check giá Shopee',
            'tool check giá Shopee',
            'xem giá Shopee online',
            'tra cứu giá sản phẩm Shopee',
            'check giá link rút gọn Shopee',
            'so sánh giá Shopee trước khi mua',
            'kiểm tra giá Shopee trên điện thoại',
            'check giá Shopee miễn phí',
            'xem giá niêm yết Shopee',
            'kiểm tra giá hiện tại Shopee',
        ],
    ],
    'price-history' => [
        'label' => 'Lịch sử giá',
        'route' => 'seo.price.index',
        'intent' => 'informational',
        'terms' => [
            'lịch sử giá Shopee',
            'check lịch sử giá Shopee',
            'biểu đồ giá Shopee',
            'tra cứu lịch sử giá Shopee',
            'theo dõi biến động giá Shopee',
            'giá thấp nhất Shopee',
            'xem giá cũ Shopee',
            'check sale ảo Shopee',
            'kiểm tra giảm giá ảo Shopee',
            'so sánh giá trước và sau sale',
            'check giá 90 ngày Shopee',
            'xem biểu đồ biến động giá',
            'lịch sử giá sản phẩm Shopee',
            'check giá trước sale Shopee',
            'công cụ theo dõi giá Shopee',
            'kiểm tra giá gốc Shopee',
        ],
    ],
    'cashback' => [
        'label' => 'Hoàn tiền',
        'route' => 'converter.index',
        'intent' => 'transactional',
        'terms' => [
            'hoàn tiền Shopee',
            'cashback Shopee',
            'mua Shopee hoàn tiền',
            'web hoàn tiền Shopee',
            'đổi link Shopee',
            'đổi link hoàn tiền Shopee',
            'tạo link hoàn tiền Shopee',
            'mua hàng Shopee nhận lại tiền',
            'mua sắm hoàn tiền Shopee',
            'trang hoàn tiền Shopee',
            'đổi link cashback Shopee',
            'hoàn tiền khi mua hàng Shopee',
            'link mua hàng hoàn tiền',
            'tiết kiệm khi mua Shopee',
            'mua Shopee qua link hoàn tiền',
        ],
    ],
    'cashback-estimate' => [
        'label' => 'Ước tính tiền hoàn',
        'route' => 'seo.check-cashback',
        'intent' => 'transactional',
        'terms' => [
            'check hoàn tiền Shopee',
            'kiểm tra tiền hoàn Shopee',
            'tính tiền hoàn Shopee',
            'tra cứu hoàn tiền Shopee',
            'check sản phẩm hoàn tiền Shopee',
            'dán link Shopee check hoàn tiền',
            'ước tính tiền hoàn Shopee',
            'công cụ tính cashback Shopee',
            'sản phẩm Shopee được hoàn bao nhiêu',
            'kiểm tra hoàn tiền trước khi mua',
            'tính cashback Shopee',
            'check tiền hoàn dự kiến',
        ],
    ],
    'voucher' => [
        'label' => 'Voucher',
        'route' => 'vouchers.index',
        'intent' => 'transactional',
        'terms' => [
            'voucher Shopee',
            'mã giảm giá Shopee',
            'mã Shopee hôm nay',
            'voucher Shopee hôm nay',
            'tìm mã giảm giá Shopee',
            'tra cứu voucher Shopee',
            'mã khuyến mãi Shopee',
            'mã giảm giá Shopee mới',
            'check voucher Shopee',
            'mã giảm giá toàn sàn Shopee',
            'voucher shop Shopee',
            'mã giảm Shopee',
            'kho voucher Shopee',
            'ưu đãi Shopee hôm nay',
            'điều kiện voucher Shopee',
            'mã giảm giá Shopee còn hiệu lực',
        ],
    ],
    'shipping' => [
        'label' => 'Freeship',
        'route' => 'vouchers.index',
        'intent' => 'transactional',
        'terms' => [
            'mã freeship Shopee',
            'voucher freeship Shopee',
            'mã miễn phí vận chuyển Shopee',
            'miễn phí ship Shopee',
            'freeship Shopee hôm nay',
            'mã vận chuyển Shopee',
            'voucher giảm phí ship',
            'cách tìm mã freeship Shopee',
            'mã freeship Shopee còn hạn',
            'ưu đãi vận chuyển Shopee',
        ],
    ],
    'deals' => [
        'label' => 'Săn deal',
        'route' => 'deals.index',
        'intent' => 'transactional',
        'terms' => [
            'săn deal Shopee',
            'săn sale Shopee',
            'deal Shopee hôm nay',
            'deal hot Shopee',
            'flash sale Shopee',
            'săn flash sale Shopee',
            'ưu đãi Shopee',
            'deal giảm giá Shopee',
            'sản phẩm sale Shopee',
            'săn deal điện tử Shopee',
            'săn deal đồ gia dụng Shopee',
            'săn deal mỹ phẩm Shopee',
            'mua Shopee giá rẻ',
            'săn sale cuối tháng Shopee',
            'săn sale ngày đôi Shopee',
        ],
    ],
    'guides' => [
        'label' => 'Hướng dẫn',
        'route' => 'articles.index',
        'intent' => 'informational',
        'terms' => [
            'cách mua hàng Shopee được hoàn tiền',
            'hoàn tiền Shopee là gì',
            'cách nhận hoàn tiền Shopee',
            'cách rút tiền hoàn Shopee',
            'bao lâu nhận tiền hoàn Shopee',
            'vì sao đơn không được hoàn tiền',
            'cách dùng voucher Shopee',
            'cách kiểm tra lịch sử giá Shopee',
            'cách nhận biết giảm giá ảo',
            'cách so sánh giá giữa các shop',
            'cách mua Shopee tiết kiệm',
            'cách săn sale Shopee hiệu quả',
            'tiền hoàn và voucher khác nhau thế nào',
            'voucher Shopee không áp dụng được',
            'cách tính giảm tối đa voucher',
        ],
    ],
    'brand' => [
        'label' => 'Thương hiệu',
        'route' => 'converter.index',
        'intent' => 'navigational',
        'terms' => [
            'hoantienshopee online',
            'hoantienshopee.online',
            'hoantienshopee',
            'Hoàn Tiền Shopee Online',
            'web hoantienshopee',
        ],
    ],
];

$research = json_decode(file_get_contents(__DIR__.'/seo-keyword-research.json'), true, flags: JSON_THROW_ON_ERROR);
$seen = [];
foreach ($clusters as $key => $cluster) {
    foreach ($cluster['terms'] as $term) {
        $seen[mb_strtolower($term)] = true;
    }
}
foreach ($research['clusters'] as $key => $rows) {
    if (! isset($clusters[$key])) {
        continue;
    }
    $clusters[$key]['research_count'] = count($rows);
    foreach ($rows as $row) {
        $term = $row['term'];
        if (! isset($seen[mb_strtolower($term)])) {
            $clusters[$key]['terms'][] = $term;
            $seen[mb_strtolower($term)] = true;
        }
    }
}

return $clusters;
