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
                        @if (! empty($dataApiStatus['is_xtra']))
                            · <strong>⚡ Xtra</strong>
                        @endif
                    </div>
                    @if (! empty($dataApiStatus['commission_rate']) || ! empty($dataApiStatus['category_name']))
                        <div>
                            @if (! empty($dataApiStatus['commission_rate']))
                                Hoa hồng: <strong>{{ $dataApiStatus['commission_rate'] }}%</strong>
                                @if (! empty($dataApiStatus['seller_rate_percent']) || ! empty($dataApiStatus['shopee_rate_percent']))
                                    (Shop {{ $dataApiStatus['seller_rate_percent'] ?? 0 }}% + Sàn {{ $dataApiStatus['shopee_rate_percent'] ?? 0 }}%)
                                @endif
                            @endif
                            @if (! empty($dataApiStatus['category_name']))
                                · Danh mục: <strong>{{ $dataApiStatus['category_name'] }}</strong>
                            @endif
                            @if (! empty($dataApiStatus['data_source']))
                                · Nguồn: <code>{{ $dataApiStatus['data_source'] }}</code>
                            @endif
                        </div>
                    @endif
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
                    <x-filament::button type="button" color="gray" size="sm" icon="heroicon-o-signal" wire:click="testTelegramBot" wire:loading.attr="disabled" wire:target="testTelegramBot">
                        Kiểm tra Bot &amp; Lấy Username
                    </x-filament::button>
                    <x-filament::button type="button" color="gray" size="sm" icon="heroicon-o-bars-3-bottom-left" wire:click="syncTelegramCommands" wire:loading.attr="disabled" wire:target="syncTelegramCommands">
                        Đồng bộ Menu lệnh
                    </x-filament::button>
                    <x-filament::button type="button" color="info" size="sm" icon="heroicon-o-globe-alt" wire:click="registerTelegramWebhook" wire:loading.attr="disabled" wire:target="registerTelegramWebhook">
                        Đăng ký Webhook
                    </x-filament::button>
                    <x-filament::button type="button" color="gray" size="sm" icon="heroicon-o-information-circle" wire:click="checkTelegramWebhook" wire:loading.attr="disabled" wire:target="checkTelegramWebhook">
                        Trạng thái Webhook
                    </x-filament::button>
                    <x-filament::button type="button" color="danger" size="sm" outlined icon="heroicon-o-trash" wire:click="deleteTelegramWebhook" wire:loading.attr="disabled" wire:target="deleteTelegramWebhook">
                        Xóa Webhook (Polling)
                    </x-filament::button>
                </div>

                <x-filament::button type="submit" size="lg" icon="heroicon-o-check-circle" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">Lưu cài đặt</span>
                    <span wire:loading wire:target="save" aria-live="polite">Đang lưu cài đặt…</span>
                </x-filament::button>
            </div>
        </form>
    </div>
</x-filament-panels::page>
