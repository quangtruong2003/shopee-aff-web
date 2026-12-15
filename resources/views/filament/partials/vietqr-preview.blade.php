@php
    /** @var \App\Models\Withdrawal $withdrawal */
    $withdrawal = $record ?? (isset($getRecord) ? $getRecord() : null);
    $qrUrl = $withdrawal?->vietQrUrl('compact2');
@endphp

@if ($withdrawal)
    <div
        class="shopee-vietqr"
        x-data="{
            copiedKey: null,
            copyStatus: '',
            timer: null,
            async copy(key, value, label) {
                const text = String(value ?? '').trim();
                if (!text) return;
                let ok = false;
                if (navigator.clipboard && window.isSecureContext) {
                    try {
                        await navigator.clipboard.writeText(text);
                        ok = true;
                    } catch {}
                }
                if (!ok) {
                    const ta = document.createElement('textarea');
                    ta.value = text;
                    ta.setAttribute('readonly', '');
                    ta.style.position = 'fixed';
                    ta.style.opacity = '0';
                    ta.style.pointerEvents = 'none';
                    document.body.appendChild(ta);
                    ta.select();
                    try { ok = document.execCommand('copy'); } catch { ok = false; }
                    ta.remove();
                }
                this.copiedKey = ok ? key : null;
                this.copyStatus = ok ? ('Đã sao chép ' + label) : ('Không thể tự sao chép ' + label);
                clearTimeout(this.timer);
                this.timer = setTimeout(() => { this.copiedKey = null; }, 2000);
            },
        }"
    >
        <div class="shopee-vietqr__qr-panel">
            @if ($qrUrl)
                <img
                    src="{{ $qrUrl }}"
                    alt="VietQR {{ $withdrawal->transfer_code }}"
                    class="shopee-vietqr__image"
                />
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
                <span class="shopee-vietqr__value inline-flex flex-wrap items-center justify-end gap-2">
                    <strong class="shopee-vietqr__value--mono">{{ $withdrawal->bank_account_number }}</strong>
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        outlined
                        icon="heroicon-o-clipboard-document"
                        x-on:click="copy('account', @js((string) $withdrawal->bank_account_number), 'số tài khoản')"
                        aria-label="Sao chép số tài khoản"
                    >
                        <span x-text="copiedKey === 'account' ? 'Đã chép' : 'Sao chép'"></span>
                    </x-filament::button>
                </span>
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
                <span class="shopee-vietqr__value inline-flex flex-wrap items-center justify-end gap-2">
                    <strong class="shopee-vietqr__value--amount">{{ number_format((int) $withdrawal->net_amount_vnd, 0, ',', '.') }}đ</strong>
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        outlined
                        icon="heroicon-o-clipboard-document"
                        x-on:click="copy('amount', @js((string) (int) $withdrawal->net_amount_vnd), 'số tiền thực chuyển')"
                        aria-label="Sao chép số tiền thực chuyển"
                    >
                        <span x-text="copiedKey === 'amount' ? 'Đã chép' : 'Sao chép'"></span>
                    </x-filament::button>
                </span>
            </div>

            <div class="shopee-vietqr__transfer">
                <span class="shopee-vietqr__label">Nội dung CK:</span>
                <span class="shopee-vietqr__value inline-flex flex-wrap items-center justify-end gap-2">
                    <strong class="shopee-vietqr__value--mono shopee-vietqr__value--transfer">{{ $withdrawal->transfer_code }}</strong>
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        outlined
                        icon="heroicon-o-clipboard-document"
                        x-on:click="copy('transfer', @js((string) $withdrawal->transfer_code), 'nội dung chuyển khoản')"
                        aria-label="Sao chép nội dung chuyển khoản"
                    >
                        <span x-text="copiedKey === 'transfer' ? 'Đã chép' : 'Sao chép'"></span>
                    </x-filament::button>
                </span>
            </div>

            <span class="fi-sr-only" role="status" aria-live="polite" x-text="copyStatus"></span>
        </div>
    </div>
@endif
