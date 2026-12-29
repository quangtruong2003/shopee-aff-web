@extends('layouts.app')
@section('title', 'Rút tiền | ' . ($appSetting->brand_name ?: config('seo.site_name', 'Mua Sắm Hoàn Tiền')))
@section('content')
@php
    $available = max(0, $eligibility['available_balance']);
    $minimum = $eligibility['min_amount_vnd'];
    $fee = $eligibility['fee_vnd'];
    $money = static fn (int $amount) => number_format($amount, 0, ',', '.').'đ';
    $bankLogo = $user->hasBankInfo() ? \App\Support\VietnamBanks::logoUrl($user->bank_code) : null;
    $bankColor = $user->hasBankInfo() ? \App\Support\VietnamBanks::brandColor($user->bank_code) : null;
    $bankUrl = route('profile.edit', ['section' => 'bank']);
    $connectionsUrl = route('profile.edit', ['section' => 'connections']);
    $supportUrl = trim((string) ($appSetting->support_url ?? ''));
    $canWithdraw = $eligibility['can_withdraw'] && $user->hasBankInfo() && !$user->bankInCooldown() && $methods !== [];
    $balanceReady = $eligibility['available_balance'] >= $minimum && ($eligibility['available_balance'] - $fee) > 0;
    $bankReady = $user->hasBankInfo() && !$user->bankInCooldown();
    $verifyReady = !$eligibility['needs_verification'] && $methods !== [];
    $quickAmounts = [];
    foreach (['Tối thiểu' => $minimum, '50%' => intdiv($available, 2), 'Tất cả' => $available] as $label => $value) {
        if ($value >= $minimum && ! in_array($value, $quickAmounts, true)) {
            $quickAmounts[$label] = $value;
        }
    }
