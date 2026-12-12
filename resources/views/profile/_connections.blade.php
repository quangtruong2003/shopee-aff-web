<section class="settings-card"><h3>Phương thức liên kết</h3><p class="field-hint">Chỉ kết nối phương thức bạn kiểm soát. Không tự động hợp nhất tài khoản.</p>
    <div class="settings-provider"><x-provider-logo provider="google" /><div><strong>Google</strong><p class="field-hint">{{ $user->google_id?'Đã liên kết':($googleEnabled?'Chưa liên kết':'Chưa cấu hình') }}</p></div>@if(!$user->google_id && $googleEnabled && $grants['connections'])<a class="btn btn-secondary" data-no-progress href="{{ route('auth.google.redirect') }}">Liên kết</a>@endif</div>
    <div class="settings-provider"><x-provider-logo provider="telegram" /><div><strong>Telegram</strong><p class="field-hint">{{ $user->telegram_id?('Đã liên kết'.($user->telegram_username?' · @'.$user->telegram_username:'')):($telegramBotUsername?'Chưa liên kết':'Chưa cấu hình Bot') }}</p></div>@if(!$user->telegram_id && $telegramBotUsername && $grants['connections'])<form method="POST" action="{{ route('profile.telegram.link') }}" data-profile-form>@csrf<button class="btn btn-secondary" type="submit">Tạo liên kết</button></form>@endif</div>
    <div data-profile-telegram-link @if(!$telegramLinkUrl) hidden @endif class="settings-notice"><p>Liên kết Bot có hiệu lực 10 phút và chỉ sử dụng một lần.</p><a data-profile-telegram-url class="btn btn-secondary" href="{{ $telegramLinkUrl ?: '#' }}" target="_blank" rel="noopener noreferrer">Mở Bot Telegram <x-ui-icon name="external" /></a><button type="button" data-profile-refresh class="btn btn-secondary">Kiểm tra liên kết</button></div>
    @if(!$grants['connections'])<x-profile-reauth scope="connections" :user="$user" :google-enabled="$googleEnabled" :bot="$telegramBotUsername" />@else
    @foreach(['google'=>'Google','telegram'=>'Telegram'] as $provider=>$label)
        @if($user->{$provider.'_id'} && $canUnlink[$provider])
            <form action="{{ route('profile.unlink',$provider) }}" method="POST" data-profile-form data-profile-dirty class="commerce-form">@csrf @method('DELETE')<label class="check-field"><input type="checkbox" name="confirmed" value="1" required> Tôi xác nhận hủy liên kết {{ $label }}.</label><button type="submit" class="btn btn-secondary order-negative" disabled>Hủy liên kết {{ $label }}</button></form>
        @endif
    @endforeach
    @endif
</section>
