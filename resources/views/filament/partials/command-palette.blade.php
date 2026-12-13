@if (filament()->auth()->check())
    @php
        $commands = [];
        $keywordsByPath = [
            '/admin/withdrawals' => 'rút tiền withdraw tien',
            '/admin/cashback-orders' => 'hoàn tiền cashback don hang',
            '/admin/privacy-requests' => 'quyền riêng tư privacy',
            '/admin/manage-settings' => 'cài đặt settings cau hinh',
            '/admin/import-shopee-report' => 'import nhap lieu shopee bao cao',
        ];
        $icons = [];
        foreach (filament()->getNavigation() as $group) {
            foreach ($group->getItems() as $item) {
                foreach ([$item, ...$item->getChildItems()] as $entry) {
                    if ($entry->getUrl()) {
                        try {
                            $icon = $entry->getIcon();
                        } catch (\LogicException) {
                            $icon = null;
                        }
                        $iconName = match (true) {
                            $icon instanceof \Filament\Support\Contracts\ScalableIcon => $icon->getIconForSize(\Filament\Support\Enums\IconSize::Medium),
                            $icon instanceof \BackedEnum => (string) $icon->value,
                            is_string($icon) => $icon,
                            default => null,
                        };
                        if ($iconName && ! isset($icons[$iconName])) {
                            $icons[$iconName] = \Illuminate\Support\Facades\Blade::render('<x-filament::icon :icon="$icon" class="admin-command-row-icon" />', ['icon' => $iconName]);
                        }
                        $commands[] = [
                            'label' => (string) $entry->getLabel(),
                            'group' => (string) ($group->getLabel() ?? 'Tổng quan'),
                            'url' => $entry->getUrl(),
                            'icon' => $iconName,
                            'keywords' => $keywordsByPath[parse_url($entry->getUrl(), PHP_URL_PATH)] ?? '',
                            'badge' => $entry->getBadge(),
                        ];
                    }
                }
            }
        }
    @endphp
    <div class="admin-command" x-data="{
        entries: @js($commands), icons: @js($icons), query: '', selected: 0, recent: [], adminId: @js(auth('admin')->id()),
        // Recents keyed per admin in localStorage; legacy sessionStorage key discarded (no migration), client keying isolates admins — clear on logout is server-side (Filament logout).
        normalize(value) { return value.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd') },
        get results() {
            const words = this.normalize(this.query).trim().split(/\s+/).filter(Boolean)
            if (!words.length) {
                return [...this.entries].sort((a, b) => {
                    const rank = url => this.recent.includes(url) ? this.recent.indexOf(url) : 999
                    return rank(a.url) - rank(b.url)
                })
            }
            return this.entries.filter(entry => words.every(word => this.normalize(entry.label + ' ' + entry.group + ' ' + entry.url + ' ' + (entry.keywords || '')).includes(word)))
        },
        open() {
            if (this.$refs.dialog.open) return
            this.query = ''; this.selected = 0
            try { const stored = JSON.parse(localStorage.getItem('admin-command-recent:' + this.adminId) || '[]'); this.recent = Array.isArray(stored) ? stored : [] } catch { this.recent = [] }
            this.$refs.dialog.showModal()
            this.$nextTick(() => this.$refs.search.focus())
        },
        close() { if (this.$refs.dialog.open) this.$refs.dialog.close() },
        toggle() { this.$refs.dialog.open ? this.close() : this.open() },
        move(step) {
            const count = this.results.length
            if (!count) return
            this.selected = (this.selected + step + count) % count
            this.$nextTick(() => this.$refs.list.querySelector('[aria-selected=true]')?.scrollIntoView({ block: 'nearest' }))
        },
        jump(last) {
            const count = this.results.length
            if (!count) return
            this.selected = last ? count - 1 : 0
            this.$nextTick(() => this.$refs.list.querySelector('[aria-selected=true]')?.scrollIntoView({ block: 'nearest' }))
        },
        visit(entry) {
            if (!entry) return
            try { localStorage.setItem('admin-command-recent:' + this.adminId, JSON.stringify([entry.url, ...this.recent.filter(url => url !== entry.url)].slice(0, 5))) } catch {}
            this.close()
            window.location.assign(entry.url)
        }
    }" x-on:keydown.window="if (($event.ctrlKey || $event.metaKey) && $event.key.toLowerCase() === 'k') { $event.preventDefault(); toggle() }">
        <button type="button" class="admin-command-trigger" x-on:click="open()" aria-label="Tìm kiếm nhanh" aria-haspopup="dialog">
            <x-filament::icon icon="heroicon-o-magnifying-glass" class="admin-command-icon" />
            <span>Tìm kiếm nhanh</span><kbd>Ctrl K</kbd>
        </button>
        <dialog x-ref="dialog" class="admin-command-dialog" aria-label="Tìm kiếm nhanh trong quản trị" x-on:click.self="close()" x-on:close="$root.querySelector('.admin-command-trigger').focus()">
            <div class="admin-command-content">
                <div class="admin-command-search">
                    <x-filament::icon icon="heroicon-o-magnifying-glass" class="admin-command-icon" />
                    <input x-ref="search" x-model="query" x-on:input="selected = 0" x-on:keydown.down.prevent="move(1)" x-on:keydown.up.prevent="move(-1)" x-on:keydown.home.prevent="jump(false)" x-on:keydown.end.prevent="jump(true)" x-on:keydown.enter.prevent="visit(results[selected])" role="combobox" aria-autocomplete="list" aria-controls="admin-command-results" aria-expanded="true" x-bind:aria-activedescendant="results.length ? 'admin-command-result-' + selected : null" placeholder="Tìm trang, chức năng, cài đặt..." aria-label="Tìm trang, chức năng, cài đặt" autocomplete="off">
                    <button type="button" x-on:click="close()" aria-label="Đóng tìm kiếm"><kbd>Esc</kbd></button>
                </div>
                <div class="admin-command-list" x-ref="list" id="admin-command-results" role="listbox" aria-label="Kết quả tìm kiếm">
                    <div class="admin-command-caption" role="presentation" x-text="query.trim() ? 'Kết quả tìm kiếm' : 'Trang và chức năng'"></div>
                    <template x-for="(entry, index) in results" :key="index + ':' + entry.url">
                        <div class="admin-command-result" role="option" x-bind:id="'admin-command-result-' + index" x-bind:aria-selected="index === selected" x-on:mousemove="selected = index" x-on:click="visit(entry)">
                            <span class="admin-command-row-icon-wrap" x-html="entry.icon ? (icons[entry.icon] || '') : ''"></span>
                            <span x-text="entry.label"></span>
                            <span class="admin-command-badge" x-show="entry.badge" x-text="entry.badge"></span>
                            <small x-text="entry.group"></small>
                            <span aria-hidden="true">↵</span>
                        </div>
                    </template>
                    <div class="admin-command-empty" role="status" x-show="!results.length">Không tìm thấy kết quả.</div>
                </div>
                <div class="admin-command-footer"><kbd>↑</kbd><kbd>↓</kbd> Di chuyển <kbd>Home</kbd><kbd>End</kbd> Đầu/Cuối <kbd>Enter</kbd> Mở trang <kbd>Esc</kbd> Đóng</div>
            </div>
        </dialog>
    </div>
@endif
