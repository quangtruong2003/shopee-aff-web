@extends('layouts.app')
@section('title', 'Rút tiền')
@section('content')
@php
    $available = max(0, $eligibility['available_balance']);
    $minimum = $eligibility['min_amount_vnd'];
    $fee = $eligibility['fee_vnd'];
    $money = static fn (int $amount) => number_format($amount, 0, ',', '.').' ₫';
    $bankUrl = route('profile.edit', ['section' => 'bank']);
    $canWithdraw = $eligibility['can_withdraw'] && $user->hasBankInfo() && !$user->bankInCooldown() && $methods !== [];
@endphp
<div class="account-screen sp-account-page withdrawal-page" data-withdrawal data-user-id="{{ $user->id }}" data-preview-url="{{ route('wallet.preview') }}" data-otp-url="{{ route('wallet.withdraw.otp') }}" data-submit-url="{{ route('wallet.withdraw') }}" data-status-url="{{ route('wallet.status') }}" data-google-status-url="{{ route('wallet.withdraw.google.status', ['key' => 'KEY']) }}">
    <header class="withdrawal-heading">
        <a class="text-link" href="{{ route('wallet.index') }}">← Về ví tiền</a>
        <h1 class="page-title">Rút tiền</h1>
        <p class="page-description">Chuyển số dư khả dụng về tài khoản ngân hàng đã lưu.</p>
    </header>
    <div data-wallet-recovery hidden class="account-notice" data-tone="warning">
        <p data-wallet-recovery-text role="status">Kiểm tra kết quả lệnh rút đang gửi trước khi tạo lệnh mới.</p>
        <button type="button" class="btn btn-secondary" data-wallet-check>Kiểm tra trạng thái</button>
    </div>
    <div class="withdrawal-grid">
        <div class="withdrawal-card">
            @if(!$canWithdraw)
                <h2>Điều kiện rút tiền</h2>
                @if(!\App\Services\TelegramRuntime::withdrawalAvailable())
                    <p>Chức năng tạo lệnh rút đang bảo trì. Bạn vẫn có thể kiểm tra số dư và trạng thái các lệnh đã gửi.</p>
                    <a class="btn btn-secondary" href="{{ route('wallet.index') }}">Xem ví tiền</a>
                @elseif($eligibility['needs_verification'])
                    <p>Liên kết Google hoặc Telegram để xác minh lệnh rút.</p>
                    <a class="btn btn-secondary" href="{{ route('profile.edit', ['section' => 'connections']) }}">Liên kết tài khoản</a>
                @elseif($eligibility['is_locked'])
                    <p>Tài khoản đang tạm khóa chức năng rút tiền.</p>
                @elseif($eligibility['has_pending_withdrawal'])
                    <p>Lệnh rút gần nhất đang chờ xử lý.</p>
                    <a class="btn btn-secondary" href="{{ route('wallet.index', ['tab' => 'withdrawals']) }}">Xem lệnh rút</a>
                @elseif(!$user->hasBankInfo())
                    <p>Thêm tài khoản ngân hàng nhận tiền để tiếp tục.</p>
                    <a class="btn btn-secondary" href="{{ $bankUrl }}">Thêm tài khoản ngân hàng</a>
                @elseif($user->bankInCooldown())
                    <p>Tài khoản nhận tiền mới sẽ khả dụng từ <strong>{{ $user->bankCooldownEndsAt() }}</strong>.</p>
                    <a class="text-link" href="{{ $bankUrl }}">Xem tài khoản nhận tiền</a>
                @elseif($methods === [])
                    @if(\App\Services\TelegramRuntime::emailRequired())
                        <p>Cần email đã xác minh để nhận OTP rút tiền.</p>
                        <a class="btn btn-secondary" href="{{ route('profile.email.form') }}">Xác minh email</a>
                    @else
                        <p>Thêm một phương thức xác minh danh tính để tiếp tục.</p>
                        <a class="btn btn-secondary" href="{{ route('profile.edit', ['section' => 'connections']) }}">Quản lý phương thức xác minh</a>
                    @endif
                @else
                    <p>Số dư khả dụng cần đạt {{ $money($minimum) }} để tạo lệnh rút.</p>
                @endif
            @else
                <form id="withdrawForm" method="POST" action="{{ route('wallet.preview') }}" class="commerce-form withdrawal-step" data-min-vnd="{{ $minimum }}" data-available-vnd="{{ $available }}" data-fee-vnd="{{ $fee }}">
                    @csrf
                    <h2>Thông tin rút tiền</h2>
                    <div class="form-field">
                        <label for="withdrawAmount">Số tiền rút</label>
                        <div class="withdrawal-amount">
                            <input id="withdrawAmount" type="text" name="amount_vnd" inputmode="numeric" autocomplete="off" maxlength="24" class="field-input num-tabular" aria-describedby="withdrawAmountHint withdrawAmountError" placeholder="0" required>
                            <span aria-hidden="true">₫</span>
                        </div>
                        <p id="withdrawAmountHint" class="field-hint">Tối thiểu {{ $money($minimum) }}</p>
                        <p id="withdrawAmountError" data-amount-error class="account-form-error" role="alert" hidden></p>
                        <div class="wallet-quick-amounts">
                            @foreach(['Tối thiểu' => $minimum, '50%' => intdiv($available, 2), 'Tất cả' => $available] as $label => $value)
                                @if($value >= $minimum)<button type="button" class="btn btn-secondary" data-fill-amount="{{ $value }}">{{ $label }}</button>@endif
                            @endforeach
                        </div>
                    </div>
                    <div class="withdrawal-destination">
                        <div>
                            <p class="field-hint">Tài khoản nhận tiền</p>
                            <strong>{{ \App\Support\VietnamBanks::labelFor($user->bank_code) }}</strong>
                            <p>{{ \App\Services\WalletHistoryService::mask($user->bank_account_number) }} · {{ $user->bank_account_name }}</p>
                        </div>
                        <a class="text-link" href="{{ $bankUrl }}">Thay đổi</a>
                    </div>
                    <p data-preview-error class="account-form-error" role="alert" hidden></p>
                    <button type="submit" id="openWithdrawConfirmBtn" class="btn btn-primary">Kiểm tra lệnh rút <x-ui-icon name="arrow" /></button>
                </form>
                <section class="withdrawal-step" data-withdrawal-review hidden>
                    <h2 data-review-heading tabindex="-1">Xác minh lệnh rút</h2>
                    <dl class="withdrawal-review-details">
                        <div><dt>Số tiền rút</dt><dd class="num-tabular" data-review="amount"></dd></div>
                        <div><dt>Ngân hàng</dt><dd data-review="bank"></dd></div>
                        <div><dt>Tài khoản nhận</dt><dd data-review="number"></dd></div>
                        <div><dt>Chủ tài khoản</dt><dd data-review="name"></dd></div>
                    </dl>
                    <fieldset class="withdrawal-methods">
                        <legend>Phương thức xác minh</legend>
                        @foreach(['google' => 'Google', 'telegram' => 'Telegram', 'email' => 'Email'] as $method => $label)
                            <label data-method-option="{{ $method }}" hidden><input type="radio" name="withdraw_method" value="{{ $method }}"> {{ $label }}</label>
                        @endforeach
                    </fieldset>
                    <form action="{{ route('wallet.withdraw.google') }}" method="POST" target="_blank" rel="noopener" data-withdrawal-google hidden>
                        @csrf
                        <input type="hidden" name="confirmation">
                        <button type="submit" class="btn btn-secondary"><x-provider-logo provider="google" /> Xác minh Google trong tab mới</button>
                        <p class="field-hint" role="status" data-google-status></p>
                    </form>
                    <form data-withdrawal-otp class="commerce-form" hidden>
                        <label for="withdrawOtp">Mã xác minh</label>
                        <div class="wallet-otp-row">
                            <input id="withdrawOtp" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" class="field-input num-tabular" placeholder="6 chữ số" aria-describedby="withdrawOtpHint">
                            <button type="button" class="btn btn-secondary" data-send-otp>Gửi mã</button>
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
                <div><dt>Số dư khả dụng</dt><dd>{{ $money($eligibility['available_balance']) }}</dd></div>
                <div><dt>Phí rút</dt><dd data-summary="fee">{{ $money($fee) }}</dd></div>
                <div><dt>Số dư sau khi gửi</dt><dd data-summary="balance_after">—</dd></div>
                <div class="withdrawal-net"><dt>Dự kiến thực nhận</dt><dd data-summary="net">—</dd></div>
            </dl>
            <p class="field-hint">Số tiền rút được tạm giữ khi gửi lệnh và hoàn lại vào số dư khả dụng nếu lệnh bị từ chối.</p>
        </aside>
    </div>
</div>
@endsection
