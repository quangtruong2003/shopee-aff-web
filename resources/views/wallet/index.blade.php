@extends('layouts.app')

@section('title', 'Ví hoàn tiền | ' . ($appSetting->brand_name ?? config('app.name')))

@section('content')
    @php
        $available = (int) $user->available_balance;
        $pending = (int) $user->pending_balance;
        $minVnd = (int) $eligibility['min_amount_vnd'];
        $feeVnd = (int) $eligibility['fee_vnd'];
        $subMin = (int) $appSetting->subsequent_withdrawal_min_vnd;

        $quickAmounts = [];
        if ($eligibility['can_withdraw'] && $available >= $minVnd) {
            $quickAmounts[] = ['label' => 'Tối thiểu', 'value' => $minVnd];
            $half = (int) (floor(($available / 2) / 1000) * 1000);
            if ($half > $minVnd && $half < $available) {
                $quickAmounts[] = ['label' => '50%', 'value' => $half];
            }
            if ($available > $minVnd) {
                $quickAmounts[] = ['label' => 'Tất cả', 'value' => $available];
            }
        }
    @endphp

    <div class="account-screen sp-account-page">
        {{-- ShopeePay-style Wallet Header + Ultra-Clear Dual Balance Cards + Milestone --}}
        <section class="sp-wallet-card" aria-label="Số dư và hạn mức rút">
            <div class="sp-wallet-hero">
                <div class="sp-wallet-hero-top">
                    <div>
                        <h1 class="page-title">Ví hoàn tiền</h1>
                        <p class="sp-acct-subtitle">Quản lý số dư và yêu cầu rút tiền về ngân hàng.</p>
                    </div>
                    <a href="{{ route('orders.index') }}" class="sp-hero-pill">
                        Xem đơn hàng <x-ui-icon name="arrow" />
                    </a>
                </div>
            </div>

            <dl class="sp-wallet-balances">
                <div class="sp-bal-card sp-bal-card--available">
                    <div class="sp-bal-head">
                        <dt>
                            <span class="sp-bal-icon sp-bal-icon--available" aria-hidden="true"><x-ui-icon name="wallet" /></span>
                            <span>Số dư khả dụng</span>
                        </dt>
                        <span @class(['sp-bal-tag', 'sp-bal-tag--available' => $eligibility['can_withdraw'], 'sp-bal-tag--pending' => ! $eligibility['can_withdraw']])>{{ $available < 0 ? 'Cần bù trừ' : ($eligibility['can_withdraw'] ? 'Có thể yêu cầu rút' : 'Chưa đủ điều kiện rút') }}</span>
                    </div>
                    <dd class="num-tabular {{ $available < 0 ? 'is-negative' : '' }}">
                        {{ number_format($available, 0, ',', '.') }}đ
                    </dd>
                    @if ($available < 0)
                        <p class="sp-bal-note">Đang bù trừ phần hoa hồng bị Shopee thu hồi.</p>
                    @else
                        <p class="sp-bal-note">Có thể yêu cầu rút về ngân hàng khi đủ điều kiện.</p>
                    @endif
                </div>

                <div class="sp-bal-card sp-bal-card--pending">
                    <div class="sp-bal-head">
                        <dt>
                            <span class="sp-bal-icon sp-bal-icon--pending" aria-hidden="true"><x-ui-icon name="clock" /></span>
                            <span>Số dư chờ duyệt</span>
                        </dt>
                        <span class="sp-bal-tag sp-bal-tag--pending">Đang đối soát</span>
                    </div>
                    <dd class="num-tabular">{{ number_format($pending, 0, ',', '.') }}đ</dd>
                    <p class="sp-bal-note">Tự chuyển sang khả dụng sau khi Shopee đối soát hoàn tất.</p>
                </div>
            </dl>

            <div class="sp-wallet-milestone">
                <div class="sp-milestone-head">
                    <h2>{{ $eligibility['is_first_withdrawal'] ? 'Mốc rút tiền lần đầu' : 'Mốc rút tiền tiếp theo' }}: {{ number_format($minVnd, 0, ',', '.') }}đ</h2>
                    @if ($eligibility['can_withdraw'])
                        <span class="sp-milestone-badge sp-milestone-badge--ready"><x-ui-icon name="check" /> Đủ điều kiện rút</span>
                    @else
                        <span class="sp-milestone-badge num-tabular">{{ $eligibility['progress_percent'] }}%</span>
                    @endif
                </div>
                <progress max="100" value="{{ $eligibility['progress_percent'] }}" class="sp-progress" aria-label="Tiến độ chạm mốc rút tiền tối thiểu"></progress>
                <div class="wallet-threshold-meta">
                    @if ($eligibility['shortfall_vnd'] > 0)
                        <span>Cần thêm <strong>{{ number_format($eligibility['shortfall_vnd'], 0, ',', '.') }}đ</strong></span>
                    @else
                        <span>Phí rút: <strong>{{ $feeVnd > 0 ? number_format($feeVnd, 0, ',', '.').'đ' : 'Miễn phí (0đ)' }}</strong></span>
                    @endif
                    @if ($eligibility['is_first_withdrawal'])
                        <span>Các lần sau từ {{ number_format($subMin, 0, ',', '.') }}đ khi đã rút thành công.</span>
                    @else
                        <span>Đã rút thành công {{ $eligibility['paid_withdrawals_count'] }} lần.</span>
                    @endif
                </div>
            </div>
        </section>

        {{-- 2-Column Workspace: VietQR Withdrawal Form + Activity Ledger --}}
        <div class="wallet-workspace">
            <section class="sp-card-panel account-section" aria-labelledby="withdraw-heading">
                <header class="sp-card-panel-head">
                    <div>
                        <h2 id="withdraw-heading" class="section-title"><x-ui-icon name="bank" /> Rút tiền qua VietQR</h2>
                        <p class="sp-panel-desc">Số tiền được tạm giữ khi gửi lệnh và hoàn lại nếu lệnh bị từ chối.</p>
                    </div>
                    <span class="sp-vietqr-tag">VietQR 24/7</span>
                </header>

                @if ($eligibility['is_locked'])
                    <div class="account-notice" data-tone="danger" role="status">
                        <x-ui-icon name="lock" /> <span>Tài khoản đang tạm khóa rút tiền. Vui lòng liên hệ hỗ trợ.</span>
                    </div>
                @elseif ($eligibility['has_pending_withdrawal'])
                    <div class="account-notice" data-tone="warning" role="status">
                        <x-ui-icon name="clock" /> <span>Bạn có một lệnh rút chờ duyệt. Hãy đợi lệnh đó được xử lý.</span>
                    </div>
                @endif

                <form id="withdrawForm" method="POST" action="{{ route('wallet.withdraw') }}"
                    data-min-vnd="{{ $minVnd }}" data-available-vnd="{{ max(0, $available) }}" data-fee-vnd="{{ $feeVnd }}"
                    class="commerce-form">
                    @csrf
                    <div class="form-field">
                        <div class="amount-label">
                            <label for="withdrawAmount">Số tiền rút (VNĐ)</label>
                            @if ($available >= $minVnd)
                                <button type="button" data-fill-max class="sp-inline-pill-btn">Rút tối đa</button>
                            @endif
                        </div>
                        <input id="withdrawAmount" name="amount_vnd" type="number" inputmode="numeric"
                            min="{{ $minVnd }}" max="{{ max($minVnd, $available) }}" step="1000"
                            value="{{ old('amount_vnd', $available >= $minVnd ? $available : '') }}"
                            placeholder="Tối thiểu {{ number_format($minVnd, 0, ',', '.') }}"
                            aria-invalid="{{ $errors->has('amount_vnd') ? 'true' : 'false' }}"
                            aria-describedby="withdrawAmountPreview @error('amount_vnd') withdraw_amount_error @enderror"
                            class="field-input num-tabular sp-amount-input" @disabled(! $eligibility['can_withdraw']) required />
                        @if ($quickAmounts !== [])
                            <div class="sp-quick-amounts" aria-label="Chọn nhanh số tiền rút">
                                @foreach ($quickAmounts as $preset)
                                    <button type="button" class="sp-quick-chip num-tabular" data-fill-amount="{{ $preset['value'] }}">
                                        {{ $preset['label'] }} · {{ number_format($preset['value'], 0, ',', '.') }}đ
                                    </button>
                                @endforeach
                            </div>
                        @endif
                        <p id="withdrawAmountPreview" class="field-hint num-tabular">
                            Tối thiểu {{ number_format($minVnd, 0, ',', '.') }}đ · Phí rút {{ number_format($feeVnd, 0, ',', '.') }}đ
                        </p>
                        @error('amount_vnd')
                            <p id="withdraw_amount_error" class="account-form-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <x-bank-selector :banks="$banks" name="bank_code" id="wallet_bank_code" label="Ngân hàng thụ hưởng"
                        :selected="old('bank_code', $user->bank_code)" :error="$errors->first('bank_code')"
                        :required="true" :disabled="! $eligibility['can_withdraw']" />

                    <div class="form-field">
                        <label for="wallet_bank_account_number">Số tài khoản</label>
                        <input id="wallet_bank_account_number" name="bank_account_number" type="text" inputmode="text" autocomplete="off"
                            value="{{ old('bank_account_number', $user->bank_account_number) }}"
                            aria-invalid="{{ $errors->has('bank_account_number') ? 'true' : 'false' }}"
                            @error('bank_account_number') aria-describedby="wallet_bank_account_number_error" @enderror
                            class="field-input num-tabular" @disabled(! $eligibility['can_withdraw']) required />
                        @error('bank_account_number')
                            <p id="wallet_bank_account_number_error" class="account-form-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="form-field">
                        <label for="wallet_bank_account_name">Tên chủ tài khoản</label>
                        <input id="wallet_bank_account_name" name="bank_account_name" type="text" data-ascii-uppercase autocomplete="off"
                            value="{{ old('bank_account_name', $user->bank_account_name) }}" placeholder="NGUYEN VAN AN"
                            aria-invalid="{{ $errors->has('bank_account_name') ? 'true' : 'false' }}"
                            @error('bank_account_name') aria-describedby="wallet_bank_account_name_error" @enderror
                            class="field-input" @disabled(! $eligibility['can_withdraw']) required />
                        @error('bank_account_name')
                            <p id="wallet_bank_account_name_error" class="account-form-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <label class="check-field">
                        <input type="hidden" name="save_bank_info" value="0" />
                        <input type="checkbox" name="save_bank_info" value="1"
                            @checked(old('save_bank_info', '1') === '1') @disabled(! $eligibility['can_withdraw']) />
                        <span>Lưu ngân hàng cho lần rút sau</span>
                    </label>

                    <button type="submit" id="openWithdrawConfirmBtn" class="btn btn-primary w-full"
                        @disabled(! $eligibility['can_withdraw'])>Kiểm tra lệnh rút <x-ui-icon name="arrow" /></button>
                </form>
            </section>

            <section class="sp-card-panel account-section wallet-history" data-ajax-container="wallet" data-sync-url="true" aria-labelledby="wallet-history-heading">
                <header class="sp-card-panel-head">
                    <h2 id="wallet-history-heading" class="section-title"><x-ui-icon name="clock" /> Hoạt động ví</h2>
                </header>
                <nav data-ajax-tabs class="stone-tabs sp-shopee-tabs sp-shopee-tabs--compact" aria-label="Lọc hoạt động ví">
                    @foreach (['ledger' => 'Giao dịch', 'withdrawals' => 'Lịch sử rút tiền'] as $tab => $label)
                        <a href="{{ route('wallet.index', ['tab' => $tab]) }}"
                            data-ajax-link data-ajax-target="wallet" data-active="{{ $activeTab === $tab ? 'true' : 'false' }}"
                            @if ($activeTab === $tab) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                </nav>
                <div data-ajax-stage>
                    <div data-ajax-content>@include('wallet._history')</div>
                    <x-shimmer-rows variant="ledger" :rows="4" data-ajax-skeleton data-skeleton-variant="ledger" hidden />
                    <x-shimmer-rows variant="withdrawals" :rows="3" data-ajax-skeleton data-skeleton-variant="withdrawals" hidden />
                </div>
            </section>
        </div>
    </div>

    <dialog id="withdrawConfirmModal" class="account-withdraw-dialog" aria-modal="true"
        aria-labelledby="withdrawModalTitle" aria-describedby="withdrawModalDescription">
        <div class="account-withdraw-dialog-backdrop" data-modal-close aria-hidden="true"></div>
        <div class="account-withdraw-dialog-panel" data-slot="dialog-content">
            <div class="sp-modal-ribbon">
                <span class="sp-modal-eyebrow">XÁC NHẬN CHUYỂN KHOẢN VIETQR</span>
                <button type="button" data-modal-close aria-label="Đóng hộp thoại xác nhận" class="sp-modal-close"><x-ui-icon name="close" /></button>
            </div>
            <div class="sp-modal-body">
                <h2 id="withdrawModalTitle" class="section-title">Xác nhận lệnh rút</h2>
                <p id="withdrawModalDescription" class="page-description">Kiểm tra thông tin nhận tiền trước khi gửi lệnh.</p>
                <dl class="modal-summary">
                    <div><dt>Ngân hàng</dt><dd id="modalBankName"></dd></div>
                    <div><dt>Số tài khoản</dt><dd id="modalAccountNumber" class="num-tabular"></dd></div>
                    <div><dt>Chủ tài khoản</dt><dd id="modalAccountName"></dd></div>
                    <div><dt>Số tiền rút</dt><dd id="modalAmount" class="num-tabular"></dd></div>
                    <div><dt>Phí</dt><dd id="modalFee" class="num-tabular"></dd></div>
                    <div class="modal-summary-total"><dt>Thực nhận</dt><dd id="modalNetAmount" class="num-tabular text-success"></dd></div>
                </dl>
                <div class="modal-actions">
                    <button type="button" data-modal-close class="btn btn-secondary">Chỉnh lại</button>
                    <button type="button" id="confirmWithdrawSubmitBtn" class="btn btn-primary">Gửi lệnh rút</button>
                </div>
            </div>
        </div>
    </dialog>
@endsection
