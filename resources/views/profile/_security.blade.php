<section class="settings-card"><h3>{{ $hasPassword?'Đổi mật khẩu':'Thiết lập mật khẩu' }}</h3><p class="field-hint">Sử dụng mật khẩu ít nhất 15 ký tự, không dùng lại mật khẩu của dịch vụ khác.</p>
    @if(!$hasPassword && (!$user->email || !$user->email_verified_at))<p class="field-hint">Hãy <a data-profile-nav class="text-link" href="{{ route('profile.edit',['section'=>'personal']) }}">xác minh email</a> trước khi thiết lập mật khẩu.</p>
    @elseif(!$grants['password'])<x-profile-reauth scope="password" :user="$user" :google-enabled="$googleEnabled" :bot="$telegramBotUsername" />
    @else<form method="POST" action="{{ route('profile.password.update') }}" data-profile-form data-profile-dirty data-auth-form data-password-policy='@json(\App\Services\AuthPolicy::COMMON)' class="commerce-form">@csrf @method('PATCH')
        <x-auth-field id="profile_password" name="password" label="Mật khẩu mới" type="password" autocomplete="new-password" :new-password="true" hint="Tối thiểu 15 ký tự." />
        <x-auth-field id="profile_password_confirm" name="password_confirmation" label="Xác nhận mật khẩu mới" type="password" autocomplete="new-password" />
        <p class="field-hint">Sau khi đổi mật khẩu, các phiên đăng nhập khác sẽ bị thu hồi nếu hệ thống sử dụng database session.</p>
        <div class="settings-actions"><button class="btn btn-secondary" type="reset" disabled>Hủy thay đổi</button><button class="btn btn-primary" type="submit" disabled>{{ $hasPassword?'Đổi mật khẩu':'Thiết lập mật khẩu' }}</button></div>
    </form>@endif
</section>
<section class="settings-card"><h3>Phương thức đăng nhập</h3><dl class="settings-methods"><div><dt>Email và mật khẩu</dt><dd>{{ $hasPassword && $user->email?'Đã thiết lập':'Chưa thiết lập' }}</dd></div><div><dt>Google</dt><dd>{{ $user->google_id?'Đã liên kết':'Chưa liên kết' }}</dd></div><div><dt>Telegram</dt><dd>{{ $user->telegram_id?'Đã liên kết':'Chưa liên kết' }}</dd></div></dl><a class="text-link" data-profile-nav href="{{ route('profile.edit',['section'=>'connections']) }}">Quản lý tài khoản liên kết</a></section>
