<div class="shopee-admin-settings__telegram-groups">
    @if ($group === 'bot')
    <div class="shopee-admin-settings__telegram-group">
        <div class="shopee-admin-settings__telegram-group-title">Kiểm tra &amp; Menu lệnh</div>
        <div class="shopee-admin-settings__tools">
            <x-filament::button
                type="button"
                color="gray"
                size="sm"
                icon="heroicon-o-signal"
                wire:click="mountAction('confirmSettings', { operation: 'testTelegramBot' })"
                wire:loading.attr="disabled"
                wire:target="mountAction('confirmSettings', { operation: 'testTelegramBot' })"
            >
                Kiểm tra Bot &amp; Lấy Username
            </x-filament::button>
            <x-filament::button
                type="button"
                color="gray"
                size="sm"
                icon="heroicon-o-bars-3-bottom-left"
                wire:click="mountAction('confirmSettings', { operation: 'syncTelegramCommands' })"
                wire:loading.attr="disabled"
                wire:target="mountAction('confirmSettings', { operation: 'syncTelegramCommands' })"
            >
                Đồng bộ Menu lệnh
            </x-filament::button>
        </div>
    </div>

    @elseif ($group === 'webhook')
    <div class="shopee-admin-settings__telegram-group">
        <div class="shopee-admin-settings__telegram-group-title">Quản lý Webhook</div>
        <div class="shopee-admin-settings__tools">
            <x-filament::button
                type="button"
                color="info"
                size="sm"
                icon="heroicon-o-globe-alt"
                wire:click="mountAction('confirmSettings', { operation: 'registerTelegramWebhook' })"
                wire:loading.attr="disabled"
                wire:target="mountAction('confirmSettings', { operation: 'registerTelegramWebhook' })"
                title="Cần lưu cấu hình trước khi đăng ký"
            >
                Đăng ký Webhook (đã lưu)
            </x-filament::button>
            <x-filament::button
                type="button"
                color="gray"
                size="sm"
                icon="heroicon-o-information-circle"
                wire:click="mountAction('confirmSettings', { operation: 'checkTelegramWebhook' })"
                wire:loading.attr="disabled"
                wire:target="mountAction('confirmSettings', { operation: 'checkTelegramWebhook' })"
            >
                Trạng thái Webhook
            </x-filament::button>
            <x-filament::button
                type="button"
                color="danger"
                size="sm"
                outlined
                icon="heroicon-o-trash"
                wire:click="mountAction('confirmSettings', { operation: 'deleteTelegramWebhook' })"
                wire:loading.attr="disabled"
                wire:target="mountAction('confirmSettings', { operation: 'deleteTelegramWebhook' })"
            >
                Xóa Webhook (Polling)
            </x-filament::button>
        </div>
    </div>
    @endif
</div>
