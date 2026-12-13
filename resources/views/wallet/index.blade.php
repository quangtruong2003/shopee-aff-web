@extends('layouts.app')
@section('title','Ví tiền | '.($appSetting->brand_name ?? config('app.name')))
@section('content')
<div class="account-screen sp-account-page finance-wallet" data-wallet-root data-user-id="{{ $user->id }}" data-form-url="{{ route('wallet.form') }}" data-preview-url="{{ route('wallet.preview') }}" data-otp-url="{{ route('wallet.withdraw.otp') }}" data-submit-url="{{ route('wallet.withdraw') }}" data-status-url="{{ route('wallet.status') }}" data-channel="{{ $user->withdrawalVerificationChannel() }}" data-otp-required="{{ $appSetting->withdrawalOtpRequired() ? '1' : '0' }}">
    <header class="order-page-heading"><div><h1 class="page-title">Ví tiền</h1><p class="page-description mt-2">Quản lý số dư, giao dịch và rút tiền về ngân hàng.</p></div><button type="button" class="btn btn-secondary" data-wallet-refresh><x-ui-icon name="refresh" /> Làm mới</button></header>
    <div data-wallet-recovery hidden class="account-notice" data-tone="warning" role="status"><span data-wallet-recovery-text>Chưa xác định được kết quả gửi lệnh. Kiểm tra yêu cầu trước khi tạo lệnh khác.</span><button type="button" class="btn btn-secondary" data-wallet-check>Kiểm tra trạng thái</button></div>
    <section data-ajax-container="wallet" data-sync-url="true" aria-label="Ví và hoạt động"><div data-ajax-content>@include('wallet._content')</div></section>
    <dialog class="order-detail-panel wallet-panel" id="withdrawConfirmModal" aria-labelledby="wallet-panel-title">
        <header class="order-panel-head"><h2 id="wallet-panel-title">Rút tiền</h2><button type="button" class="btn btn-ghost btn-icon" data-wallet-close aria-label="Đóng"><x-ui-icon name="close" /></button></header>
        <div data-wallet-form-body></div>
        <div data-wallet-confirm hidden>
            <p class="field-hint">Bước 2/2 · Kiểm tra thông tin nhận tiền</p>
            <div class="wallet-receive"><span>Dự kiến thực nhận</span><strong id="modalNetAmount" class="num-tabular order-positive"></strong></div>
            <dl class="order-detail-values">
                <div><dt>Số tiền rút</dt><dd id="modalAmount"></dd></div><div><dt>Phí rút</dt><dd id="modalFee"></dd></div><div><dt>Số dư sau khi gửi</dt><dd id="modalBalanceAfter"></dd></div>
                <div><dt>Ngân hàng</dt><dd id="modalBankName"></dd></div><div><dt>Số tài khoản</dt><dd id="modalAccountNumber"></dd></div><div><dt>Chủ tài khoản</dt><dd id="modalAccountName"></dd></div>
            </dl>
            <div class="form-field" data-wallet-google hidden>
                <p class="field-hint">Xác minh quyền sở hữu tài khoản Google để rút tiền. Sau khi xác minh xong hệ thống đưa bạn về Ví tiền — hãy mở lại lệnh rút, nhập số tiền, kiểm tra lại rồi bấm Xác nhận rút trong 5 phút.</p>
                <form action="{{ route('profile.reauth') }}" method="POST" data-wallet-google-form>@csrf<input type="hidden" name="scope" value="bank"><input type="hidden" name="provider" value="google"><input type="hidden" name="return" value="wallet"><button class="btn btn-secondary" type="submit"><x-provider-logo provider="google" /> Xác minh qua Google</button></form>
                <p data-wallet-google-error class="account-form-error" role="alert" hidden></p>
            </div>
            <div class="form-field" data-wallet-otp>
                <label for="withdrawOtp" data-wallet-otp-label>Mã xác thực qua email</label>
                <p class="field-hint" data-wallet-otp-hint>Nhập mã 6 số đã gửi tới email đã xác minh của bạn. Mã có hiệu lực 5 phút, dùng một lần cho lệnh này.</p>
                <div class="wallet-otp-row">
                    <input id="withdrawOtp" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]*" class="field-input num-tabular" placeholder="6 chữ số" aria-describedby="withdrawOtpError">
                    <button type="button" class="btn btn-secondary" data-wallet-otp-send>Gửi mã</button>
                </div>
                <p id="withdrawOtpError" data-wallet-otp-error class="account-form-error" role="alert" hidden></p>
                <p class="field-hint" data-wallet-otp-countdown hidden></p>
                <p class="field-hint">Không chia sẻ mã OTP cho bất kỳ ai.</p>
            </div>
            <p class="field-hint">Số tiền rút sẽ được tạm giữ ngay khi gửi yêu cầu và hoàn lại nếu lệnh bị từ chối. Xác nhận có hiệu lực 5 phút.</p>
            <p data-wallet-confirm-error class="account-form-error" role="alert" hidden></p>
            <div class="wallet-confirm-actions"><button type="button" class="btn btn-secondary" data-wallet-edit>Chỉnh sửa</button><button type="button" id="confirmWithdrawSubmitBtn" class="btn btn-primary">Xác nhận rút</button></div>
            <button type="button" class="btn btn-secondary w-full" data-wallet-panel-check hidden>Kiểm tra trạng thái yêu cầu</button>
        </div>
    </dialog>
    <dialog class="order-detail-panel wallet-panel" data-wallet-detail-dialog aria-labelledby="wallet-detail-title"><header class="order-panel-head"><h2 id="wallet-detail-title">Chi tiết giao dịch</h2><button type="button" class="btn btn-ghost btn-icon" data-wallet-detail-close aria-label="Đóng"><x-ui-icon name="close" /></button></header><div data-wallet-detail-body></div></dialog>
</div>
@endsection
