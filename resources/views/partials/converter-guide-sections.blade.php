@php
    $firstMin = number_format((int) $converterSettings->first_withdrawal_min_vnd, 0, ',', '.').'đ';
    $nextMin = number_format((int) $converterSettings->subsequent_withdrawal_min_vnd, 0, ',', '.').'đ';
    $withdrawalFee = (int) $converterSettings->withdrawal_fee_vnd;
    $withdrawalFeeLabel = number_format($withdrawalFee, 0, ',', '.').'đ';
    $telegramBotUsername = $converterSettings->effectiveTelegramBotUsername();
    $steps = [
        ['Dán link sản phẩm', 'Trên trang sản phẩm, chọn “Chia sẻ”, sao chép link rồi dán vào ô trên.'],
        ['Mở link vừa tạo và đặt hàng', 'Đặt mua trong cùng phiên. Bạn vẫn dùng được voucher và mã miễn phí vận chuyển đủ điều kiện.'],
        ['Nhận tiền vào ví', 'Sau khi hết hạn đổi trả, sàn đối soát đơn hàng. Bạn có thể rút tiền khi đơn được xác nhận hợp lệ.'],
    ];
@endphp
<div class="how-to" id="how-to">
    <section aria-labelledby="how-to-heading">
        <h2 class="section-title" id="how-to-heading">3 bước nhận hoàn tiền mua sắm</h2>
        <ol class="how-to-steps">
            @include('partials.cashback-steps')
        </ol>
    </section>

    <section class="sp-cashflow-card" aria-labelledby="cashflow-heading">
        <h2 class="section-title" id="cashflow-heading">Rút tiền về ngân hàng</h2>
        <p>Tiền hoàn đến từ hoa hồng sàn trả cho đơn hợp lệ. Bạn không cần nạp tiền, mua gói hay làm nhiệm vụ.</p>
        <dl class="num-tabular">
            <div><dt>Rút lần đầu từ</dt><dd>{{ $firstMin }}</dd></div>
            <div><dt>Các lần sau từ</dt><dd>{{ $nextMin }}</dd></div>
            <div><dt>Phí mỗi lần rút</dt><dd>{{ $withdrawalFeeLabel }}</dd></div>
        </dl>
    </section>
</div>

@if ($telegramBotUsername)
    <section class="telegram-row" aria-label="Bot Telegram">
        <div class="sp-telegram-copy">
            <img src="{{ \App\Support\PublicAsset::url('brand/telegram.svg') }}" alt="" width="20" height="20" aria-hidden="true" decoding="async">
            <p>Đổi link và nhận thông báo hoàn tiền trên Telegram</p>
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
            ['Có dùng được voucher mua sắm không?', 'Có. Bạn vẫn áp dụng bình thường mọi voucher giảm giá, freeship và xu thưởng đủ điều kiện khi đặt hàng.'],
            ['Khi nào đơn xuất hiện?', 'Đơn hiển thị sau khi hệ thống nhận báo cáo đối soát từ sàn đối tác. Mục Đơn hàng hiển thị mốc cập nhật gần nhất.'],
            ['Có thể rút từ bao nhiêu?', "Từ {$firstMin} cho lần rút đầu tiên và {$nextMin} cho các lần sau. Ví hiển thị phí rút {$withdrawalFeeLabel} và số tiền thực nhận trước khi bạn xác nhận."],
        ] as [$question, $answer])
            <details class="faq-item">
                <summary>{{ $question }} <x-ui-icon name="chevron" class="faq-chevron" /></summary>
                <p>{{ $answer }}</p>
            </details>
        @endforeach
    </div>
</section>
