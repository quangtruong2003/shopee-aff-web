@php
    $firstMin = number_format((int) $converterSettings->first_withdrawal_min_vnd, 0, ',', '.').'đ';
    $nextMin = number_format((int) $converterSettings->subsequent_withdrawal_min_vnd, 0, ',', '.').'đ';
    $telegramBotUsername = $converterSettings->effectiveTelegramBotUsername();
    $steps = [
        ['Dán link sản phẩm', 'Sao chép đường dẫn từ nút Chia sẻ trên Shopee và dán vào ô tạo link.'],
        ['Mua qua link vừa tạo', 'Bấm Mở Shopee và đặt đơn trong cùng phiên. Bạn vẫn dùng được mã giảm giá đủ điều kiện.'],
        ['Nhận tiền vào ví', "Sau khi Shopee đối soát, bạn có thể rút về ngân hàng từ {$firstMin} lần đầu và {$nextMin} các lần sau."],
    ];
@endphp
@guest
<section class="how-to" id="how-to" aria-labelledby="how-to-heading">
    <div class="section-heading">
        <div><h2 class="section-title" id="how-to-heading">3 bước nhận hoàn tiền Shopee</h2><a href="#how-to" data-cashback-guide class="text-link text-sm">Cách nhận hoàn tiền</a></div>
        <a class="text-link btn btn-ghost btn-sm" href="{{ route('register') }}">Tạo tài khoản <x-ui-icon name="arrow" /></a>
    </div>
    <ol class="how-to-steps">
        @include('partials.cashback-steps')
    </ol>
</section>
@else
    <a href="{{ route('seo.cashback-policy') }}" data-cashback-guide class="converter-guide-link text-link">Cách nhận hoàn tiền <x-ui-icon name="arrow" /></a>
@endguest
<dialog class="guide-dialog" data-cashback-guide-dialog aria-labelledby="cashback-guide-title" aria-describedby="cashback-guide-description">
    <h2 class="section-title" id="cashback-guide-title">Cách nhận hoàn tiền</h2>
    <p class="page-description" id="cashback-guide-description">Mua qua link vừa tạo để Shopee ghi nhận nguồn giới thiệu.</p>
    <ol class="guide-steps">
        @include('partials.cashback-steps')
    </ol>
    <form method="dialog" data-no-progress>
        <button type="submit" class="btn btn-primary" autofocus>Đã hiểu</button>
    </form>
</dialog>
@guest
    @if ($telegramBotUsername)
        <section class="sp-panel-card telegram-row">
            <div class="sp-telegram-copy">

                <div>
                    <h2 class="section-title">Đổi link &amp; săn deal trên Telegram</h2>
                    <p>Gửi link Shopee cho bot để nhận ảnh sản phẩm, lịch sử giá và thông báo hoàn tiền tự động.</p>
                </div>
            </div>
            <a href="https://t.me/{{ $telegramBotUsername }}" target="_blank" rel="noopener noreferrer" class="btn btn-secondary">
                <span>Mở Bot {{ '@'.$telegramBotUsername }}</span><x-ui-icon name="external" />
            </a>
        </section>
    @endif

    <section class="sp-panel-card cashback-faq" aria-labelledby="faq-heading">
        <div class="sp-faq-head">

            <h2 class="section-title" id="faq-heading">Câu hỏi thường gặp</h2>
        </div>
        <div class="sp-faq-list">
            @foreach ([
                ['Khi nào cần đăng nhập?', 'Hãy đăng nhập trước khi tạo link để link mang mã theo dõi của bạn. Link tạo khi chưa đăng nhập không tự ghi nhận tiền vào ví.'],
                ['Tôi còn dùng được voucher Shopee không?', 'Có. Bạn vẫn chọn được voucher, ưu đãi vận chuyển và Shopee Xu đủ điều kiện trong phiên đặt hàng.'],
                ['Khi nào đơn xuất hiện?', 'Đơn xuất hiện sau khi hệ thống nhận báo cáo từ Shopee. Mục Đơn hàng hiển thị thời điểm cập nhật đối soát gần nhất.'],
                ['Có thể rút từ bao nhiêu?', "Mốc rút lần đầu là {$firstMin}. Sau lần rút thành công đầu tiên, mốc là {$nextMin}. Bạn thấy phí và số tiền thực nhận trước khi xác nhận."],
                ['Vì sao đơn có thể không được hoàn?', 'Shopee xét nguồn nhấp cuối cùng. Mở link vừa tạo rồi đặt đơn trong cùng phiên và tránh bấm qua livestream, video hoặc link giới thiệu khác trước khi thanh toán.'],
            ] as [$question, $answer])
                <details class="faq-item">
                    <summary>{{ $question }} <x-ui-icon name="chevron" class="faq-chevron" /></summary>
                    <p>{{ $answer }}</p>
                </details>
            @endforeach
        </div>
    </section>
@endguest
