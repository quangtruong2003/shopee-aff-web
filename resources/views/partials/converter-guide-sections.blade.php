@php
    $firstMin = number_format((int) $converterSettings->first_withdrawal_min_vnd, 0, ',', '.').'đ';
    $nextMin = number_format((int) $converterSettings->subsequent_withdrawal_min_vnd, 0, ',', '.').'đ';
    $withdrawalFee = (int) $converterSettings->withdrawal_fee_vnd;
    $withdrawalFeeLabel = $withdrawalFee === 0 ? '0đ phí' : 'phí '.number_format($withdrawalFee, 0, ',', '.').'đ';
    $telegramBotUsername = $converterSettings->effectiveTelegramBotUsername();
    $steps = [
        ['Dán link sản phẩm', 'Sao chép link từ sàn đối tác và dán vào ô trên.'],
        ['Mở link & đặt đơn', 'Đặt mua trong cùng phiên, vẫn áp dụng voucher bình thường.'],
        ['Nhận tiền vào ví', "Đối soát xong rút về ngân hàng từ {$firstMin} (lần sau {$nextMin})."],
    ];
@endphp
<section class="how-to" id="how-to" aria-labelledby="how-to-heading">
    <h2 class="section-title" id="how-to-heading">3 bước nhận hoàn tiền mua sắm</h2>
    <ol class="how-to-steps">
        @include('partials.cashback-steps')
    </ol>
</section>

<section class="sp-cashflow-card" aria-labelledby="cashflow-heading">
    <div class="sp-cashflow-head">
        <h2 class="section-title" id="cashflow-heading">Minh bạch dòng tiền</h2>
        <p class="sp-cashflow-intro">Tiền hoàn được trích từ hoa hồng tiếp thị liên kết mà sàn đối tác chi trả cho đối tác khi đơn hàng thành công, không thu thêm bất kỳ khoản nào từ người mua.</p>
    </div>
    <ol class="sp-cashflow-flow">
        <li class="sp-cashflow-step">
            <span class="sp-cashflow-label">1. Đặt đơn mua sắm</span>
            <strong class="sp-cashflow-figure num-tabular">500.000đ</strong>
            <p>Bạn mua đơn mua sắm 500.000đ qua link đã đổi, thanh toán đúng 500.000đ trên ứng dụng mua sắm như bình thường và dùng đủ voucher.</p>
        </li>
        <li class="sp-cashflow-step">
            <span class="sp-cashflow-label">2. Sàn đối soát</span>
            <strong class="sp-cashflow-figure">Tự động ghi nhận</strong>
            <p>Sau khi bạn nhận hàng thành công và hết thời gian đổi trả, Sàn đối tác xác nhận giao dịch hợp lệ trong báo cáo đối soát.</p>
        </li>
        <li class="sp-cashflow-step sp-cashflow-step--payout">
            <span class="sp-cashflow-label">3. Mở khóa vào Ví</span>
            <strong class="sp-cashflow-figure num-tabular">Rút {{ $withdrawalFeeLabel }}</strong>
            <p>Tiền hoàn tự động mở khóa vào Ví khả dụng để rút trực tiếp về tài khoản ngân hàng của bạn từ {{ $firstMin }}.</p>
        </li>
    </ol>
    <p class="sp-cashflow-footnote">Ví dụ minh họa quy trình thanh toán và đối soát. Mức hoàn thực tế từng sản phẩm phụ thuộc ngành hàng, gian hàng và kết quả đối soát từ sàn đối tác.</p>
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
            ['Có dùng được voucher mua sắm không?', 'Có. Bạn vẫn áp dụng bình thường mọi voucher giảm giá, freeship và xu thưởng đủ điều kiện khi đặt hàng.'],
            ['Khi nào đơn xuất hiện?', 'Đơn hiển thị sau khi hệ thống nhận báo cáo đối soát từ sàn đối tác. Mục Đơn hàng hiển thị mốc cập nhật gần nhất.'],
            ['Có thể rút từ bao nhiêu?', "Từ {$firstMin} cho lần rút đầu tiên và {$nextMin} cho các lần sau; phí rút ({$withdrawalFeeLabel}) và số tiền thực nhận hiển thị rõ trước khi xác nhận."],
        ] as [$question, $answer])
            <details class="faq-item">
                <summary>{{ $question }} <x-ui-icon name="chevron" class="faq-chevron" /></summary>
                <p>{{ $answer }}</p>
            </details>
        @endforeach
    </div>
</section>
