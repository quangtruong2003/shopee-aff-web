@php
    $min = $eligibility['min_amount_vnd'];
    $available = max(0,$eligibility['available_balance']);
    $fee = $eligibility['fee_vnd'];
    $hasBank = $user->hasBankInfo();
@endphp
@if(!$eligibility['can_withdraw'])
    <p class="account-notice" data-tone="warning">Điều kiện rút đã thay đổi. Vui lòng làm mới ví trước khi tiếp tục.</p>
@elseif(!$hasBank || $user->bankInCooldown() || !app(\App\Services\ProfileSecurity::class)->authorized(request(),'bank'))
    <div class="account-notice" data-tone="warning">
        @if(!$hasBank)
            <p>Thêm tài khoản nhận tiền và chờ 24 giờ trước khi rút.</p>
        @elseif($user->bankInCooldown())
            <p>Tài khoản nhận tiền mới có thể sử dụng từ {{ $user->bank_changed_at->copy()->addDay()->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y') }}.</p>
        @else
            <p>Vui lòng xác minh danh tính trước khi tạo lệnh rút.</p>
        @endif
        <a class="text-link" href="{{ route('profile.edit',['section'=>'bank']) }}">Mở cài đặt tài khoản ngân hàng</a>
    </div>
@else
<form id="withdrawForm" class="commerce-form" autocomplete="off" data-min-vnd="{{ $min }}" data-available-vnd="{{ $available }}" data-fee-vnd="{{ $fee }}">
    <p class="field-hint">Bước 1/2 · Số tiền và tài khoản nhận tiền</p>
    <div class="form-field"><div class="amount-label"><label for="withdrawAmount">Số tiền rút (VNĐ)</label><span class="field-hint">Khả dụng: {{ number_format($available,0,',','.') }}đ</span></div><input id="withdrawAmount" name="amount_vnd" type="number" inputmode="numeric" min="{{ $min }}" max="{{ $available }}" step="1" class="field-input num-tabular sp-amount-input" aria-invalid="false" aria-describedby="withdrawAmountPreview withdrawAmountError" required placeholder="Tối thiểu {{ number_format($min,0,',','.') }}"><div class="wallet-quick-amounts">@foreach(['Tối thiểu'=>$min,'50%'=>intdiv($available,2),'Tất cả'=>$available] as $label=>$value)@if($value >= $min)<button type="button" class="btn btn-secondary" data-fill-amount="{{ $value }}">{{ $label }}</button>@endif @endforeach</div><p class="field-hint" id="withdrawAmountPreview">Tối thiểu {{ number_format($min,0,',','.') }}đ · Phí {{ number_format($fee,0,',','.') }}đ</p><p id="withdrawAmountError" data-wallet-error="amount_vnd" class="account-form-error" role="alert" hidden></p></div>
    <div class="wallet-form-summary"><div><span>Phí rút</span><strong>{{ number_format($fee,0,',','.') }}đ</strong></div><div><span>Dự kiến thực nhận</span><strong data-wallet-net>—</strong></div><div><span>Số dư sau khi gửi</span><strong data-wallet-after>—</strong></div></div>
    <fieldset class="wallet-bank-group">
        <legend>Tài khoản nhận tiền</legend>
        @if($hasBank)<div class="wallet-saved-bank" data-wallet-saved><div><strong>{{ \App\Support\VietnamBanks::labelFor($user->bank_code) }}</strong><p>{{ \App\Services\WalletHistoryService::mask($user->bank_account_number) }} · {{ $user->bank_account_name }}</p></div><a class="text-link" href="{{ route('profile.edit',['section'=>'bank']) }}">Thay đổi</a></div>@endif
        <div class="commerce-form" data-wallet-bank-fields @if($hasBank) hidden @endif>
            <x-bank-selector :banks="$banks" name="bank_code" id="wallet_bank_code" label="Ngân hàng thụ hưởng" :selected="$user->bank_code" :required="true" />
            <p id="wallet_bank_code_error" data-wallet-error="bank_code" class="account-form-error" role="alert" hidden></p>
            <div class="form-field"><label for="wallet_bank_account_number">Số tài khoản</label><input id="wallet_bank_account_number" name="bank_account_number" class="field-input num-tabular" value="{{ $user->bank_account_number }}" maxlength="40" aria-invalid="false" aria-describedby="wallet_bank_account_number_error" required><p id="wallet_bank_account_number_error" data-wallet-error="bank_account_number" class="account-form-error" role="alert" hidden></p></div>
            <div class="form-field"><label for="wallet_bank_account_name">Tên chủ tài khoản</label><input id="wallet_bank_account_name" name="bank_account_name" class="field-input" value="{{ $user->bank_account_name }}" data-ascii-uppercase maxlength="120" aria-invalid="false" aria-describedby="wallet_bank_account_name_error" required><p id="wallet_bank_account_name_error" data-wallet-error="bank_account_name" class="account-form-error" role="alert" hidden></p></div>
        </div>
    </fieldset>
    <p class="field-hint">Chỉ có thể rút về tài khoản đã lưu. Mọi thay đổi cần chờ 24 giờ.</p>
    <p class="field-hint">Thông tin được dùng để xử lý lệnh rút. VietQR không xác minh quyền sở hữu tài khoản.</p>
    <p data-wallet-form-error class="account-form-error" role="alert" hidden></p>
    <button type="submit" id="openWithdrawConfirmBtn" class="btn btn-primary w-full">Kiểm tra lệnh rút <x-ui-icon name="arrow" /></button>
</form>
@endif
