<x-filament-panels::page>
    <div class="shopee-admin-settings">
        @if (! empty($sectionStatusBanner))
            <div class="shopee-admin-settings__status shopee-admin-settings__status--{{ $sectionStatusBanner['tone'] ?? 'neutral' }}" role="status">
                <div class="shopee-admin-settings__status-header">
                    <strong>{{ $sectionStatusBanner['title'] }}</strong>
                    @if (! empty($sectionStatusBanner['meta']))
                        <span class="shopee-admin-settings__time">{{ $sectionStatusBanner['meta'] }}</span>
                    @endif
                </div>
                @if (! empty($sectionStatusBanner['detail']))
                    <div>{{ $sectionStatusBanner['detail'] }}</div>
                @endif
                @if (! empty($sectionStatusBanner['error']))
                    <div class="shopee-admin-settings__error">{{ $sectionStatusBanner['error'] }}</div>
                @endif
                @if (! empty($sectionStatusBanner['fix_field']))
                    <a href="#{{ $sectionStatusBanner['fix_field'] }}" class="shopee-admin-settings__fix">Điền thông tin ngay ↓</a>
                @endif
            </div>
        @endif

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

        <div
            wire:loading.delay.short.flex
            wire:target="callMountedAction"
            class="admin-shimmer--card admin-skel-status-banner admin-skel-region"
            role="status"
            aria-busy="true"
            aria-label="Đang đồng bộ cấu hình hệ thống"
        >
            <span class="fi-sr-only">Đang xử lý và cập nhật cấu hình…</span>
            <div class="admin-shimmer" style="width: 14rem; height: 0.9rem;"></div>
            <div class="admin-shimmer" style="width: min(26rem, 85%); height: 0.78rem;"></div>
        </div>

        <form
            wire:submit="requestSave"
            class="shopee-admin-settings__form"
            x-data="{
                dirty: false,
                saveState: 'idle',
                savedMessage: '',
                observer: null,
                saveAttempted: false,
                init() {
                    this.observer = new MutationObserver(() => {
                        if (this.saveAttempted) this.revealFirstError();
                    });
                    this.observer.observe(this.$el, { childList: true, subtree: true });
                },
                destroy() { this.observer?.disconnect(); },
                prepareSave() {
                    this.saveAttempted = true;
                    this.$nextTick(() => this.revealFirstError());
                },
                revealFirstError() {
                    const error = this.$el.querySelector('[data-validation-error], .fi-fo-field-wrp-error-message');
                    if (!error) return;
                    this.saveAttempted = false;
                    const field = error.closest('.fi-fo-field-wrp') || error.closest('[data-field-wrapper]');
                    const details = error.closest('details');
                    if (details && !details.open) details.open = true;
                    const collapsedHeader = error.closest('.fi-section')?.querySelector('.fi-section-collapse-btn[aria-expanded=false]');
                    const reveal = () => {
                        const wrapper = field || error;
                        wrapper.scrollIntoView({ block: 'center', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
                        const control = field?.querySelector('input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled])');
                        if (control) control.focus({ preventScroll: true });
                    };
                    if (collapsedHeader) {
                        collapsedHeader.click();
                        window.setTimeout(reveal, 120);
                    } else {
                        reveal();
                    }
                },
            }"
            x-on:input.capture="dirty = true; saveState = 'idle'"
            x-on:change.capture="dirty = true; saveState = 'idle'"
            x-on:settings-saved.window="dirty = false; saveAttempted = false; saveState = 'saved'; savedMessage = $event.detail?.message || 'Đã lưu thay đổi';"
        >
            {{ $this->form }}

            <div class="shopee-admin-settings__actions">
                <div class="shopee-admin-settings__actions-left">
                    <span x-show="dirty" x-cloak class="shopee-admin-settings__dirty-pill" role="status" aria-live="polite">
                        Có thay đổi chưa lưu
                    </span>
                    <span x-show="!dirty && saveState === 'saved'" x-cloak class="shopee-admin-settings__saved-pill" role="status" aria-live="polite">
                        <span x-text="savedMessage || 'Đã lưu thay đổi'"></span>
                    </span>
                    <span x-show="!dirty && saveState !== 'saved'" class="shopee-admin-settings__saved-pill">
                        Không có thay đổi chưa lưu
                    </span>
                    <span
                        wire:loading.flex
                        wire:target="requestSave,save,confirmSettings"
                        class="shopee-admin-settings__dirty-pill"
                        role="status"
                    >
                        Đang kiểm tra &amp; lưu…
                    </span>
                    <x-filament::button
                        type="button"
                        color="gray"
                        size="sm"
                        outlined
                        icon="heroicon-o-arrow-uturn-left"
                        wire:click="mountAction('resetSectionDefaults')"
                        wire:loading.attr="disabled"
                        wire:target="mountAction('resetSectionDefaults')"
                    >
                        Khôi phục mặc định mục này
                    </x-filament::button>
                </div>

                <div class="shopee-admin-settings__actions-right">
                    <x-filament::button
                        type="button"
                        size="lg"
                        icon="heroicon-o-check-circle"
                        :loading-indicator="false"
                        x-on:click="prepareSave()"
                        wire:click="requestSave"
                        wire:loading.attr="disabled"
                        wire:target="requestSave"
                    >
                        <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="requestSave">
                            <span class="admin-btn-inline__label">Lưu cài đặt</span>
                            <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                        </span>
                    </x-filament::button>
                </div>
            </div>
        </form>
    </div>
</x-filament-panels::page>
