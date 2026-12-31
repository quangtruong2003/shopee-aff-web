@php
    /** @var \App\Models\Withdrawal $withdrawal */
    $withdrawal = $record ?? (isset($getRecord) ? $getRecord() : null);
    $qrUrl = $withdrawal?->vietQrUrl('compact2');
    $jsonFlags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT;
    $accountJson = $withdrawal ? json_encode((string) $withdrawal->bank_account_number, $jsonFlags) : '""';
    $amountJson = $withdrawal ? json_encode((string) (int) $withdrawal->net_amount_vnd, $jsonFlags) : '""';
    $transferJson = $withdrawal ? json_encode((string) $withdrawal->transfer_code, $jsonFlags) : '""';
@endphp

@if ($withdrawal)
    <div
        class="shopee-vietqr"
        x-data="{
            copiedKey: null,
            copyStatus: '',
            timer: null,
            qrLoaded: false,
            qrError: false,
            init() {
                this.$nextTick(() => {
                    const img = this.$refs.qrImage;
                    if (img?.complete && img.getAttribute('src')?.trim()) {
                        this.qrLoaded = img.naturalWidth > 0;
                        this.qrError = !this.qrLoaded;
                    }
                });
            },
            retryQr() {
                const img = this.$refs.qrImage;
                this.qrError = false;
                this.qrLoaded = false;
                if (!img) return;
                const src = img.dataset.qrSrc || '';
                img.removeAttribute('src');
                this.$nextTick(() => {
                    img.src = src;
                    if (img.complete && img.naturalWidth > 0) {
                        this.qrLoaded = true;
                    }
                });
            },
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
        <div class="shopee-vietqr__details">
            <div class="shopee-vietqr__title">
                Thông tin chuyển khoản nhanh
            </div>

            <div class="shopee-vietqr__row">
                <span class="shopee-vietqr__label">Chủ tài khoản:</span>
                <strong class="shopee-vietqr__value">{{ $withdrawal->bank_account_name }}</strong>
            </div>

            <div class="shopee-vietqr__row">
                <span class="shopee-vietqr__label">Ngân hàng:</span>
                <strong class="shopee-vietqr__value">{{ $withdrawal->bankName() }}</strong>
            </div>

            <div class="shopee-vietqr__row">
                <span class="shopee-vietqr__label">Số tài khoản:</span>
                <span class="shopee-vietqr__value shopee-vietqr__value-group">
                    <strong class="shopee-vietqr__value--mono">{{ $withdrawal->bank_account_number }}</strong>
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        outlined
                        icon="heroicon-o-clipboard-document"
                        x-on:click="copy('account', {{ $accountJson }}, 'số tài khoản')"
                        aria-label="Sao chép số tài khoản"
                    >
                        <span x-text="copiedKey === 'account' ? 'Đã chép' : 'Sao chép'"></span>
                    </x-filament::button>
                </span>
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
                <span class="shopee-vietqr__value shopee-vietqr__value-group">
                    <strong class="shopee-vietqr__value--amount">{{ number_format((int) $withdrawal->net_amount_vnd, 0, ',', '.') }}đ</strong>
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        outlined
                        icon="heroicon-o-clipboard-document"
                        x-on:click="copy('amount', {{ $amountJson }}, 'số tiền thực chuyển')"
                        aria-label="Sao chép số tiền thực chuyển"
                    >
                        <span x-text="copiedKey === 'amount' ? 'Đã chép' : 'Sao chép'"></span>
                    </x-filament::button>
                </span>
            </div>

            <div class="shopee-vietqr__transfer">
                <span class="shopee-vietqr__label">Nội dung CK:</span>
                <span class="shopee-vietqr__value shopee-vietqr__value-group">
                    <strong class="shopee-vietqr__value--mono shopee-vietqr__value--transfer">{{ $withdrawal->transfer_code }}</strong>
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        outlined
                        icon="heroicon-o-clipboard-document"
                        x-on:click="copy('transfer', {{ $transferJson }}, 'nội dung chuyển khoản')"
                        aria-label="Sao chép nội dung chuyển khoản"
                    >
                        <span x-text="copiedKey === 'transfer' ? 'Đã chép' : 'Sao chép'"></span>
                    </x-filament::button>
                </span>
            </div>

            <span class="fi-sr-only" role="status" aria-live="polite" x-text="copyStatus"></span>
        </div>

        <div class="shopee-vietqr__qr-panel">
            @if ($qrUrl)
                <div
                    class="shopee-vietqr__frame"
                    x-bind:aria-busy="(!qrLoaded && !qrError) ? 'true' : 'false'"
                >
                    <div
                        class="shopee-vietqr__placeholder admin-shimmer"
                        x-show="!qrLoaded && !qrError"
                        aria-hidden="true"
                    ></div>

                    <img
                        x-ref="qrImage"
                        src="{{ $qrUrl }}"
                        data-qr-src="{{ $qrUrl }}"
                        alt="VietQR {{ $withdrawal->transfer_code }}"
                        width="280"
                        height="280"
                        decoding="async"
                        class="shopee-vietqr__image"
                        x-bind:class="{ 'is-loaded': qrLoaded, 'is-hidden': qrError }"
                        x-on:load="qrLoaded = true; qrError = false"
                        x-on:error="qrError = true; qrLoaded = false"
                    />

                    <div
                        class="shopee-vietqr__fallback"
                        role="alert"
                        x-cloak
                        x-show="qrError"
                    >
                        <p class="shopee-vietqr__fallback-text">Không thể hiển thị ảnh mã VietQR. Dữ liệu đối chiếu tài khoản, số tiền thực chuyển và nội dung CK bên cạnh vẫn giữ nguyên.</p>
                        <x-filament::button
                            type="button"
                            size="sm"
                            color="gray"
                            outlined
                            icon="heroicon-o-arrow-path"
                            x-on:click="retryQr()"
                        >
                            Thử lại
                        </x-filament::button>
                    </div>
                </div>
            @else
                <div class="shopee-vietqr__error" role="alert">
                    Không thể tạo ảnh mã VietQR tự động (mã ngân hàng <strong>{{ $withdrawal->bank_code }}</strong> hoặc định dạng số tài khoản chưa hỗ trợ tạo QR). Vẫn có thể đối chiếu và sao chép trực tiếp thông tin chuyển khoản bên cạnh trước khi xác nhận.
                </div>
            @endif
        </div>
    </div>
@endif
