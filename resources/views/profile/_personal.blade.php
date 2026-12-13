<section class="settings-card">
    <label class="settings-name-label" for="profile_name">Tên hiển thị</label>
    <form action="{{ route('profile.account.update') }}" method="POST" data-profile-form data-profile-dirty class="commerce-form">@csrf @method('PUT')
        <div class="form-field"><input id="profile_name" name="name" class="field-input" value="{{ $user->name }}" minlength="2" maxlength="100" required autocomplete="name" aria-invalid="false" aria-describedby="profile_name_error"><p id="profile_name_error" data-profile-error="name" class="account-form-error" role="alert" hidden></p></div>
        <div class="settings-actions"><button type="reset" class="btn btn-secondary" disabled>Hủy thay đổi</button><button type="submit" class="btn btn-primary" disabled>Lưu thay đổi</button></div>
    </form>
</section>
<section class="settings-card"><div class="settings-card-lead"><div><h3>Địa chỉ email</h3><p class="field-hint">{{ $user->email ?: 'Chưa thiết lập đăng nhập bằng Email' }}</p></div><span class="order-status" data-status="{{ $user->email_verified_at?'unlocked':'pending' }}">{{ $user->email_verified_at?'Đã xác minh':($user->email?'Chưa xác minh':'Chưa thiết lập') }}</span></div>
    @if($user->email && !$user->email_verified_at)<a class="text-link" href="{{ route('verification.notice') }}">Xác minh email hiện tại</a>@endif
    @if($pendingEmail)<p class="field-hint">Đang chờ xác minh: {{ $pendingEmail }}. Email đăng nhập chưa thay đổi.</p>@endif
    @if(!$mailAvailable)<p class="field-hint">Tạm thời chưa thể đổi email vì dịch vụ gửi thư xác minh chưa khả dụng.</p>
    @elseif(!$grants['email'])<x-profile-reauth scope="email" :user="$user" :google-enabled="$googleEnabled" :bot="$telegramBotUsername" />
    @else<form method="POST" action="{{ route('profile.email.request') }}" data-profile-form data-profile-dirty class="commerce-form">@csrf<div class="form-field"><label for="profile_email">Email mới</label><input type="email" id="profile_email" name="email" class="field-input" required autocomplete="email" maxlength="255" aria-invalid="false" aria-describedby="profile_email_error profile_email_hint"><p id="profile_email_error" data-profile-error="email" class="account-form-error" role="alert" hidden></p></div><p id="profile_email_hint" class="field-hint">Email cũ vẫn được sử dụng cho đến khi bạn xác minh và xác nhận email mới.</p><div class="settings-actions"><button class="btn btn-primary" type="submit" disabled>Gửi liên kết xác minh</button></div></form>@endif
</section>
<section class="settings-card"><h3>Mã theo dõi hoàn tiền</h3><p class="field-hint">Mã định danh liên kết đơn hàng với tài khoản của bạn.</p><div class="settings-code"><strong class="num-tabular">{{ $user->trackingCode() }}</strong><button class="btn btn-secondary" type="button" data-copy-text="{{ $user->trackingCode() }}"><x-ui-icon name="copy" /> Sao chép</button></div></section>
