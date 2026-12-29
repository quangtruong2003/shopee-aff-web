<section class="settings-card"><h3>Tài khoản nhận tiền</h3><p class="field-hint">Điền sẵn khi tạo lệnh rút tiền. Không ảnh hưởng các lệnh đã tạo.</p>
@if($user->hasBankInfo())
    @php
        $bankLogo = \App\Support\VietnamBanks::logoUrl($user->bank_code);
        $bankColor = \App\Support\VietnamBanks::brandColor($user->bank_code);
    @endphp
    <div class="settings-bank-preview"><span class="bank-logo-box" style="--bank-brand: {{ $bankColor }};" aria-hidden="true"><img src="{{ $bankLogo }}" alt="" width="46" height="26" class="bank-logo-img" loading="lazy" decoding="async" data-image-fallback><span class="bank-logo-fallback" data-image-placeholder hidden>{{ mb_substr((string) $user->bank_code, 0, 4) }}</span></span><div><strong>{{ \App\Support\VietnamBanks::labelFor($user->bank_code) }}</strong><p class="num-tabular">{{ \App\Services\WalletHistoryService::mask($user->bank_account_number) }}</p><p>{{ $user->bank_account_name }}</p></div></div>
    @if($user->bankInCooldown())
        <p class="account-notice" data-tone="warning"><x-ui-icon name="clock" /><span>Tài khoản ngân hàng mới lưu đang trong thời gian chờ bảo mật và sẽ khả dụng để rút tiền từ <strong>{{ $user->bankCooldownEndsAt() }}</strong>.</span></p>
    @endif
@else<p class="field-hint">Chưa lưu tài khoản ngân hàng.</p>@endif
@if(!$grants['bank'])
    @if(\App\Services\AuthPolicy::verificationRequired($user))
        <p class="field-hint">Vui lòng <a class="text-link" data-profile-nav href="{{ route('profile.edit', ['section' => 'connections']) }}">liên kết Google hoặc Telegram</a> để tiếp tục.</p>
    @else
        @php($methods = app(\App\Services\ProfileSecurity::class)->verificationMethods($user))
        <h4>Xác minh danh tính</h4>
        <p class="field-hint">Quyền quản lý tài khoản nhận tiền có hiệu lực 5 phút.</p>
        @if($user->getAuthPassword())
            <form action="{{ route('profile.reauth') }}" method="POST" data-profile-form class="commerce-form">
                @csrf
                <input type="hidden" name="scope" value="bank">
                <div class="form-field">
                    <label for="bank-current-password">Mật khẩu hiện tại</label>
                    <input id="bank-current-password" name="current_password" type="password" autocomplete="current-password" class="field-input" aria-describedby="bank-current-password-error" required>
                    <p id="bank-current-password-error" data-profile-error="current_password" class="account-form-error" role="alert" hidden></p>
                </div>
                <button type="submit" class="btn btn-secondary">Xác minh bằng mật khẩu</button>
            </form>
        @endif
        <div class="withdrawal-methods">
            @foreach(['telegram' => 'Gửi mã qua Telegram', 'google' => 'Xác minh Google trong tab mới'] as $method => $label)
                @continue(!in_array($method, $methods, true))
                <form action="{{ route('profile.reauth') }}" method="POST" @if($method === 'google') target="_blank" rel="noopener" data-bank-google @else data-profile-form @endif>
                    @csrf
                    <input type="hidden" name="scope" value="bank">
                    <input type="hidden" name="provider" value="{{ $method }}">
                    @if($method === 'google')<input type="hidden" name="popup" value="1">@endif
                    <button type="submit" class="btn btn-secondary" @if($method === 'telegram') data-otp-resend-cooldown="60" @endif>{{ $label }}</button>
                </form>
            @endforeach
        </div>
        <p class="field-hint" role="status" data-bank-google-status></p>
        @if(in_array('telegram', $methods, true))
            <form action="{{ route('profile.reauth') }}" method="POST" data-profile-form class="commerce-form">
                @csrf
                <input type="hidden" name="scope" value="bank">
                <div class="form-field">
                    <label for="bank-verification-code">Mã xác minh</label>
                    <input id="bank-verification-code" name="otp" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" class="field-input num-tabular" aria-describedby="bank-verification-error" required>
                    <p id="bank-verification-error" data-profile-error="otp" class="account-form-error" role="alert" hidden></p>
                </div>
                <button type="submit" class="btn btn-primary">Xác minh</button>
            </form>
        @elseif($methods === [] && !$user->getAuthPassword())
            <p class="field-hint">Thêm phương thức xác minh trong mục <a class="text-link" data-profile-nav href="{{ route('profile.edit', ['section' => 'connections']) }}">Kết nối</a>.</p>
        @endif
    @endif
@else
    @if(session('profile.reauth.bank.expires'))
        <p class="field-hint order-positive">Đã xác minh đến {{ now('Asia/Ho_Chi_Minh')->setTimestamp(session('profile.reauth.bank.expires'))->format('H:i:s') }}.</p>
    @endif
    <button type="button" class="btn btn-secondary" data-profile-bank-edit>{{ $user->hasBankInfo()?'Thay đổi tài khoản':'Thêm tài khoản ngân hàng' }}</button>
    <div data-profile-bank-form></div>
    @if($user->hasBankInfo())
        <div class="settings-actions">
            <button type="button" class="btn btn-secondary settings-unlink-trigger" data-profile-unlink-open="bank" aria-haspopup="dialog">Xóa tài khoản ngân hàng</button>
            <dialog class="settings-connection-dialog" data-profile-unlink-dialog="bank" aria-labelledby="delete-bank-title" aria-describedby="delete-bank-description">
                <form action="{{ route('profile.bank.delete') }}" method="POST" data-profile-form>
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="confirmed" value="1">
                    <h3 id="delete-bank-title">Xóa tài khoản ngân hàng?</h3>
                    <p id="delete-bank-description" class="field-hint">Tài khoản {{ \App\Support\VietnamBanks::labelFor($user->bank_code) }} · {{ \App\Services\WalletHistoryService::mask($user->bank_account_number) }} sẽ được gỡ khỏi hồ sơ. Dữ liệu lệnh rút đã tạo không thay đổi.</p>
                    <p data-profile-dialog-error class="account-form-error" role="alert" hidden></p>
                    <div class="settings-connection-dialog-actions">
                        <button type="button" class="btn btn-secondary" data-profile-unlink-close autofocus>Quay lại</button>
                        <button type="submit" class="btn settings-unlink-confirm">Xóa tài khoản</button>
                    </div>
                </form>
            </dialog>
        </div>
    @endif
@endif
</section>
