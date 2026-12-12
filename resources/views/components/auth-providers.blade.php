@props(['googleEnabled'=>false,'telegramWidgetEnabled'=>false,'telegramBotUsername'=>null,'googleLabel'=>'Tiếp tục với Google'])
@if($googleEnabled || $telegramBotUsername)
<div class="auth-providers">
    @if($googleEnabled)
        <a class="btn btn-secondary auth-google w-full" href="{{ route('auth.google.redirect') }}" data-no-progress><x-provider-logo provider="google" /><span>{{ $googleLabel }}</span></a>
    @endif
    @if($telegramBotUsername)
        @if($telegramWidgetEnabled)
            <details class="auth-telegram-options" data-telegram-options>
                <summary class="btn btn-secondary auth-telegram-trigger w-full"><x-provider-logo provider="telegram" /><span>Tiếp tục với Telegram</span></summary>
                <div class="auth-telegram-panel">
                    <p class="field-hint text-center">Xác thực qua Telegram để tiếp tục.</p>
                    <div class="auth-telegram" data-telegram-widget>
                        <template data-telegram-widget-template><script async src="https://telegram.org/js/telegram-widget.js?22" data-telegram-login="{{ $telegramBotUsername }}" data-size="large" data-radius="4" data-auth-url="{{ route('auth.telegram.callback') }}"></script></template>
                        <p class="field-hint text-center" data-telegram-status role="status" hidden></p>
                    </div>
                    <p class="field-hint text-center">Không đăng nhập được? <a class="text-link" href="https://t.me/{{ $telegramBotUsername }}" target="_blank" rel="noopener noreferrer">Mở Bot Telegram</a> và gửi /web.</p>
                </div>
            </details>
        @else
            <a class="btn btn-secondary auth-telegram-trigger w-full" href="https://t.me/{{ $telegramBotUsername }}" target="_blank" rel="noopener noreferrer"><x-provider-logo provider="telegram" /><span>Tiếp tục với Telegram</span></a>
            <p class="field-hint text-center">Mở Bot, gửi /web và xác nhận liên kết đăng nhập.</p>
        @endif
    @endif
    <p class="auth-divider"><span>Hoặc dùng email</span></p>
</div>
@endif
