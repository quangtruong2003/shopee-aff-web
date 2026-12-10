@extends('layouts.app')

@section('title', 'Ví hoàn tiền & Rút tiền — ' . ($appSetting->brand_name ?? config('app.name')))

@section('content')
    @php
        $available = (int) $user->available_balance;
        $pending = (int) $user->pending_balance;
        $minVnd = (int) $eligibility['min_amount_vnd'];
        $feeVnd = (int) $eligibility['fee_vnd'];
        $firstMin = (int) $appSetting->first_withdrawal_min_vnd;
        $subMin = (int) $appSetting->subsequent_withdrawal_min_vnd;
    @endphp

    <div class="account-screen account-screen--wallet space-y-6">
        {{-- Header --}}
        <div class="account-page-header flex flex-col sm:flex-row sm:items-end justify-between gap-2">
            <div>
                <h1 class="account-page-title text-2xl font-bold tracking-tight text-slate-900">Ví hoàn tiền</h1>
                <p class="account-page-intro mt-1 text-sm text-slate-600">
                    Theo dõi số dư và rút tiền về ngân hàng.
                </p>
            </div>
            <a href="{{ route('orders.index') }}" class="text-sm font-semibold text-[#EE4D2D] hover:text-[#D73D1F]">
                Xem chi tiết đơn hàng &rarr;
            </a>
        </div>

        {{-- 2 Balance Cards --}}
        <section class="account-wallet-balances grid grid-cols-1 sm:grid-cols-2 gap-4">
            {{-- Available Balance --}}
            <div class="account-balance account-balance--available fintech-card p-5 sm:p-6 space-y-2">
                <div class="account-balance-header flex items-center justify-between gap-2">
                    <span class="text-xs font-bold uppercase tracking-wider {{ $available < 0 ? 'text-[#991B1B]' : 'text-[#065F46]' }}">
                        Số dư khả dụng
                    </span>
                    <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-semibold {{ $available < 0 ? 'bg-[#FEF2F2] text-[#991B1B]' : 'bg-[#ECFDF5] text-[#065F46]' }}">
                        {{ $available < 0 ? 'Đang bù trừ truy thu' : 'Có thể rút về ngân hàng' }}
                    </span>
                </div>
                <p class="text-3xl sm:text-4xl font-bold tracking-tight num-tabular {{ $available < 0 ? 'text-[#DC2626]' : 'text-[#059669]' }}">
                    {{ number_format($available, 0, ',', '.') }}đ
                </p>
                <p class="text-xs text-slate-500 @if($available >= 0) account-balance-note @endif">
                    @if ($available < 0)
                        Số dư đang âm do đơn hàng trước đó bị Shopee truy thu (clawback). Tiền hoàn mới mở khóa sẽ tự động bù trừ.
                    @else
                        Tiền đã được chốt kỳ đối soát thành công và sẵn sàng chuyển khoản.
                    @endif
                </p>
            </div>

            {{-- Pending Balance --}}
            <div class="account-balance account-balance--pending fintech-card p-5 sm:p-6 space-y-2">
                <div class="account-balance-header flex items-center justify-between gap-2">
                    <span class="text-xs font-bold uppercase tracking-wider text-[#92400E]">
                        Số dư chờ duyệt
                    </span>
                    <span class="inline-flex items-center rounded-full bg-[#FFFBEB] px-2.5 py-0.5 text-[11px] font-semibold text-[#92400E]">
                        Đang đối soát Shopee
                    </span>
                </div>
                <p class="text-3xl sm:text-4xl font-bold tracking-tight text-slate-900 num-tabular">
                    {{ number_format($pending, 0, ',', '.') }}đ
                </p>
                <p class="account-balance-note text-xs text-slate-500">
                    Sẽ tự động chuyển sang ví Khả dụng khi đơn Shopee hoàn tất và được Admin chốt kỳ đối soát.
                </p>
            </div>
        </section>

        {{-- Visual Withdrawal Unlock Progress Bar (2-tier 50k first / 10k subsequent) --}}
        <section class="account-progress fintech-card p-4 sm:p-5 space-y-3.5">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="space-y-0.5">
                    <h2 class="text-sm sm:text-base font-bold text-slate-900">
                        @if ($eligibility['is_first_withdrawal'])
                            Mốc rút tiền lần đầu: {{ number_format($firstMin, 0, ',', '.') }}đ
                        @else
                            Mốc rút tiền ưu đãi (từ lần thứ 2): {{ number_format($subMin, 0, ',', '.') }}đ
                        @endif
                    </h2>
                    <p class="text-xs text-slate-600">
                        @if ($eligibility['is_first_withdrawal'])
                            Sau khi hoàn thành lần rút đầu tiên thành công, các lần sau bạn chỉ cần từ <strong>{{ number_format($subMin, 0, ',', '.') }}đ</strong> là rút được ngay.
                        @else
                            Bạn đã rút thành công {{ $eligibility['paid_withdrawals_count'] }} lần — đã mở khóa hạn mức rút thấp chỉ từ <strong>{{ number_format($subMin, 0, ',', '.') }}đ</strong>!
                        @endif
                    </p>
                </div>

                @if ($eligibility['shortfall_vnd'] === 0 && ! $eligibility['is_locked'] && ! $eligibility['has_pending_withdrawal'])
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-[#ECFDF5] border border-[#A7F3D0] px-3 py-1 text-xs font-bold text-[#065F46]">
                        <span class="w-1.5 h-1.5 rounded-full bg-[#059669]" aria-hidden="true"></span>
                        Đã đủ điều kiện rút
                    </span>
                @else
                    <span class="text-xs font-bold text-slate-800 num-tabular">
                        {{ $eligibility['progress_percent'] }}%
                    </span>
                @endif
            </div>

            <div class="h-3 w-full rounded-full bg-slate-100 overflow-hidden border border-slate-200/70">
                <div
                    class="h-full rounded-full transition-all duration-300 {{ $eligibility['progress_percent'] >= 100 ? 'bg-[#059669]' : 'bg-[#EE4D2D]' }}"
                    style="width: {{ $eligibility['progress_percent'] }}%"
                    role="progressbar"
                    aria-valuenow="{{ $eligibility['progress_percent'] }}"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    aria-label="Tiến độ chạm mốc rút tiền tối thiểu"
                ></div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                <span class="num-tabular">
                    Khả dụng: <strong class="text-slate-900">{{ number_format(max(0, $available), 0, ',', '.') }}đ</strong> / {{ number_format($minVnd, 0, ',', '.') }}đ
                </span>
                @if ($eligibility['shortfall_vnd'] > 0)
                    <span class="font-semibold text-[#D73D1F] num-tabular">
                        Cần thêm {{ number_format($eligibility['shortfall_vnd'], 0, ',', '.') }}đ để mở khóa rút tiền
                    </span>
                @else
                    <span class="font-semibold text-[#059669]">
                        Phí rút hiện tại: {{ $feeVnd > 0 ? number_format($feeVnd, 0, ',', '.') . 'đ' : 'Miễn phí (0đ)' }}
                    </span>
                @endif
            </div>
        </section>

        {{-- Withdrawal Form + Ledger Grid --}}
        <section class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
            {{-- Left: VietQR Withdrawal Form --}}
            <div class="account-withdraw-panel lg:col-span-5 fintech-card p-4 sm:p-5 space-y-4">
                <div>
                    <h2 class="text-base font-bold text-slate-900">Tạo lệnh rút tiền VietQR</h2>
                    <p class="text-xs text-slate-500 mt-0.5">
                        Tiền sẽ được trừ tạm giữ ngay lập tức và hoàn lại nếu lệnh bị từ chối.
                    </p>
                </div>

                @if ($eligibility['is_locked'])
                    <div class="account-notice account-notice--danger rounded-xl border border-[#FECACA] bg-[#FEF2F2] p-3.5 text-xs text-[#991B1B] leading-relaxed" role="status">
                        <strong>Tài khoản đang tạm khóa rút tiền.</strong> Vui lòng liên hệ CSKH để được kiểm tra và hỗ trợ mở lại.
                    </div>
                @elseif ($eligibility['has_pending_withdrawal'])
                    <div class="account-notice account-notice--warning rounded-xl border border-[#FDE68A] bg-[#FFFBEB] p-3.5 text-xs text-[#92400E] leading-relaxed" role="status">
                        <strong>Bạn đang có 1 lệnh rút chờ duyệt.</strong> Hệ thống chỉ cho phép 1 lệnh rút chờ xử lý tại một thời điểm để bảo vệ số dư của bạn.
                    </div>
                @endif

                <form
                    id="withdrawForm"
                    method="POST"
                    action="{{ route('wallet.withdraw') }}"
                    data-min-vnd="{{ $minVnd }}"
                    data-available-vnd="{{ max(0, $available) }}"
                    data-fee-vnd="{{ $feeVnd }}"
                    class="account-withdraw-form space-y-4"
                >
                    @csrf

                    {{-- Amount --}}
                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between gap-2">
                            <label for="withdrawAmount" class="text-sm font-semibold text-slate-800">
                                Số tiền muốn rút (VNĐ) <span class="text-[#EE4D2D]">*</span>
                            </label>
                            @if ($available >= $minVnd)
                                <button
                                    type="button"
                                    data-fill-max
                                    class="inline-flex items-center justify-center min-h-11 px-2 text-xs font-semibold text-[#059669] hover:text-[#047857]"
                                >
                                    Rút tối đa ({{ number_format($available, 0, ',', '.') }}đ)
                                </button>
                            @endif
                        </div>

                        <input
                            id="withdrawAmount"
                            name="amount_vnd"
                            type="number"
                            inputmode="numeric"
                            min="{{ $minVnd }}"
                            max="{{ max($minVnd, $available) }}"
                            step="1000"
                            value="{{ old('amount_vnd', $available >= $minVnd ? $available : '') }}"
                            placeholder="Tối thiểu {{ number_format($minVnd, 0, ',', '.') }}"
                            aria-invalid="{{ $errors->has('amount_vnd') ? 'true' : 'false' }}"
                            @if ($errors->has('amount_vnd')) aria-describedby="withdraw_amount_error" @endif
                            class="field-input num-tabular font-semibold"
                            @disabled(! $eligibility['can_withdraw'])
                            required
                        />
                        <p id="withdrawAmountPreview" class="text-xs text-slate-500 num-tabular">
                            Tối thiểu {{ number_format($minVnd, 0, ',', '.') }}đ · Phí rút {{ number_format($feeVnd, 0, ',', '.') }}đ
                        </p>
                        @error('amount_vnd')
                            <p id="withdraw_amount_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    {{-- Searchable VietQR Bank Selector --}}
                    <x-bank-selector
                        :banks="$banks"
                        name="bank_code"
                        id="wallet_bank_code"
                        label="Ngân hàng thụ hưởng"
                        :selected="old('bank_code', $user->bank_code)"
                        :error="$errors->first('bank_code')"
                        :required="true"
                        :disabled="! $eligibility['can_withdraw']"
                    />

                    {{-- Account Number --}}
                    <div class="space-y-1.5">
                        <label for="wallet_bank_account_number" class="block text-sm font-semibold text-slate-800">
                            Số tài khoản <span class="text-[#EE4D2D]">*</span>
                        </label>
                        <input
                            id="wallet_bank_account_number"
                            name="bank_account_number"
                            type="text"
                            inputmode="text"
                            autocomplete="off"
                            value="{{ old('bank_account_number', $user->bank_account_number) }}"
                            placeholder="Nhập chính xác số tài khoản ngân hàng"
                            aria-invalid="{{ $errors->has('bank_account_number') ? 'true' : 'false' }}"
                            @if ($errors->has('bank_account_number')) aria-describedby="wallet_bank_account_number_error" @endif
                            class="field-input font-mono"
                            @disabled(! $eligibility['can_withdraw'])
                            required
                        />
                        @error('bank_account_number')
                            <p id="wallet_bank_account_number_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    {{-- Account Holder Name (Auto ASCII UPPERCASE) --}}
                    <div class="space-y-1.5">
                        <label for="wallet_bank_account_name" class="block text-sm font-semibold text-slate-800">
                            Tên chủ tài khoản (IN HOA không dấu) <span class="text-[#EE4D2D]">*</span>
                        </label>
                        <input
                            id="wallet_bank_account_name"
                            name="bank_account_name"
                            type="text"
                            data-ascii-uppercase
                            autocomplete="off"
                            value="{{ old('bank_account_name', $user->bank_account_name) }}"
                            placeholder="VD: NGUYEN VAN AN"
                            aria-invalid="{{ $errors->has('bank_account_name') ? 'true' : 'false' }}"
                            @if ($errors->has('bank_account_name')) aria-describedby="wallet_bank_account_name_error" @endif
                            class="field-input uppercase tracking-wide font-semibold"
                            @disabled(! $eligibility['can_withdraw'])
                            required
                        />
                        @error('bank_account_name')
                            <p id="wallet_bank_account_name_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <label class="flex items-center gap-2.5 text-xs text-slate-600 cursor-pointer select-none">
                        <input type="hidden" name="save_bank_info" value="0" />
                        <input
                            type="checkbox"
                            name="save_bank_info"
                            value="1"
                            @checked(old('save_bank_info', '1') === '1')
                            @disabled(! $eligibility['can_withdraw'])
                            class="w-4 h-4 rounded border-slate-300 text-[#EE4D2D] focus:ring-[#EE4D2D]"
                        />
                        <span>Lưu thông tin ngân hàng này làm mặc định cho các lần rút sau</span>
                    </label>

                    <button
                        type="submit"
                        id="openWithdrawConfirmBtn"
                        class="btn btn-cashback w-full"
                        @disabled(! $eligibility['can_withdraw'])
                    >
                        Kiểm tra &amp; Tạo lệnh rút tiền
                    </button>
                </form>
            </div>

            {{-- Right: AJAX Shimmer Ledger & Withdrawals History --}}
            <div class="account-history-panel lg:col-span-7 fintech-card p-4 sm:p-5 space-y-4" data-ajax-container="wallet" data-sync-url="true">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <h2 class="text-base font-bold text-slate-900">Biến động ví &amp; Lịch sử rút</h2>

                    <div data-ajax-tabs class="inline-flex rounded-xl bg-slate-100 p-1 gap-1 self-start sm:self-auto" role="tablist">
                        <a
                            href="{{ route('wallet.index', ['tab' => 'ledger']) }}"
                            data-ajax-link
                            data-ajax-target="wallet"
                            data-active="{{ $activeTab === 'ledger' ? 'true' : 'false' }}"
                            class="px-3.5 py-2 min-h-[38px] inline-flex items-center rounded-lg text-xs font-semibold transition-colors
                                data-[active=true]:bg-white data-[active=true]:text-slate-900 data-[active=true]:shadow-xs
                                data-[active=false]:text-slate-600 hover:text-slate-900"
                        >
                            Sổ cái giao dịch
                        </a>
                        <a
                            href="{{ route('wallet.index', ['tab' => 'withdrawals']) }}"
                            data-ajax-link
                            data-ajax-target="wallet"
                            data-active="{{ $activeTab === 'withdrawals' ? 'true' : 'false' }}"
                            class="px-3.5 py-2 min-h-[38px] inline-flex items-center rounded-lg text-xs font-semibold transition-colors
                                data-[active=true]:bg-white data-[active=true]:text-slate-900 data-[active=true]:shadow-xs
                                data-[active=false]:text-slate-600 hover:text-slate-900"
                        >
                            Lịch sử rút tiền
                        </a>
                    </div>
                </div>

                <div data-ajax-stage>
                    <div class="account-ajax-content" data-ajax-content>
                        @include('wallet._history')
                    </div>
                    <x-shimmer-rows variant="ledger" :rows="3" data-ajax-skeleton hidden />
                </div>
            </div>
        </section>
    </div>

    {{-- Withdrawal Confirmation Summary Modal --}}
    <dialog
        id="withdrawConfirmModal"
        class="account-withdraw-dialog"
        aria-modal="true"
        aria-labelledby="withdrawModalTitle"
        aria-describedby="withdrawModalDescription"
    >
        <div class="account-withdraw-dialog-backdrop" data-modal-close aria-hidden="true"></div>

        <div class="account-withdraw-dialog-panel relative w-full max-w-md rounded-2xl bg-white border border-slate-200 shadow-2xl p-5 sm:p-6 space-y-5 z-10">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <span class="inline-flex items-center rounded-full bg-[#ECFDF5] px-2.5 py-0.5 text-[11px] font-bold text-[#065F46]">
                        Xác nhận thông tin VietQR
                    </span>
                    <h3 id="withdrawModalTitle" class="mt-1.5 text-lg font-bold text-slate-900">
                        Kiểm tra kỹ trước khi gửi lệnh rút
                    </h3>
                </div>
                <button
                    type="button"
                    data-modal-close
                    aria-label="Đóng hộp thoại xác nhận"
                    class="account-dialog-close min-h-11 min-w-11 inline-flex items-center justify-center rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100"
                >
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>

            <dl class="rounded-xl border border-slate-200 bg-slate-50/80 p-4 space-y-2.5 text-sm">
                <div class="flex items-center justify-between gap-3">
                    <dt class="text-slate-500">Ngân hàng</dt>
                    <dd id="modalBankName" class="font-semibold text-slate-900 text-right"></dd>
                </div>
                <div class="flex items-center justify-between gap-3">
                    <dt class="text-slate-500">Số tài khoản</dt>
                    <dd id="modalAccountNumber" class="font-mono font-bold text-slate-900 text-right"></dd>
                </div>
                <div class="flex items-center justify-between gap-3">
                    <dt class="text-slate-500">Chủ tài khoản</dt>
                    <dd id="modalAccountName" class="font-semibold text-slate-900 text-right"></dd>
                </div>
                <div class="border-t border-slate-200 pt-2.5 flex items-center justify-between gap-3">
                    <dt class="text-slate-500">Số tiền rút</dt>
                    <dd id="modalAmount" class="font-semibold text-slate-900 num-tabular"></dd>
                </div>
                <div class="flex items-center justify-between gap-3">
                    <dt class="text-slate-500">Phí rút</dt>
                    <dd id="modalFee" class="font-medium text-slate-600 num-tabular"></dd>
                </div>
                <div class="flex items-center justify-between gap-3">
                    <dt class="font-semibold text-slate-900">Thực nhận</dt>
                    <dd id="modalNetAmount" class="text-lg font-bold text-[#059669] num-tabular"></dd>
                </div>
            </dl>

            <p id="withdrawModalDescription" class="text-xs text-slate-600 leading-relaxed">
                Admin sẽ quét mã VietQR theo đúng thông tin trên. Hãy chắc chắn số tài khoản và tên chủ tài khoản trùng khớp hoàn toàn.
            </p>

            <div class="grid grid-cols-2 gap-2.5">
                <button type="button" data-modal-close class="btn btn-secondary w-full">
                    Chỉnh lại
                </button>
                <button type="button" id="confirmWithdrawSubmitBtn" class="btn btn-cashback w-full">
                    Xác nhận rút tiền
                </button>
            </div>
        </div>
    </dialog>
@endsection
