<x-filament-panels::page>
    <div class="shopee-admin-settings" x-data x-init="$nextTick(() => { if ($store.sidebar.groupIsCollapsed('Cài đặt hệ thống')) $store.sidebar.toggleCollapsedGroup('Cài đặt hệ thống') })">
        @if ($section === 'shopee' && $lastReconciledAt)
            <div class="shopee-admin-settings__status shopee-admin-settings__status--success" role="status">
                <span><strong>Lần đối soát báo cáo Shopee gần nhất:</strong> {{ $lastReconciledAt }}</span>
            </div>
        @endif

        @if ($section === 'telegram' && $telegramStatus)
            <div class="shopee-admin-settings__status shopee-admin-settings__status--neutral" role="status">
                <div class="shopee-admin-settings__status-header">
                    <strong>Trạng thái Bot Telegram</strong>
                    <span class="shopee-admin-settings__time">Kiểm tra lúc {{ $telegramStatus['checked_at'] ?? '' }}</span>
                </div>
                @if (! empty($telegramStatus['bot_name']))
                    <div>Bot: <strong>{{ $telegramStatus['bot_name'] }}</strong> {{ $telegramStatus['bot_username'] ?? '' }} (ID: <code>{{ $telegramStatus['bot_id'] ?? '-' }}</code>)</div>
                @endif
                @if (! empty($telegramStatus['webhook_url']))
                    <div>Webhook: <code>{{ $telegramStatus['webhook_url'] }}</code> · Tin chờ xử lý: <strong>{{ $telegramStatus['pending_update_count'] ?? 0 }}</strong></div>
                @endif
                @if (! empty($telegramStatus['last_error_message']))
                    <div class="shopee-admin-settings__error">Lỗi Telegram gần nhất: {{ $telegramStatus['last_error_message'] }}</div>
                @endif
            </div>
        @endif


        @if ($section === 'email' && ($probe = $this->resendProbeOutcome()))
            <div class="shopee-admin-settings__status {{ $probe['status'] === 'success' ? 'shopee-admin-settings__status--success' : 'shopee-admin-settings__status--neutral' }}" role="status">
                <strong>{{ $probe['credential_label'] }}: {{ $probe['message'] }}</strong>
                <span>Kiểm tra lúc {{ $probe['checked_at'] }}</span>
            </div>
        @endif

        <form wire:submit="mountAction('confirmSettings', { operation: 'save' })" class="shopee-admin-settings__form">
            {{ $this->form }}

            <div class="shopee-admin-settings__actions">
                @if ($section === 'email')
                    <x-filament::button type="button" size="lg" color="gray" icon="heroicon-o-signal" wire:click="mountAction('confirmSettings', { operation: 'testResendEmail' })" wire:loading.attr="disabled" wire:target="mountAction,callMountedAction">
                        Kiểm tra gửi email
                    </x-filament::button>
                @endif

                <x-filament::button type="button" size="lg" icon="heroicon-o-check-circle" wire:click="mountAction('confirmSettings', { operation: 'save' })" wire:loading.attr="disabled" wire:target="mountAction,callMountedAction">
                    Lưu cài đặt
                </x-filament::button>
            </div>
        </form>
    </div>
</x-filament-panels::page>
