<section class="settings-card">
    <label class="settings-name-label" for="profile_name">Tên hiển thị</label>
    <form action="{{ route('profile.account.update') }}" method="POST" data-profile-form data-profile-dirty class="commerce-form">@csrf @method('PUT')
        <div class="form-field"><input id="profile_name" name="name" class="field-input" value="{{ $user->name }}" minlength="2" maxlength="100" required autocomplete="name" aria-invalid="false" aria-describedby="profile_name_error"><p id="profile_name_error" data-profile-error="name" class="account-form-error" role="alert" hidden></p></div>
        <div class="settings-actions"><button type="reset" class="btn btn-secondary" disabled>Hủy thay đổi</button><button type="submit" class="btn btn-primary" disabled>Lưu thay đổi</button></div>
    </form>
</section>
<section class="settings-card"><div class="settings-card-lead"><div><h3>Địa chỉ email</h3><p class="field-hint">{{ $user->email ?: 'Chưa thiết lập đăng nhập bằng Email' }}</p></div><span class="order-status" data-status="{{ $user->email_verified_at?'unlocked':'pending' }}">{{ $user->email_verified_at?'Đã xác minh':($user->email?'Chưa xác minh':'Chưa thiết lập') }}</span></div>
    @if(!$user->email_verified_at && \App\Services\TelegramRuntime::emailRequired())
        <p class="mt-3"><a class="btn btn-secondary" href="{{ route('profile.email.form') }}">Xác minh email nhận OTP</a></p>
    @endif
</section>
<section class="settings-card"><h3>Mã theo dõi hoàn tiền</h3><p class="field-hint">Mã định danh liên kết đơn hàng với tài khoản của bạn.</p><div class="settings-code"><strong class="num-tabular">{{ $user->trackingCode() }}</strong><button class="btn btn-ghost" type="button" data-copy-text="{{ $user->trackingCode() }}"><x-ui-icon name="copy" data-copy-icon /><x-ui-icon name="check" data-copied-icon /> <span data-copy-label>Sao chép</span></button></div></section>
