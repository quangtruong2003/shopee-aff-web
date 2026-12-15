<section class="settings-card settings-connections" aria-labelledby="settings-connections-title">
    <header class="settings-connections-heading">
        <h3 id="settings-connections-title">Phương thức liên kết</h3>
        <p class="field-hint">Quản lý các tài khoản bên ngoài dùng để đăng nhập. Chỉ liên kết tài khoản bạn sở hữu.</p>
    </header>

    @if(\App\Services\TelegramRuntime::enabled('account_merge_enabled') && !$user->telegram_id && !$user->is_admin)
        <p><a class="btn btn-secondary" href="{{ route('profile.merge.show') }}">Liên kết hoặc hợp nhất Telegram</a></p>
    @endif
    @if(!$user->email_verified_at && \App\Services\TelegramRuntime::emailRequired())
        <p><a class="btn btn-secondary" href="{{ route('profile.email.form') }}">Xác minh email nhận OTP</a></p>
    @endif
    <p><a class="btn btn-secondary" href="{{ route('profile.activity') }}">Thông báo và hỗ trợ</a></p>
    @foreach(['google' => 'Google', 'telegram' => 'Telegram'] as $provider => $label)
        @php
            $linked = (bool) $user->{$provider.'_id'};
            $available = $provider === 'google' ? $googleEnabled : (bool) $telegramBotUsername;
            $pending = $provider === 'telegram' && !$linked && $available && $telegramLinkUrl;
        @endphp
        <div class="settings-connection">
            <div class="settings-connection-row">
                <span class="settings-connection-logo"><x-provider-logo :provider="$provider" /></span>
                <div class="settings-connection-info">
                    <strong>{{ $label }}</strong>
                    <p class="settings-connection-status" data-linked="{{ $linked ? 'true' : 'false' }}" @if($provider === 'telegram') data-profile-telegram-status @endif>
                        @if($linked)<x-ui-icon name="check" /> Đã liên kết
                        @elseif($pending) Đang chờ xác nhận
                        @elseif($available) Chưa liên kết
                        @else Chưa khả dụng
                        @endif
                    </p>
                    @if($linked && $provider === 'telegram' && $user->telegram_username)
                        <p class="field-hint">{{ '@'.$user->telegram_username }}</p>
                    @endif
                    @if($linked && !$canUnlink[$provider])
                        <p class="field-hint">Cần giữ ít nhất một phương thức đăng nhập.</p>
                    @endif
                </div>

                @if($grants['connections'])
                    @if($linked && $canUnlink[$provider])
                        <button type="button" class="btn btn-secondary settings-unlink-trigger" data-profile-unlink-open="{{ $provider }}" aria-haspopup="dialog">Hủy liên kết</button>
                        <dialog class="settings-connection-dialog" data-profile-unlink-dialog="{{ $provider }}" aria-labelledby="unlink-{{ $provider }}-title" aria-describedby="unlink-{{ $provider }}-description">
                            <form action="{{ route('profile.unlink', $provider) }}" method="POST" data-profile-form>
                                @csrf
                                @method('DELETE')
                                <input type="hidden" name="confirmed" value="1">
                                <h3 id="unlink-{{ $provider }}-title">Hủy liên kết {{ $label }}?</h3>
                                <p id="unlink-{{ $provider }}-description" class="field-hint">Bạn sẽ không thể đăng nhập bằng {{ $label }} cho đến khi liên kết lại. Tài khoản và dữ liệu hoàn tiền vẫn được giữ nguyên.</p>
                                <p data-profile-dialog-error class="account-form-error" role="alert" hidden></p>
                                <div class="settings-connection-dialog-actions">
                                    <button type="button" class="btn btn-secondary" data-profile-unlink-close autofocus>Quay lại</button>
                                    <button type="submit" class="btn settings-unlink-confirm">Hủy liên kết</button>
                                </div>
                            </form>
                        </dialog>
                    @elseif(!$linked && $available && !$pending)
                        @if($provider === 'google')
                            <a class="btn btn-secondary" data-no-progress href="{{ route('auth.google.redirect') }}">Liên kết</a>
                        @else
                            <form method="POST" action="{{ route('profile.telegram.link') }}" data-profile-form>
                                @csrf
                                <button class="btn btn-secondary" type="submit">Liên kết</button>
                            </form>
                        @endif
                    @endif
                @endif
            </div>
            @if($provider === 'telegram' && !$linked && $available)
                <div data-profile-telegram-link @if(!$pending) hidden @endif class="settings-notice settings-connection-pending">
                    <p>Hoàn tất liên kết trong Bot Telegram, sau đó quay lại kiểm tra. Liên kết chỉ sử dụng một lần và có hiệu lực 10 phút @if(! empty($telegramLinkExpiresAt))(đến <strong>{{ $telegramLinkExpiresAt }}</strong>)@endif.</p>
                    <div class="settings-connection-pending-actions">
                        <a data-profile-telegram-url class="btn btn-primary" href="{{ $pending ? $telegramLinkUrl : '#' }}" target="_blank" rel="noopener noreferrer">Mở Bot Telegram <x-ui-icon name="external" /></a>
                        <button type="button" data-profile-refresh class="btn btn-secondary"><x-ui-icon name="refresh" /> Kiểm tra liên kết</button>
                    </div>
                </div>
            @endif
        </div>
    @endforeach

    @if(!$grants['connections'] && (($user->google_id && $canUnlink['google']) || ($user->telegram_id && $canUnlink['telegram']) || (!$user->google_id && $googleEnabled) || (!$user->telegram_id && $telegramBotUsername)))
        <x-profile-reauth scope="connections" :user="$user" :google-enabled="$googleEnabled" :bot="$telegramBotUsername" />
    @endif
</section>
