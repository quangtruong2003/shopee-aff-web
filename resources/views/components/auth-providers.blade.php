@props(['googleEnabled'=>false,'telegramWidgetEnabled'=>false,'telegramBotUsername'=>null,'googleLabel'=>'Tiếp tục với Google'])
@if($googleEnabled || $telegramBotUsername)
<div class="auth-providers">
    @if($googleEnabled)<a class="btn btn-secondary auth-google w-full" href="{{ route('auth.google.redirect') }}" data-no-progress><x-provider-logo provider="google" /><span>{{ $googleLabel }}</span></a>@endif
    @if($telegramWidgetEnabled && $telegramBotUsername)
        <div class="auth-telegram" data-telegram-widget>
            <template data-telegram-widget-template><script async src="https://telegram.org/js/telegram-widget.js?22" data-telegram-login="{{ $telegramBotUsername }}" data-size="large" data-radius="6" data-auth-url="{{ route('auth.telegram.callback') }}"></script></template>
        </div>
    @endif
    @if($telegramBotUsername)
        <a class="btn btn-secondary w-full" href="https://t.me/{{ $telegramBotUsername }}" target="_blank" rel="noopener noreferrer"><x-provider-logo provider="telegram" /><span>{{ $telegramWidgetEnabled?'Mở Bot Telegram':'Tiếp tục với Telegram' }}</span></a>
        <p class="field-hint text-center">Mở Bot, gửi /web và xác nhận liên kết đăng nhập.</p>
    @endif
    <p class="auth-divider"><span>Hoặc dùng email</span></p>
</div>
@endif