@endphp
<div class="account-screen sp-account-page withdrawal-page" data-withdrawal data-user-id="{{ $user->id }}" data-preview-url="{{ route('wallet.preview') }}" data-otp-url="{{ route('wallet.withdraw.otp') }}" data-submit-url="{{ route('wallet.withdraw') }}" data-status-url="{{ route('wallet.status') }}" data-google-status-url="{{ route('wallet.withdraw.google.status', ['key' => 'KEY']) }}">
    <header class="withdrawal-heading">
        <div class="withdrawal-heading-main">
            <a class="text-link" href="{{ route('wallet.index') }}">← Về ví tiền</a>
            <h1 class="page-title">Rút tiền</h1>
            <p class="page-description">Chuyển số dư khả dụng về tài khoản ngân hàng đã lưu.</p>
        </div>
        <img src="{{ \App\Support\PublicAsset::url('brand/wallet.webp') }}"
            srcset="{{ \App\Support\PublicAsset::url('brand/wallet-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/wallet.webp') }} 540w"
            sizes="112px" width="540" height="270" alt="" decoding="async" fetchpriority="high" class="withdrawal-heading-art">
    </header>
    <div data-wallet-recovery hidden class="account-notice" data-tone="warning">
        <p data-wallet-recovery-text role="status">Kiểm tra kết quả lệnh rút đang gửi trước khi tạo lệnh mới.</p>
        <button type="button" class="btn btn-secondary" data-wallet-check>Kiểm tra trạng thái</button>
    </div>
    <div class="withdrawal-grid">
        <div class="withdrawal-card">
            @if(!$canWithdraw)
                <h2>Điều kiện rút tiền</h2>
                <p class="field-hint">Hoàn tất các điều kiện bên dưới để gửi yêu cầu rút tiền về ngân hàng.</p>
                <ul class="withdrawal-checklist">
                    @if($eligibility['is_locked'])
                        <li data-ready="blocked">
                            <span class="withdrawal-check-icon"><x-ui-icon name="alert" /></span>
                            <div class="withdrawal-check-body">
                                <strong>Trạng thái tài khoản</strong>
                                <p class="field-hint">Tài khoản đang tạm khóa chức năng rút tiền.</p>
                                @if($supportUrl !== '')
                                    <a class="btn btn-secondary" href="{{ $supportUrl }}" target="_blank" rel="noopener noreferrer">Liên hệ hỗ trợ <x-ui-icon name="external" /></a>
                                @else
                                    <a class="btn btn-secondary" href="{{ route('seo.contact') }}">Liên hệ hỗ trợ <x-ui-icon name="arrow" /></a>
                                @endif
                            </div>
                        </li>
                    @endif
                    @if($eligibility['has_pending_withdrawal'])
                        <li data-ready="pending">
                            <span class="withdrawal-check-icon"><x-ui-icon name="clock" /></span>
                            <div class="withdrawal-check-body">
                                <strong>Lệnh rút đang chờ xử lý</strong>
                                <p class="field-hint">Bạn đang có lệnh rút chờ duyệt. Vui lòng đợi xử lý xong trước khi tạo lệnh mới.</p>
                                <a class="btn btn-secondary" href="{{ route('wallet.index', ['tab' => 'withdrawals']) }}">Xem lệnh rút</a>
                            </div>
                        </li>
                    @endif
                    <li data-ready="{{ $balanceReady ? 'true' : 'pending' }}">
                        <span class="withdrawal-check-icon"><x-ui-icon :name="$balanceReady ? 'check' : 'wallet'" /></span>
                        <div class="withdrawal-check-body">
                            <strong>Số dư khả dụng từ {{ $money($minimum) }}</strong>
                            @if($balanceReady)
                                <p class="field-hint">Đủ điều kiện ({{ $money($eligibility['available_balance']) }}).</p>
                            @elseif($eligibility['available_balance'] < 0)
                                <p class="field-hint">Số dư đang âm ({{ $money($eligibility['available_balance']) }}) do bù trừ hoàn tiền.</p>
                                <a class="btn btn-secondary" href="{{ route('wallet.index', ['type' => 'clawback_deduct']) }}">Xem giao dịch thu hồi</a>
                            @else
                                <p class="field-hint">Số dư khả dụng cần đạt {{ $money($minimum) }} (còn thiếu {{ $money($eligibility['shortfall_vnd']) }}).</p>
                                <div class="inline-actions">
                                    <a class="btn btn-primary" href="{{ route('converter.index') }}">Tạo link hoàn tiền</a>
                                    <a class="btn btn-secondary" href="{{ route('orders.index') }}">Xem đơn hàng</a>
                                </div>
                            @endif
                        </div>
                    </li>
                    <li data-ready="{{ $bankReady ? 'true' : 'pending' }}">
                        <span class="withdrawal-check-icon"><x-ui-icon :name="$bankReady ? 'check' : 'bank'" /></span>
                        <div class="withdrawal-check-body">
                            <strong>Tài khoản ngân hàng nhận tiền</strong>
                            @if($bankReady)
                                <p class="field-hint">{{ \App\Support\VietnamBanks::labelFor($user->bank_code) }} · {{ \App\Services\WalletHistoryService::mask($user->bank_account_number) }}</p>
                            @elseif(!$user->hasBankInfo())
                                <p class="field-hint">Thêm tài khoản ngân hàng nhận tiền để tiếp tục.</p>
                                <a class="btn btn-secondary" href="{{ $bankUrl }}">Thêm tài khoản ngân hàng</a>
                            @else
                                <p class="field-hint">Tài khoản nhận tiền mới sẽ khả dụng từ <strong>{{ $user->bankCooldownEndsAt() }}</strong>.</p>
                                <a class="btn btn-secondary" href="{{ $bankUrl }}">Xem tài khoản nhận tiền</a>
                            @endif
                        </div>
                    </li>
                    <li data-ready="{{ $verifyReady ? 'true' : 'pending' }}">
                        <span class="withdrawal-check-icon"><x-ui-icon :name="$verifyReady ? 'check' : 'shield'" /></span>
                        <div class="withdrawal-check-body">
                            <strong>Phương thức xác minh (Google hoặc Telegram)</strong>
                            @if($verifyReady)
                                <p class="field-hint">Đã sẵn sàng xác minh khi gửi lệnh rút.</p>
                            @elseif($eligibility['needs_verification'])
                                <p class="field-hint">Liên kết Google hoặc Telegram để xác minh lệnh rút.</p>
                                <a class="btn btn-secondary" href="{{ $connectionsUrl }}">Liên kết tài khoản</a>
                            @else
                                <p class="field-hint">Thêm một phương thức xác minh danh tính để tiếp tục.</p>
                                <a class="btn btn-secondary" href="{{ $connectionsUrl }}">Quản lý phương thức xác minh</a>
                            @endif
                        </div>
                    </li>
                </ul>
            @else
                <form id="withdrawForm" method="POST" action="{{ route('wallet.preview') }}" class="commerce-form withdrawal-step" data-min-vnd="{{ $minimum }}" data-available-vnd="{{ $available }}" data-fee-vnd="{{ $fee }}">
                    @csrf
                    <h2>Thông tin rút tiền</h2>
                    <div class="form-field">
                        <label for="withdrawAmount">Số tiền rút</label>
                        <div class="withdrawal-amount">
                            <input id="withdrawAmount" type="text" name="amount_vnd" inputmode="numeric" autocomplete="off" maxlength="24" class="field-input num-tabular" aria-describedby="withdrawAmountHint withdrawAmountError" placeholder="0" required>
                            <span aria-hidden="true">đ</span>
                        </div>
                        <p id="withdrawAmountHint" class="field-hint num-tabular">Tối thiểu {{ $money($minimum) }}</p>
                        <p id="withdrawAmountError" data-amount-error class="account-form-error" role="alert" hidden></p>
                        @if(count($quickAmounts) > 0)
                            <div class="wallet-quick-amounts">
                                @foreach($quickAmounts as $label => $value)
                                    <button type="button" class="btn btn-secondary" data-fill-amount="{{ $value }}">{{ $label }}</button>
                                @endforeach
                            </div>
                        @endif
                    </div>
                    <div class="withdrawal-destination">
                        <div class="withdrawal-destination-main">
                            @if($bankLogo)
                                <span class="bank-logo-box bank-logo-box--sm" style="--bank-brand: {{ $bankColor }};" aria-hidden="true">
                                    <img src="{{ $bankLogo }}" alt="" width="36" height="22" class="bank-logo-img" loading="lazy" decoding="async" data-image-fallback>
                                    <span class="bank-logo-fallback" data-image-placeholder hidden>{{ mb_substr((string) $user->bank_code, 0, 4) }}</span>
                                </span>
                            @endif
                            <div class="withdrawal-destination-info">
                                <p class="field-hint">Tài khoản nhận tiền</p>
                                <strong>{{ \App\Support\VietnamBanks::labelFor($user->bank_code) }}</strong>
                                <p class="num-tabular">{{ \App\Services\WalletHistoryService::mask($user->bank_account_number) }} · {{ $user->bank_account_name }}</p>
                            </div>
                        </div>
                        <a class="text-link" href="{{ $bankUrl }}">Thay đổi</a>
                    </div>
                    <p data-preview-error class="account-form-error" role="alert" hidden></p>
                    <button type="submit" id="openWithdrawConfirmBtn" class="btn btn-primary">Kiểm tra lệnh rút <x-ui-icon name="arrow" /></button>
                </form>
                <section class="withdrawal-step" data-withdrawal-review hidden>
                    <h2 data-review-heading tabindex="-1">Xác minh lệnh rút</h2>
                    <p class="withdraw-expiry" data-withdraw-countdown hidden></p>
                    <dl class="withdrawal-review-details">
                        <div><dt>Số tiền rút</dt><dd class="num-tabular" data-review="amount"></dd></div>
                        <div><dt>Ngân hàng</dt><dd data-review="bank"></dd></div>
                        <div><dt>Tài khoản nhận</dt><dd data-review="number"></dd></div>
                        <div><dt>Chủ tài khoản</dt><dd data-review="name"></dd></div>
                    </dl>
                    <fieldset class="withdrawal-methods">
                        <legend>Phương thức xác minh</legend>
                        @foreach(['google' => 'Google', 'telegram' => 'Telegram'] as $method => $label)
                            <label data-method-option="{{ $method }}" hidden><input type="radio" name="withdraw_method" value="{{ $method }}"><x-provider-logo :provider="$method" /> {{ $label }}</label>
                        @endforeach
                    </fieldset>
                    <form action="{{ route('wallet.withdraw.google') }}" method="POST" target="_blank" rel="noopener" data-withdrawal-google hidden>
                        @csrf
                        <input type="hidden" name="confirmation">
                        <button type="submit" class="btn btn-secondary"><x-provider-logo provider="google" /> Xác minh Google trong tab mới</button>
                        <p class="field-hint" role="status" data-google-status></p>
                    </form>
                    <form data-withdrawal-otp class="commerce-form" hidden>
                        <div class="form-field">
                            <label for="withdrawOtp">Mã xác minh</label>
                            <div class="wallet-otp-row">
                                <input id="withdrawOtp" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" class="field-input num-tabular" placeholder="6 chữ số" aria-describedby="withdrawOtpHint">
                                <button type="button" class="btn btn-secondary" data-send-otp>Gửi mã</button>
                            </div>
                        </div>
                        <p id="withdrawOtpHint" class="field-hint" role="status" data-otp-status></p>
                    </form>
                    <p data-confirm-error class="account-form-error" role="alert" hidden></p>
                    <div class="wallet-confirm-actions">
                        <button type="button" class="btn btn-secondary" data-edit-withdrawal>Chỉnh sửa</button>
                        <button type="button" id="confirmWithdrawSubmitBtn" class="btn btn-primary" disabled>Xác nhận rút</button>
                    </div>
                </section>
            @endif
        </div>
        <aside class="withdrawal-card withdrawal-summary" aria-labelledby="withdrawal-summary-title">
            <h2 id="withdrawal-summary-title">Tóm tắt lệnh rút</h2>
            <dl>
                <div><dt>Số dư khả dụng</dt><dd class="num-tabular">{{ $money($eligibility['available_balance']) }}</dd></div>
                <div><dt>Phí rút</dt><dd class="num-tabular" data-summary="fee">{{ $money($fee) }}</dd></div>
                <div><dt>Số dư sau khi gửi</dt><dd class="num-tabular" data-summary="balance_after">-</dd></div>
                <div class="withdrawal-net"><dt>Dự kiến thực nhận</dt><dd class="num-tabular" data-summary="net">-</dd></div>
            </dl>
            <p class="field-hint">Số tiền rút được tạm giữ khi gửi lệnh và hoàn lại vào số dư khả dụng nếu lệnh bị từ chối.</p>
        </aside>
    </div>
</div>
@endsection
