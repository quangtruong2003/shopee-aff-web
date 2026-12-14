@props(['googleEnabled'=>false,'telegramWidgetEnabled'=>false,'telegramBotUsername'=>null,'googleLabel'=>'Tiếp tục với Google'])
@if($googleEnabled || $telegramBotUsername)
<div class="auth-providers">
    @if($googleEnabled)
        <a class="btn btn-secondary auth-google w-full" href="{{ route('auth.google.redirect') }}" data-no-progress><x-provider-logo provider="google" /><span>{{ $googleLabel }}</span></a>
    @endif
    @if($telegramBotUsername)
        @if($telegramWidgetEnabled)
            <div class="auth-telegram-options" data-telegram-options>
                <a class="btn btn-secondary auth-telegram-trigger w-full" data-telegram-trigger data-no-progress href="https://t.me/{{ $telegramBotUsername }}?start=web"><x-provider-logo provider="telegram" /><span>Tiếp tục với Telegram</span></a>
                <div class="auth-telegram-panel" data-telegram-panel hidden>
                    <div class="auth-telegram" data-telegram-widget>
                        <template data-telegram-widget-template><script async src="https://telegram.org/js/telegram-widget.js?22" data-telegram-login="{{ $telegramBotUsername }}" data-size="large" data-radius="4" data-auth-url="{{ route('auth.telegram.callback') }}"></script></template>
                        <p class="field-hint text-center" data-telegram-status role="status">Đang tải Telegram…</p>
                    </div>
                    <div data-telegram-fallback hidden>
                        <p class="field-hint text-center">Không tải được nút đăng nhập. Bạn vẫn có thể đăng nhập bằng Bot Telegram.</p>
                        <a class="btn btn-secondary w-full" href="https://t.me/{{ $telegramBotUsername }}?start=web" data-no-progress><x-provider-logo provider="telegram" /> Mở Bot Telegram</a>
                    </div>
                </div>
            </div>
        @else
            <a class="btn btn-secondary auth-telegram-trigger w-full" href="https://t.me/{{ $telegramBotUsername }}?start=web" data-no-progress><x-provider-logo provider="telegram" /><span>Tiếp tục với Telegram</span></a>
        @endif
    @endif
    <p class="auth-divider"><span>Hoặc dùng email</span></p>
</div>
@endif
