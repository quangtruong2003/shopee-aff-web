<x-filament-panels::page>
    <div class="shopee-admin-settings">
        @if ($lastReconciledAt)
            <div class="shopee-admin-settings__status shopee-admin-settings__status--success" role="status">
                <span><strong>Lần đối soát báo cáo Shopee gần nhất:</strong> {{ $lastReconciledAt }}</span>
            </div>
        @endif

        @if ($telegramStatus)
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

        @if ($dataApiStatus)
            <div @class([
                'shopee-admin-settings__status',
                'shopee-admin-settings__status--success' => ! empty($dataApiStatus['ok']),
                'shopee-admin-settings__status--error' => empty($dataApiStatus['ok']),
            ]) role="status">
                <div class="shopee-admin-settings__status-header">
                    <strong>Trạng thái Shopee Product Data API</strong>
                    <span class="shopee-admin-settings__time">Kiểm tra lúc {{ $dataApiStatus['checked_at'] ?? '' }}</span>
                </div>
                @if (! empty($dataApiStatus['ok']))
                    <div>Sản phẩm thử nghiệm: <strong>{{ $dataApiStatus['product_name'] ?? '-' }}</strong>
                        @if (! empty($dataApiStatus['price_formatted']))
                            · Giá: <strong>{{ $dataApiStatus['price_formatted'] }}</strong>
                        @endif
                        @if (! empty($dataApiStatus['rating']))
                            · ★ {{ number_format((float) $dataApiStatus['rating'], 1) }}
                        @endif
                    </div>
                    <div>Endpoint: <code>{{ $dataApiStatus['endpoint'] ?? '' }}</code></div>
                @else
                    <div class="shopee-admin-settings__error">Lỗi: {{ $dataApiStatus['error'] ?? 'Không kết nối được API.' }}</div>
                @endif
            </div>
        @endif

        <form wire:submit="save" class="shopee-admin-settings__form">
            {{ $this->form }}

            <div class="shopee-admin-settings__actions">
                <div class="shopee-admin-settings__tools">
                    <x-filament::button type="button" color="gray" size="sm" icon="heroicon-o-signal" wire:click="testTelegramBot">
                        Kiểm tra Bot &amp; Lấy Username
                    </x-filament::button>
                    <x-filament::button type="button" color="gray" size="sm" icon="heroicon-o-bars-3-bottom-left" wire:click="syncTelegramCommands">
                        Đồng bộ Menu lệnh
                    </x-filament::button>
                    <x-filament::button type="button" color="info" size="sm" icon="heroicon-o-globe-alt" wire:click="registerTelegramWebhook">
                        Đăng ký Webhook
                    </x-filament::button>
                    <x-filament::button type="button" color="gray" size="sm" icon="heroicon-o-information-circle" wire:click="checkTelegramWebhook">
                        Trạng thái Webhook
                    </x-filament::button>
                    <x-filament::button type="button" color="danger" size="sm" outlined icon="heroicon-o-trash" wire:click="deleteTelegramWebhook">
                        Xóa Webhook (Polling)
                    </x-filament::button>
                    <x-filament::button type="button" color="success" size="sm" outlined icon="heroicon-o-shopping-bag" wire:click="testShopeeDataApi">
                        Kiểm tra Data API sản phẩm
                    </x-filament::button>
                </div>

                <x-filament::button type="submit" size="lg" icon="heroicon-o-check-circle">
                    Lưu cài đặt
                </x-filament::button>
            </div>
        </form>
    </div>
</x-filament-panels::page>
