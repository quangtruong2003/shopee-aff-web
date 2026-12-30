@php
    /** @var \App\Models\Withdrawal $withdrawal */
    $withdrawal = $record ?? (isset($getRecord) ? $getRecord() : null);
    $qrUrl = $withdrawal?->vietQrUrl('compact2');
    $money = static fn (mixed $value): string => \App\Filament\Support\AdminTable::money($value);
    $member = $withdrawal?->user;
    $memberLabel = $member ? trim($member->name).' (#'.$member->id.')' : ($withdrawal ? 'Thành viên #'.$withdrawal->user_id : '');
@endphp

@if ($withdrawal)
    <div
        class="shopee-vietqr"
        data-bank="{{ $withdrawal->bankName() }}"
        data-account="{{ $withdrawal->bank_account_number }}"
        data-holder="{{ $withdrawal->bank_account_name }}"
        data-requested-amount="{{ (int) $withdrawal->amount_vnd }}"
        data-fee="{{ (int) $withdrawal->fee_vnd }}"
        data-net-amount="{{ (int) $withdrawal->net_amount_vnd }}"
        data-transfer="{{ $withdrawal->transfer_code }}"
        x-data="{
            copiedKey: null,
            copyStatus: '',
            timer: null,
            qrLoaded: false,
            qrError: false,
            init() {
                this.$nextTick(() => {
                    const img = this.$refs.qrImage;
                    if (img && img.complete && img.naturalWidth > 0) {
                        this.qrLoaded = true;
                        this.qrError = false;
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
                this.copyStatus = ok ? ('Đã sao chép ' + label) : ('Không thể tự sao chép ' + label + '. Hãy chọn và sao chép thủ công giá trị bên dưới.');
                clearTimeout(this.timer);
                this.timer = setTimeout(() => { this.copiedKey = null; this.copyStatus = ''; }, ok ? 2500 : 6000);
            },
        }"
    >
        <div class="shopee-vietqr__context">
            <div>
                <span>Thành viên</span>
                <strong>{{ $memberLabel }}</strong>
            </div>
            <div>
                <span>Trạng thái lệnh</span>
                <strong>{{ $withdrawal->statusLabel() }}</strong>
            </div>
            <div>
                <span>Nội dung chuyển khoản</span>
                <strong class="shopee-vietqr__value--mono">{{ $withdrawal->transfer_code }}</strong>
            </div>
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
                        <p class="shopee-vietqr__fallback-text">Không thể hiển thị ảnh mã VietQR. Hãy dùng thông tin chuyển khoản bằng chữ bên cạnh.</p>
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
                <p class="shopee-vietqr__manual">Quét mã bằng ứng dụng ngân hàng hoặc nhập tay theo đúng thông tin bằng chữ. Nếu quét không được, mở ứng dụng ngân hàng và chép từng trường bên cạnh.</p>
            @else
                <div class="shopee-vietqr__error" role="alert">
                    Không thể tạo mã VietQR (mã ngân hàng <strong>{{ $withdrawal->bank_code }}</strong> hoặc số tài khoản không hợp lệ). Hãy chuyển khoản thủ công theo thông tin bằng chữ bên cạnh.
                </div>
            @endif
        </div>

        <div class="shopee-vietqr__details">
            <div class="shopee-vietqr__title">
                Thông tin chuyển khoản
            </div>

            <span class="shopee-vietqr__copy-status" role="status" aria-live="polite" x-text="copyStatus" x-show="copyStatus" x-cloak></span>

            <div class="shopee-vietqr__row">
                <span class="shopee-vietqr__label">Ngân hàng:</span>
                <span class="shopee-vietqr__value shopee-vietqr__value-group">
                    <strong>{{ $withdrawal->bankName() }}</strong>
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        outlined
                        icon="heroicon-o-clipboard-document"
                        x-on:click="copy('bank', $el.closest('.shopee-vietqr').dataset.bank, 'tên ngân hàng')"
                        aria-label="Sao chép tên ngân hàng"
                    >
                        <span x-text="copiedKey === 'bank' ? 'Đã chép' : 'Sao chép'"></span>
                    </x-filament::button>
                </span>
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
                        x-on:click="copy('account', $el.closest('.shopee-vietqr').dataset.account, 'số tài khoản')"
                        aria-label="Sao chép số tài khoản"
                    >
                        <span x-text="copiedKey === 'account' ? 'Đã chép' : 'Sao chép'"></span>
                    </x-filament::button>
                </span>
            </div>

            <div class="shopee-vietqr__row">
                <span class="shopee-vietqr__label">Chủ tài khoản:</span>
                <span class="shopee-vietqr__value shopee-vietqr__value-group">
                    <strong>{{ $withdrawal->bank_account_name }}</strong>
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        outlined
                        icon="heroicon-o-clipboard-document"
                        x-on:click="copy('holder', $el.closest('.shopee-vietqr').dataset.holder, 'tên chủ tài khoản')"
                        aria-label="Sao chép tên chủ tài khoản"
                    >
                        <span x-text="copiedKey === 'holder' ? 'Đã chép' : 'Sao chép'"></span>
                    </x-filament::button>
                </span>
            </div>

            <div class="shopee-vietqr__row shopee-vietqr__row--total">
                <span class="shopee-vietqr__label">Số tiền yêu cầu:</span>
                <span class="shopee-vietqr__value shopee-vietqr__value-group">
                    <strong>{{ $money($withdrawal->amount_vnd) }}</strong>
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        outlined
                        icon="heroicon-o-clipboard-document"
                        x-on:click="copy('requested_amount', $el.closest('.shopee-vietqr').dataset.requestedAmount, 'số tiền yêu cầu')"
                        aria-label="Sao chép số tiền yêu cầu"
                    >
                        <span x-text="copiedKey === 'requested_amount' ? 'Đã chép' : 'Sao chép'"></span>
                    </x-filament::button>
                </span>
            </div>

            <div class="shopee-vietqr__row">
                <span class="shopee-vietqr__label">Phí rút:</span>
                <span class="shopee-vietqr__value shopee-vietqr__value-group">
                    <strong>{{ $money($withdrawal->fee_vnd) }}</strong>
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        outlined
                        icon="heroicon-o-clipboard-document"
                        x-on:click="copy('fee', $el.closest('.shopee-vietqr').dataset.fee, 'phí rút')"
                        aria-label="Sao chép phí rút"
                    >
                        <span x-text="copiedKey === 'fee' ? 'Đã chép' : 'Sao chép'"></span>
                    </x-filament::button>
                </span>
            </div>

            <div class="shopee-vietqr__row shopee-vietqr__row--net">
                <span class="shopee-vietqr__label">Thực chuyển:</span>
                <span class="shopee-vietqr__value shopee-vietqr__value-group">
                    <strong class="shopee-vietqr__value--amount">{{ $money($withdrawal->net_amount_vnd) }}</strong>
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        outlined
                        icon="heroicon-o-clipboard-document"
                        x-on:click="copy('amount', $el.closest('.shopee-vietqr').dataset.netAmount, 'số tiền thực chuyển')"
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
                        x-on:click="copy('transfer', $el.closest('.shopee-vietqr').dataset.transfer, 'nội dung chuyển khoản')"
                        aria-label="Sao chép nội dung chuyển khoản"
                    >
                        <span x-text="copiedKey === 'transfer' ? 'Đã chép' : 'Sao chép'"></span>
                    </x-filament::button>
                </span>
            </div>
        </div>
    </div>
@endif
