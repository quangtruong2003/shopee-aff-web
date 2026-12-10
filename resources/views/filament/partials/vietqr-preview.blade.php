@php
    /** @var \App\Models\Withdrawal $withdrawal */
    $withdrawal = $record ?? (isset($getRecord) ? $getRecord() : null);
    $qrUrl = $withdrawal?->vietQrUrl('compact2');
@endphp

@if ($withdrawal)
    <div class="shopee-vietqr">
        <div class="shopee-vietqr__qr-panel">
            @if ($qrUrl)
                <img
                    src="{{ $qrUrl }}"
                    alt="VietQR {{ $withdrawal->transfer_code }}"
                    class="shopee-vietqr__image"
                />
                <a
                    href="{{ $qrUrl }}"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="shopee-vietqr__link"
                >
                    Mở ảnh VietQR kích thước đầy đủ
                </a>
            @else
                <div class="shopee-vietqr__error">
                    Không thể tạo mã VietQR (mã ngân hàng <strong>{{ $withdrawal->bank_code }}</strong> hoặc số tài khoản không hợp lệ).
                </div>
            @endif
        </div>

        <div class="shopee-vietqr__details">
            <div class="shopee-vietqr__title">
                Thông tin chuyển khoản nhanh
            </div>

            <div class="shopee-vietqr__row">
                <span class="shopee-vietqr__label">Ngân hàng:</span>
                <strong class="shopee-vietqr__value">{{ $withdrawal->bankName() }}</strong>
            </div>

            <div class="shopee-vietqr__row">
                <span class="shopee-vietqr__label">Số tài khoản:</span>
                <strong class="shopee-vietqr__value shopee-vietqr__value--mono">{{ $withdrawal->bank_account_number }}</strong>
            </div>

            <div class="shopee-vietqr__row">
                <span class="shopee-vietqr__label">Chủ tài khoản:</span>
                <strong class="shopee-vietqr__value">{{ $withdrawal->bank_account_name }}</strong>
            </div>

            <div class="shopee-vietqr__row shopee-vietqr__row--total">
                <span class="shopee-vietqr__label">Số tiền rút:</span>
                <span class="shopee-vietqr__value">{{ number_format((int) $withdrawal->amount_vnd, 0, ',', '.') }}đ</span>
            </div>

            <div class="shopee-vietqr__row">
                <span class="shopee-vietqr__label">Phí rút:</span>
                <span class="shopee-vietqr__value">{{ number_format((int) $withdrawal->fee_vnd, 0, ',', '.') }}đ</span>
            </div>

            <div class="shopee-vietqr__row">
                <span class="shopee-vietqr__label">Thực chuyển:</span>
                <strong class="shopee-vietqr__value shopee-vietqr__value--amount">{{ number_format((int) $withdrawal->net_amount_vnd, 0, ',', '.') }}đ</strong>
            </div>

            <div class="shopee-vietqr__transfer">
                <span class="shopee-vietqr__label">Nội dung CK:</span>
                <strong class="shopee-vietqr__value shopee-vietqr__value--mono shopee-vietqr__value--transfer">{{ $withdrawal->transfer_code }}</strong>
            </div>
        </div>
    </div>
@endif
