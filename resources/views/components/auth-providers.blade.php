@props(['googleEnabled'=>false,'telegramWidgetEnabled'=>false,'telegramBotUsername'=>null,'telegramBotId'=>null,'googleLabel'=>'Tiếp tục với Google'])
@if($googleEnabled || $telegramBotUsername)
<div class="auth-providers">
    @if($googleEnabled)
        <a class="btn btn-secondary auth-google w-full" href="{{ route('auth.google.redirect') }}" data-no-progress><x-provider-logo provider="google" /><span>{{ $googleLabel }}</span></a>
    @endif
    @if($telegramBotUsername)
        <div class="auth-telegram-options" data-telegram-options>
            <a class="btn btn-secondary auth-telegram-trigger w-full" data-no-progress
                href="https://t.me/{{ $telegramBotUsername }}?start=web"
                @if($telegramWidgetEnabled && $telegramBotId)
                    data-telegram-trigger data-telegram-bot-id="{{ $telegramBotId }}" data-telegram-callback="{{ route('auth.telegram.callback') }}"
                @endif
            ><x-provider-logo provider="telegram" /><span>Tiếp tục với Telegram</span></a>
            <p class="field-hint text-center auth-telegram-status" data-telegram-status role="status" hidden></p>
        </div>
    @endif
    <p class="auth-divider"><span>Hoặc dùng email</span></p>
</div>
@endif
