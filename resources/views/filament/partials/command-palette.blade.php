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
        records: [], recordGroups: [], recordsLoading: false, recordsError: false,
        searchUrl: @js(route('filament.admin.palette.search')), debounceTimer: null, fetchSeq: 0, activeFetch: null,
        // Recents keyed per admin in localStorage; legacy sessionStorage key discarded (no migration), client keying isolates admins — clear on logout is server-side (Filament logout).
        normalize(value) { return value.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd') },
        get results() {
            const words = this.normalize(this.query).trim().split(/\s+/).filter(Boolean)
            if (!words.length) {
                const recentItems = this.recent.map(recent => {
                    const localNav = recent.kind === 'record' ? null : this.entries.find(entry => entry.url === recent.url)
                    const base = recent.kind === 'record'
                        ? { kind: 'record', label: recent.label || '', url: recent.url, group: this.typeLabel(recent.type), icon: null, badge: null, type: recent.type || '' }
                        : localNav || { kind: 'nav', label: recent.label || '', url: recent.url, group: recent.group || '', icon: null, badge: null }
                    return { ...base, kind: base.kind || 'nav', section: 'Đã xem gần đây' }
                })
                const recentUrls = new Set(recentItems.map(item => item.url))
                return [...recentItems, ...this.entries.filter(entry => !recentUrls.has(entry.url)).map(entry => ({ ...entry, kind: 'nav', section: entry.group }))]
            }
            const nav = this.entries.filter(entry => words.every(word => this.normalize(entry.label + ' ' + entry.group + ' ' + entry.url + ' ' + (entry.keywords || '')).includes(word)))
                .map(entry => ({ ...entry, kind: 'nav', section: entry.group }))
            return [...nav, ...this.records.map(record => ({ ...record, kind: 'record', label: record.title, group: this.typeLabel(record.type), section: this.typeLabel(record.type) }))]
        },
        typeLabel(type) {
            return ({ cashback_order: 'Đơn hoàn tiền', user: 'Thành viên', withdrawal: 'Lệnh rút', wallet_transaction: 'Giao dịch ví' })[type] || 'Kết quả'
        },
        clampSelection() {
            const count = this.results.length
            this.selected = count ? Math.max(0, Math.min(this.selected, count - 1)) : 0
        },
        scheduleSearch() {
            // Records only for queries the endpoint can answer; clearing cancels in-flight work.
            clearTimeout(this.debounceTimer)
            this.activeFetch?.abort()
            this.fetchSeq++
            this.records = []; this.recordGroups = []; this.recordsError = false
            const query = this.query.trim()
            const numeric = /^-?\d+(\.\d+)?$/.test(query)
            if (this.normalize(query).length < 2 && !numeric) { this.recordsLoading = false; return }
            this.recordsLoading = true
            this.debounceTimer = setTimeout(() => this.searchRecords(query), 250)
        },
        async searchRecords(query) {
            const seq = ++this.fetchSeq
            const controller = new AbortController()
            this.activeFetch = controller
            try {
                const response = await fetch(this.searchUrl, {
                    method: 'POST', credentials: 'same-origin', signal: controller.signal,
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': @js(csrf_token()) },
                    body: JSON.stringify({ query }),
                })
                // Redirected (expired session) or non-JSON bodies must not be trusted as results.
                const data = response.redirected ? null : await response.json().catch(() => null)
                if (seq !== this.fetchSeq || controller.signal.aborted) return
                if (!response.ok || !data || !Array.isArray(data.results)) throw new Error('search failed')
                this.records = data.results.filter(record => record && typeof record.url === 'string' && record.url)
                const groups = []
                this.records.forEach(record => { const label = this.typeLabel(record.type); if (!groups.includes(label)) groups.push(label) })
                this.recordGroups = groups
                this.recordsError = false
            } catch (error) {
                if (seq !== this.fetchSeq || controller.signal.aborted || error?.name === 'AbortError') return
                this.records = []; this.recordGroups = []; this.recordsError = true
            } finally {
                if (seq === this.fetchSeq) { this.recordsLoading = false; this.clampSelection() }
            }
        },
        open() {
            if (this.$refs.dialog.open) return
            this.query = ''; this.selected = 0
            clearTimeout(this.debounceTimer); this.activeFetch?.abort(); this.fetchSeq++
            this.records = []; this.recordGroups = []; this.recordsLoading = false; this.recordsError = false
            try {
                const stored = JSON.parse(localStorage.getItem('admin-command-recent:' + this.adminId) || '[]')
                // ponytail: legacy recents were bare URL strings — upgrade loses label/group, nav fallback renders URL label; upgrade path: drop string branch once all admins visited post-deploy.
                this.recent = (Array.isArray(stored) ? stored : []).filter(item => (typeof item === 'string' && item) || (item && typeof item === 'object' && typeof item.url === 'string' && item.url))
                    .map(item => typeof item === 'string' ? { kind: 'nav', label: item, url: item } : item).slice(0, 5)
            } catch { this.recent = [] }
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
            if (!entry || typeof entry.url !== 'string' || !entry.url) return
            const recent = entry.kind === 'record'
                ? { kind: 'record', label: entry.label || entry.title || '', url: entry.url, type: entry.type || '' }
                : { kind: 'nav', label: entry.label || '', url: entry.url, group: entry.group || '' }
            try { localStorage.setItem('admin-command-recent:' + this.adminId, JSON.stringify([recent, ...this.recent.filter(item => item.url !== entry.url)].slice(0, 5))) } catch {}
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
                    <input x-ref="search" x-model="query" x-on:input="selected = 0; scheduleSearch()" x-on:keydown.down.prevent="move(1)" x-on:keydown.up.prevent="move(-1)" x-on:keydown.home.prevent="jump(false)" x-on:keydown.end.prevent="jump(true)" x-on:keydown.enter.prevent="visit(results[selected])" role="combobox" aria-autocomplete="list" aria-controls="admin-command-results" aria-expanded="true" x-bind:aria-activedescendant="results.length ? 'admin-command-result-' + selected : null" placeholder="Tìm trang, chức năng, cài đặt..." aria-label="Tìm trang, chức năng, cài đặt" autocomplete="off">
                    <button type="button" x-on:click="close()" aria-label="Đóng tìm kiếm"><kbd>Esc</kbd></button>
                </div>
                <div class="admin-command-list" x-ref="list" id="admin-command-results" role="listbox" aria-label="Kết quả tìm kiếm">
                    <template x-for="(entry, index) in results" :key="index + ':' + entry.kind + ':' + entry.url">
                        <div>
                            {{-- ponytail: header-on-section-change replaces grouped x-for; indexOf on getter results always -1 (fresh spread objects). --}}
                            <div class="admin-command-section" role="presentation" x-show="index === 0 || results[index - 1].section !== entry.section" x-text="entry.section"></div>
                            <div class="admin-command-result" :class="{ 'admin-command-record': entry.kind === 'record' }" role="option" x-bind:id="'admin-command-result-' + index" x-bind:aria-selected="index === selected" x-on:mousemove="selected = index" x-on:click="visit(entry)">
                                <span class="admin-command-row-icon-wrap" x-html="entry.icon ? (icons[entry.icon] || '') : ''"></span>
                                <span class="admin-command-row-main">
                                    <span x-text="entry.label"></span>
                                    <small class="admin-command-row-sub" x-show="entry.kind === 'record' && entry.subtitle" x-text="entry.subtitle"></small>
                                </span>
                                <span class="admin-command-badge" x-show="entry.badge || (entry.kind === 'record' && entry.status)" x-text="entry.badge || entry.status"></span>
                                <small x-show="entry.kind !== 'record'" x-text="entry.group"></small>
                                <span aria-hidden="true">↵</span>
                            </div>
                        </div>
                    </template>
                    <div class="admin-command-empty" role="status" x-show="recordsLoading">Đang tìm…</div>
                    <div class="admin-command-empty" role="alert" x-show="recordsError">Không tải được kết quả tìm kiếm.</div>
                    <div class="admin-command-empty" role="status" x-show="!results.length && !recordsLoading && !recordsError">Không tìm thấy kết quả.</div>
                </div>
                <div class="admin-command-footer"><kbd>↑</kbd><kbd>↓</kbd> Di chuyển <kbd>Home</kbd><kbd>End</kbd> Đầu/Cuối <kbd>Enter</kbd> Mở trang <kbd>Esc</kbd> Đóng</div>
            </div>
        </dialog>
    </div>
@endif
