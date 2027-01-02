<x-filament-panels::page>
    <div @class(['shopee-admin-settings', 'shopee-admin-settings--referral' => $section === 'referral', 'shopee-admin-settings--telegram' => $section === 'telegram', 'shopee-admin-settings--google' => $section === 'google'])>
        @if (! empty($sectionStatusBanner))
            <div class="shopee-admin-settings__status shopee-admin-settings__status--{{ $sectionStatusBanner['tone'] ?? 'neutral' }}" role="status">
                <div class="shopee-admin-settings__status-header">
                    <strong>{{ $sectionStatusBanner['title'] }}</strong>
                    @if (! empty($sectionStatusBanner['meta']))
                        <span class="shopee-admin-settings__time">{{ $sectionStatusBanner['meta'] }}</span>
                    @endif
                </div>
                @if ($section === 'shopee' && ($sectionStatusBanner['compactDetail'] ?? false))
                    <details class="shopee-admin-settings__telemetry">
                        <summary>
                            <x-filament::icon icon="heroicon-m-chevron-right" class="shopee-admin-settings__telemetry-chevron" aria-hidden="true" />
                            <span>Chi tiết đồng bộ</span>
                        </summary>
                        <div>{{ $sectionStatusBanner['detail'] }}</div>
                        @if ($lastReconciledAt)
                            <div><strong>Lần đối soát báo cáo Shopee gần nhất:</strong> {{ $lastReconciledAt }}</div>
                        @endif
                    </details>
                @else
                    @if (! empty($sectionStatusBanner['detail']))
                        <div @if (in_array($section, ['telegram', 'google'], true)) class="shopee-admin-settings__status-detail" @endif>{{ $sectionStatusBanner['detail'] }}</div>
                    @endif
                    @if ($section === 'shopee' && $lastReconciledAt)
                        <div><strong>Lần đối soát báo cáo Shopee gần nhất:</strong> {{ $lastReconciledAt }}</div>
                    @endif
                @endif
                @if (! empty($sectionStatusBanner['error']))
                    <div class="shopee-admin-settings__error">{{ $sectionStatusBanner['error'] }}</div>
                @endif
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

        @if (in_array($section, ['referral', 'shopee', 'storefront', 'security'], true))
            <nav class="shopee-settings-jump" aria-label="Đi nhanh trong mục cài đặt">
                <label class="fi-sr-only" for="shopee-settings-group">Tới nhóm trường</label>
                <select
                    id="shopee-settings-group"
                    x-data
                    x-on:change="
                        const heading = document.getElementById($el.value);
                        if (heading) {
                            heading.setAttribute('tabindex', '-1');
                            heading.focus({ preventScroll: true });
                            heading.scrollIntoView({ block: 'start', behavior: 'instant' });
                        }
                        $el.selectedIndex = 0;
                    "
                >
                    <option value="" disabled selected>Tới nhóm trường…</option>
                    @foreach ($this->form->getComponents() as $group)
                        @if ($group instanceof \Filament\Schemas\Components\Section && filled($group->getId()))
                            <option value="{{ $group->getId() }}-heading">{{ $group->getHeading() }}</option>
                        @endif
                    @endforeach
                </select>
            </nav>
        @endif

        <form
            wire:submit="requestSave"
            class="shopee-admin-settings__form"
            data-admin-loading-ready="settings"
            data-nullable-text-fields="{{ json_encode($this->getNullableTextFields(), JSON_THROW_ON_ERROR) }}"
            data-blank-keep-secret-fields="{{ json_encode($this->getBlankKeepSecretFields(), JSON_THROW_ON_ERROR) }}"
            x-data="{
                baseline: '',
                saveDockAvailable: false,
                cleanupSaveDock: null,
                get dirty() {
                    if (!this.baseline) return false
                    const current = JSON.stringify(this.$wire.data)
                    if (current === this.baseline) return false
                    const baseline = JSON.parse(this.baseline)
                    const draft = JSON.parse(current)
                    const fields = this.$el.closest('form').dataset
                    for (const field of [
                        ...JSON.parse(fields.nullableTextFields),
                        ...JSON.parse(fields.blankKeepSecretFields),
                    ]) {
                        if (baseline[field] === null && draft[field] === '') baseline[field] = ''
                        if (baseline[field] === '' && draft[field] === null) baseline[field] = null
                    }
                    for (const input of this.$el.closest('form').querySelectorAll('input[type=number]')) {
                        const model = Array.from(input.attributes).find(a => a.name === 'wire:model' || a.name.startsWith('wire:model.'))?.value
                        if (!model?.startsWith('data.')) continue
                        const path = model.slice(5).split('.')
                        const key = path.pop()
                        const parentAt = data => path.reduce((node, part) => node?.[part], data)
                        const saved = parentAt(baseline)
                        const value = parentAt(draft)?.[key]
                        if (typeof saved?.[key] === 'number' && value === String(saved[key])) saved[key] = value
                    }
                    return JSON.stringify(baseline) !== current
                },
                init() {
                    this.baseline = JSON.stringify(this.$wire.data)
                    this.$nextTick(() => {
                        const dock = this.$el.querySelector('.shopee-admin-settings__actions-right')
                        if (!dock?.isConnected) return
                        const viewport = window.visualViewport
                        const sync = () => {
                            const height = viewport?.height ?? window.innerHeight
                            this.saveDockAvailable = window.matchMedia('(max-width: 1023px)').matches
                                && height >= 480
                                && height >= window.innerHeight - 120
                                && (viewport?.scale ?? 1) <= 1.01
                                && Math.abs(viewport?.offsetTop ?? 0) <= 8
                            this.$el.style.setProperty('--settings-save-dock-space', (dock.offsetHeight + 16) + 'px')
                            this.$nextTick(() => this.keepFocusedControlVisible())
                        }
                        const observer = new ResizeObserver(sync)
                        observer.observe(dock)
                        window.addEventListener('resize', sync)
                        viewport?.addEventListener('resize', sync)
                        this.cleanupSaveDock = () => {
                            observer.disconnect()
                            window.removeEventListener('resize', sync)
                            viewport?.removeEventListener('resize', sync)
                        }
                        sync()
                    })
                },
                destroy() { this.cleanupSaveDock?.() },
                keepFocusedControlVisible() {
                    if (!this.dirty || !this.saveDockAvailable) return
                    const active = document.activeElement
                    if (!active || !this.$el.contains(active) || active.closest('.shopee-admin-settings__actions, [aria-modal=true]')) return
                    if (!active.matches('input, select, textarea, button, [role=combobox], [role=switch], [contenteditable=true]')) return
                    const dock = this.$el.querySelector('.shopee-admin-settings__actions-right')
                    const edge = dock?.getBoundingClientRect()
                    if (!edge || edge.top >= window.innerHeight) return
                    const field = active.getBoundingClientRect()
                    if (field.top < window.innerHeight && field.bottom > 0 && field.bottom + 12 > edge.top) {
                        window.scrollBy({ top: field.bottom + 12 - edge.top, behavior: 'instant' })
                    }
                },
                focusDomainError(event) {
                    let owner = this.$el
                    while (owner && !owner.hasAttribute('wire:id')) owner = owner.parentElement
                    if (event.detail.livewireId !== owner?.getAttribute('wire:id')) return
                    this.$nextTick(() => {
                        // Filament first expands the invalid field's schema and scrolls after 200ms.
                        // Focus the real control once that native reveal has completed.
                        setTimeout(() => {
                            const error = this.$el.querySelector('[data-validation-error]')
                            if (!error?.isConnected) return
                            const wrapper = error.closest('[data-field-wrapper]')
                            const control = wrapper?.querySelector(':is(input, select, textarea, button, [role=switch], [role=combobox])[aria-invalid=true]:not([disabled])')
                                || wrapper?.querySelector('[role=switch]:not([disabled]), input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled]), [role=combobox]:not([aria-disabled=true])')
                            const target = control?.getClientRects().length ? control : error
                            if (!target.matches('button,input,select,textarea,[tabindex]')) target.tabIndex = -1
                            target.focus({ preventScroll: true })
                            target.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' })
                            this.$nextTick(() => this.keepFocusedControlVisible())
                        }, 250)
                    })
                },
                permitNavigation(event) {
                    if (event.defaultPrevented || !this.dirty) return
                    if (this.$el.dataset.approvedTraversal === String(event.detail?.url)) {
                        delete this.$el.dataset.approvedTraversal
                        return
                    }
                    if (!window.confirm('Rời trang và bỏ các thay đổi chưa lưu?')) event.preventDefault()
                }
            }"
            x-bind:data-unsaved="dirty ? 'true' : 'false'"
            x-bind:data-save-dock="dirty && saveDockAvailable ? 'true' : 'false'"
            x-effect="if (dirty) $nextTick(() => keepFocusedControlVisible())"
            x-on:focusin="$nextTick(() => keepFocusedControlVisible())"
            x-on:livewire:navigate.document.capture="permitNavigation($event)"
            x-on:beforeunload.window="if (dirty) { $event.preventDefault(); $event.returnValue = '' }"
            x-on:settings-saved.window="$nextTick(() => baseline = JSON.stringify($wire.data))"
            x-on:settings-domain-validation-error.window="focusDomainError($event)"
            x-on:submit.capture="if (!dirty) { $event.preventDefault(); $event.stopImmediatePropagation() }"
        >
            {{ $this->form }}

            <div class="shopee-admin-settings__actions" data-settings-command>
                <div class="shopee-admin-settings__actions-left">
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
                    <span x-show="dirty" x-cloak class="shopee-admin-settings__dirty-pill" role="status" aria-live="polite">
                        <span class="settings-save-status-full">Có thay đổi chưa lưu</span>
                        <span class="settings-save-status-short">Chưa lưu</span>
                    </span>
                    <span x-show="!dirty" class="shopee-admin-settings__saved-pill">
                        <span class="settings-save-status-full">Đang hiển thị cấu hình hiện tại</span>
                        <span class="settings-save-status-short">Đang dùng</span>
                    </span>
                    <x-filament::button
                        type="button"
                        size="lg"
                        icon="heroicon-o-check-circle"
                        :loading-indicator="false"
                        wire:click="requestSave"
                        x-bind:disabled="!dirty"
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
