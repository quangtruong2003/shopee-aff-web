@php
    $firstMin = number_format((int) $converterSettings->first_withdrawal_min_vnd, 0, ',', '.').'đ';
    $nextMin = number_format((int) $converterSettings->subsequent_withdrawal_min_vnd, 0, ',', '.').'đ';
    $telegramBotUsername = $converterSettings->effectiveTelegramBotUsername();
    $steps = [
        ['Dán link sản phẩm', 'Sao chép link từ Shopee và dán vào ô trên.'],
        ['Mở link & đặt đơn', 'Đặt mua trong cùng phiên, vẫn áp dụng voucher bình thường.'],
        ['Nhận tiền vào ví', "Đối soát xong rút về ngân hàng từ {$firstMin} (lần sau {$nextMin})."],
    ];
@endphp
<section class="how-to" id="how-to" aria-labelledby="how-to-heading">
    <h2 class="how-to-eyebrow" id="how-to-heading">3 bước nhận hoàn tiền Shopee</h2>
    <ol class="how-to-steps">
        @include('partials.cashback-steps')
    </ol>
</section>

@if ($telegramBotUsername)
    <section class="telegram-row" aria-label="Bot Telegram">
        <div class="sp-telegram-copy">
            <img src="{{ \App\Support\PublicAsset::url('brand/telegram.svg') }}" alt="" width="20" height="20" aria-hidden="true" decoding="async">
            <p>Đổi link &amp; nhận thông báo hoàn tiền tự động trên Telegram</p>
        </div>
        <a href="https://t.me/{{ $telegramBotUsername }}" target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm">
            <span>Mở Bot {{ '@'.$telegramBotUsername }}</span><x-ui-icon name="external" />
        </a>
    </section>
@endif

<section class="cashback-faq" aria-labelledby="faq-heading">
    <div class="sp-faq-head">
        <h2 class="section-title" id="faq-heading">Câu hỏi thường gặp</h2>
        <a class="text-link sp-faq-policy-link" href="{{ route('seo.cashback-policy') }}">Điều kiện hoàn tiền <x-ui-icon name="arrow" /></a>
    </div>
    <div class="sp-faq-list">
        @foreach ([
            ['Khi nào cần đăng nhập?', 'Đăng nhập trước khi tạo link để gắn mã theo dõi của bạn. Link tạo khi chưa đăng nhập sẽ không ghi nhận tiền vào ví.'],
            ['Có dùng được voucher Shopee không?', 'Có. Bạn vẫn áp dụng bình thường mọi voucher giảm giá, freeship và Shopee Xu đủ điều kiện khi đặt hàng.'],
            ['Khi nào đơn xuất hiện?', 'Đơn hiển thị sau khi hệ thống nhận báo cáo đối soát từ Shopee. Mục Đơn hàng hiển thị mốc cập nhật gần nhất.'],
            ['Có thể rút từ bao nhiêu?', "Từ {$firstMin} cho lần rút đầu tiên và {$nextMin} cho các lần sau; phí và số tiền thực nhận hiển thị rõ trước khi xác nhận."],
        ] as [$question, $answer])
            <details class="faq-item">
                <summary>{{ $question }} <x-ui-icon name="chevron" class="faq-chevron" /></summary>
                <p>{{ $answer }}</p>
            </details>
        @endforeach
    </div>
</section>
