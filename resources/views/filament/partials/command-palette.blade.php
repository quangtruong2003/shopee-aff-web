@if (filament()->auth()->check())
    @php
        $commands = [];
        $keywordsByPath = [
            '/admin' => 'dashboard tong quan van hanh trang chu',
            '/admin/cashback-orders' => 'hoan tien cashback don hang doi soat chot ky clawback',
            '/admin/import-shopee-report' => 'import nhap lieu shopee bao cao csv xlsx dong bo api',
            '/admin/import-batches' => 'lich su import dot nhap bao cao',
            '/admin/withdrawals' => 'rut tien withdraw tien vietqr chuyen khoan duyet lenh',
            '/admin/wallet-transactions' => 'so cai vi giao dich bien dong so du ledger',
            '/admin/users' => 'thanh vien nguoi dung user vip khoa rut dieu chinh vi',
            '/admin/executive-profit' => 'loi nhuan tang truong executive profit pnl bien loi nhuan doanh thu chi phi funnel top gioi thieu csv',
            '/admin/referrals' => 'gioi thieu referral affiliate cong tac vien gian lan fraud flag dong bang duyet',
            '/admin/referral-commissions' => 'hoa hong gioi thieu referral commission tam giu hold mo khoa thu hoi reversal tier',
            '/admin/vip-plans' => 'goi vip membership plan bang gia quyen loi boost hoan tien',
            '/admin/vip-subscriptions' => 'dang ky vip subscription vietqr cho duyet tang ngay vip thanh vien',
            '/admin/promo-codes' => 'ma khuyen mai promo code voucher thuong uu dai boost ticket',
            '/admin/flash-campaigns' => 'flash sale deal chien dich tang thuong gio vang countdown',
            '/admin/missions' => 'nhiem vu mission diem danh checkin thuong chuoi streak',
            '/admin/affiliate-accounts' => 'tai khoan affiliate shopee sub id',
            '/admin/converted-links' => 'lich su doi link rut gon an_redir',
            '/admin/addlivetag-tools' => 'cong cu shopee thi truong gio live batch 100',
            '/admin/shopee-browser-worker' => 'shopee browser worker lg termux trinh duyet rut gon link',
            '/admin/shopee-commission-check' => 'kiem tra hoa hong shopee xtra tran commission',
            '/admin/shopee-api-data' => 'api du lieu shopee offer bao cao feed shortlink',
            '/admin/articles' => 'bai viet blog huong dan tin tuc',
            '/admin/article-categories' => 'danh muc bai viet chuyen muc',
            '/admin/analytics' => 'thong ke tang truong luot xem click dang ky csv',
            '/admin/seo-center' => 'trung tam seo center sitemap gsc ga4 openrouter tu khoa',
            '/admin/seo-metadata' => 'metadata seo title description noindex',
            '/admin/seo-redirects' => 'chuyen huong redirect 301 url cu',
            '/admin/legal-documents' => 'tai lieu phap ly dieu khoan bao mat',
            '/admin/privacy-requests' => 'quyen rieng tu privacy yeu cau du lieu khieu nai',
            '/admin/manage-settings' => 'cai dat settings cau hinh he thong bien loi nhuan gioi thieu vip khuyen mai nhiem vu',
            '/admin/gmail-smtp' => 'email smtp gmail gui thu xac minh mat khau ung dung',
            '/admin/passkeys' => 'bao mat tai khoan admin passkey cloudflare access dang nhap',
            '/admin/admin-audit-logs' => 'nhat ky kiem toan audit log lich su thao tac admin diff bao mat',
            '/admin/admin-settings' => 'cai dat admin ca nhan giao dien co chu phong khoang cach mau nhan che do sang toi trang mo dau bang du lieu',
        ];
        $icons = [];
        $renderIcon = static function (mixed $icon) use (&$icons): ?string {
            $iconName = match (true) {
                $icon instanceof \Filament\Support\Contracts\ScalableIcon => $icon->getIconForSize(\Filament\Support\Enums\IconSize::Medium),
                $icon instanceof \BackedEnum => (string) $icon->value,
                is_string($icon) => $icon,
                default => null,
            };

            if ($iconName && ! isset($icons[$iconName])) {
                $icons[$iconName] = \Illuminate\Support\Facades\Blade::render('<x-filament::icon :icon="$icon" class="admin-command-row-icon" />', ['icon' => $iconName]);
            }

            return $iconName;
        };

        $seenUrls = [];

        foreach (filament()->getNavigation() as $group) {
            foreach ($group->getItems() as $item) {
                foreach ([$item, ...$item->getChildItems()] as $entry) {
                    $url = $entry->getUrl();
                    if (! $url) {
                        continue;
                    }
                    $seenUrls[$url] = true;
                    try {
                        $icon = $entry->getIcon();
                    } catch (\LogicException) {
                        $icon = null;
                    }
                    $iconName = $renderIcon($icon);
                    $badge = $entry->getBadge();
                    $badgeColor = $badge !== null ? $entry->getBadgeColor($badge) : null;
                    $commands[] = [
                        'label' => (string) $entry->getLabel(),
                        'group' => (string) ($group->getLabel() ?? 'Tổng quan'),
                        'url' => $url,
                        'icon' => $iconName,
                        'keywords' => $keywordsByPath[parse_url($url, PHP_URL_PATH)] ?? '',
                        'badge' => $badge,
                        'badgeTooltip' => $entry->getBadgeTooltip($badge),
                        'badgeColor' => is_string($badgeColor) ? $badgeColor : 'warning',
                    ];
                }
            }
        }

        if (method_exists(\App\Filament\Pages\ManageSettings::class, 'paletteEntries')) {
            foreach (\App\Filament\Pages\ManageSettings::paletteEntries() as $entry) {
                $url = $entry['url'] ?? null;
                if (! is_string($url) || $url === '' || isset($seenUrls[$url])) {
                    continue;
                }
                $seenUrls[$url] = true;
                $commands[] = [
                    'label' => (string) $entry['label'],
                    'group' => (string) ($entry['group'] ?? 'Cài đặt hệ thống'),
                    'url' => $url,
                    'icon' => $renderIcon($entry['icon'] ?? null),
                    'keywords' => (string) ($entry['keywords'] ?? ''),
                    'badge' => null,
                    'badgeColor' => null,
                ];
            }
        }

        if (class_exists(\App\Filament\Pages\AdminSettings::class) && \App\Filament\Pages\AdminSettings::canAccess()) {
            $adminSettingsUrl = \App\Filament\Pages\AdminSettings::getUrl();
            if (! isset($seenUrls[$adminSettingsUrl])) {
                $seenUrls[$adminSettingsUrl] = true;
                $commands[] = [
                    'label' => 'Cài đặt admin',
                    'group' => 'Cá nhân',
                    'url' => $adminSettingsUrl,
                    'icon' => $renderIcon(\Filament\Support\Icons\Heroicon::OutlinedAdjustmentsHorizontal),
                    'keywords' => 'cai dat admin ca nhan giao dien co chu phong khoang cach mau nhan che do sang toi trang mo dau bang du lieu',
                    'badge' => null,
                    'badgeColor' => null,
                ];
            }

            foreach ([
                'theme' => ['Giao diện', 'co chu phong khoang cach che do sang toi mau nhan'],
                'navigation' => ['Điều hướng', 'thanh ben nhom menu trang mo dau'],
                'tables' => ['Bảng dữ liệu', 'so dong cot bang'],
            ] as $section => $meta) {
                $commands[] = [
                    'label' => 'Cài đặt admin · '.$meta[0],
                    'group' => 'Cài đặt cá nhân',
                    'url' => $adminSettingsUrl.'?section='.$section,
                    'icon' => $renderIcon(\Filament\Support\Icons\Heroicon::OutlinedAdjustmentsHorizontal),
                    'keywords' => 'cai dat admin '.$meta[1],
                    'badge' => null,
                    'badgeColor' => null,
                ];
            }
        }
    @endphp
    <div class="admin-command" x-data="{
        entries: @js($commands), icons: @js($icons), query: '', selected: 0, recent: [], adminId: @js(auth('admin')->id()),
        records: [], recordsQuery: null, recordsLoading: false, settledListHeight: 0, pendingListHeight: 0, showSkeleton: false, recordsError: '',
        searchUrl: @js(route('filament.admin.palette.search')), fallbackCsrf: @js(csrf_token()),
        debounceTimer: null, skeletonTimer: null, fetchSeq: 0, activeFetch: null,
        _onKeydown: null, _onNavigated: null,
        cacheStore() {
            return window.__adminCommandCache || (window.__adminCommandCache = new Map())
        },
        init() {
            this._onKeydown = (event) => {
                if (!this.$el.isConnected) return
                if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
                    event.preventDefault()
                    this.toggle()
                }
            }
            this._onNavigated = () => {
                this.cacheStore().clear()
                if (this.$refs.dialog?.open) this.close()
            }
            if (window.__adminCommandKeydown) document.removeEventListener('keydown', window.__adminCommandKeydown)
            window.__adminCommandKeydown = this._onKeydown
            document.addEventListener('keydown', this._onKeydown)
            if (window.__adminCommandNavigated) document.removeEventListener('livewire:navigated', window.__adminCommandNavigated)
            window.__adminCommandNavigated = this._onNavigated
            document.addEventListener('livewire:navigated', this._onNavigated)
            window.__adminOpenPalette = (trigger) => {
                window.__adminPaletteReturnFocus = trigger || (document.activeElement instanceof HTMLElement ? document.activeElement : null)
                this.open()
            }
            this._openPalette = window.__adminOpenPalette
        },
        restoreFocus() {
            const target = window.__adminPaletteReturnFocus
            window.__adminPaletteReturnFocus = null
            this.restoreAncestorInert()
            if (target && target.isConnected && target.getClientRects().length > 0) {
                target.focus()
                return
            }
            const fallback = this.$root.querySelector('.admin-command-trigger')
            if (fallback && fallback.getClientRects().length > 0) fallback.focus()
        },
        destroy() {
            this.cancelPending()
            if (window.__adminCommandKeydown === this._onKeydown) {
                document.removeEventListener('keydown', this._onKeydown)
                window.__adminCommandKeydown = null
            }
            if (window.__adminCommandNavigated === this._onNavigated) {
                document.removeEventListener('livewire:navigated', this._onNavigated)
                window.__adminCommandNavigated = null
            }
            if (window.__adminOpenPalette === this._openPalette) {
                window.__adminOpenPalette = null
            }
        },
        csrfToken() {
            return document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || this.fallbackCsrf
        },
        normalize(value) { return value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd') },
        get results() {
            const query = this.query.trim()
            const words = this.normalize(query).split(/\s+/).filter(Boolean)
            if (!words.length) {
                const recentItems = this.recent.map(recent => {
                    const localNav = recent.kind === 'record' ? null : this.entries.find(entry => entry.url === recent.url)
                    const base = recent.kind === 'record'
                        ? { kind: 'record', label: recent.label || '', url: recent.url, group: this.typeLabel(recent.type), icon: null, badge: null, badgeColor: null, type: recent.type || '' }
                        : localNav || { kind: 'nav', label: recent.label || '', url: recent.url, group: recent.group || '', icon: null, badge: null, badgeColor: null }
                    return { ...base, kind: base.kind || 'nav', section: 'Đã xem gần đây' }
                })
                const recentUrls = new Set(recentItems.map(item => item.url))
                return [...recentItems, ...this.entries.filter(entry => !recentUrls.has(entry.url)).map(entry => ({ ...entry, kind: 'nav', section: entry.group }))]
            }
            const nav = this.entries.filter(entry => words.every(word => this.normalize(entry.label + ' ' + entry.group + ' ' + entry.url + ' ' + (entry.keywords || '')).includes(word)))
                .map(entry => ({ ...entry, kind: 'nav', section: entry.group }))
            const records = this.recordsQuery === query ? this.records : []
            return [...nav, ...records.map(record => ({ ...record, kind: 'record', label: record.title, group: this.typeLabel(record.type), section: this.typeLabel(record.type) }))]
        },
        get announcement() {
            if (this.recordsError) return ''
            if (this.recordsLoading) return 'Đang tìm kiếm dữ liệu…'
            if (!this.query.trim()) return ''
            return this.results.length ? ('Tìm thấy ' + this.results.length + ' kết quả.') : '0 kết quả phù hợp.'
        },
        typeLabel(type) {
            return ({ cashback_order: 'Đơn hoàn tiền', user: 'Thành viên', withdrawal: 'Lệnh rút', vip_subscription: 'Đơn VIP', wallet_transaction: 'Giao dịch ví' })[type] || 'Kết quả'
        },
        clampSelection() {
            const count = this.results.length
            this.selected = count ? Math.max(0, Math.min(this.selected, count - 1)) : 0
        },
        cancelPending() {
            clearTimeout(this.debounceTimer)
            this.debounceTimer = null
            clearTimeout(this.skeletonTimer)
            this.skeletonTimer = null
            this.activeFetch?.abort()
            this.activeFetch = null
            this.fetchSeq++
            this.recordsLoading = false
            this.pendingListHeight = 0
            this.showSkeleton = false
        },
        getCached(query) {
            const store = this.cacheStore()
            const key = (this.adminId ?? '') + ':' + query.toLowerCase()
            const hit = store.get(key)
            if (!hit) return null
            if (Date.now() > hit.expiresAt) {
                store.delete(key)
                return null
            }
            return hit.items
        },
        setCached(query, items) {
            const store = this.cacheStore()
            const key = (this.adminId ?? '') + ':' + query.toLowerCase()
            if (store.has(key)) store.delete(key)
            store.set(key, { items, expiresAt: Date.now() + 30000 })
            if (store.size > 30) {
                const oldest = store.keys().next().value
                if (oldest !== undefined) store.delete(oldest)
            }
        },
        rememberResultArea(query) {
            this.$nextTick(() => {
                if (this.recordsQuery === query && this.query.trim() === query && !this.recordsLoading && this.records.length) {
                    const list = this.$refs.list
                    const options = list?.querySelectorAll('[role=option]')
                    const lastOption = options?.[options.length - 1]
                    if (!lastOption) return
                    const bounds = list.getBoundingClientRect()
                    const style = getComputedStyle(list)
                    // Exclude the outgoing (not yet painted away) skeleton from settled geometry.
                    this.settledListHeight = Math.min(bounds.height, lastOption.getBoundingClientRect().bottom - bounds.top + list.scrollTop + parseFloat(style.paddingBottom) + parseFloat(style.borderBottomWidth))
                }
            })
        },
        scheduleSearch(options = {}) {
            const { bypassCache = false, immediate = false } = options
            // Hold only the previous real result area's geometry while pending. Never retain its interactive rows.
            const previousHeight = this.settledListHeight || this.pendingListHeight
            this.cancelPending()
            this.settledListHeight = 0
            this.recordsError = ''
            // A changed query invalidates remote records immediately, not when the delayed skeleton appears.
            this.recordsQuery = null
            this.records = []
            const query = this.query.trim()
            const numeric = /^\d{1,18}$/.test(query)
            if (this.normalize(query).length < 2 && !numeric) {
                this.clampSelection()
                return
            }
            if (!bypassCache) {
                const cached = this.getCached(query)
                if (cached !== null) {
                    this.recordsQuery = query
                    this.records = cached
                    this.clampSelection()
                    this.rememberResultArea(query)
                    return
                }
            }
            this.clampSelection()
            this.pendingListHeight = previousHeight
            this.recordsLoading = true
            const seq = this.fetchSeq
            this.skeletonTimer = setTimeout(() => {
                if (seq === this.fetchSeq && this.recordsLoading) this.showSkeleton = true
            }, 150)
            if (immediate) {
                void this.searchRecords(query, seq)
            } else {
                this.debounceTimer = setTimeout(() => void this.searchRecords(query, seq), 250)
            }
        },
        retrySearch() {
            this.scheduleSearch({ bypassCache: true, immediate: true })
        },
        clearQuery() {
            this.query = ''
            this.selected = 0
            this.cancelPending()
            this.records = []
            this.recordsQuery = null
            this.settledListHeight = 0
            this.recordsError = ''
            this.$nextTick(() => this.$refs.search?.focus())
        },
        async searchRecords(query, seq) {
            if (seq !== this.fetchSeq) return
            const controller = new AbortController()
            this.activeFetch = controller
            let timedOut = false
            const timeoutId = setTimeout(() => {
                timedOut = true
                controller.abort()
            }, 15000)
            try {
                const response = await fetch(this.searchUrl, {
                    method: 'POST', credentials: 'same-origin', signal: controller.signal,
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrfToken() },
                    body: JSON.stringify({ query }),
                })
                if (seq !== this.fetchSeq || controller.signal.aborted) return
                if (response.status === 429) {
                    this.records = []
                    this.recordsError = 'Bạn tìm kiếm quá nhanh. Vui lòng đợi một lát rồi thử lại.'
                    return
                }
                if (response.status === 401 || response.status === 419 || response.redirected) {
                    this.records = []
                    this.recordsError = 'Phiên đăng nhập đã hết hạn. Vui lòng tải lại trang để tiếp tục.'
                    return
                }
                const data = await response.json().catch(() => null)
                if (seq !== this.fetchSeq || controller.signal.aborted) return
                if (!response.ok || !data || !Array.isArray(data.results)) {
                    this.records = []
                    this.recordsError = 'Máy chủ đang bận, không tải được kết quả tìm kiếm.'
                    return
                }
                const items = data.results.filter(record => record && typeof record.url === 'string' && record.url)
                this.recordsQuery = query
                this.records = items
                this.setCached(query, items)
                this.recordsError = ''
                this.rememberResultArea(query)
            } catch (error) {
                if (seq !== this.fetchSeq) return
                if (timedOut) {
                    this.records = []
                    this.recordsError = 'Yêu cầu tìm kiếm quá thời gian chờ. Vui lòng thử lại.'
                    return
                }
                if (controller.signal.aborted || error?.name === 'AbortError') return
                this.records = []
                this.recordsError = !navigator.onLine || error instanceof TypeError
                    ? 'Không có kết nối mạng. Kiểm tra đường truyền rồi thử lại.'
                    : 'Máy chủ đang bận, không tải được kết quả tìm kiếm.'
            } finally {
                clearTimeout(timeoutId)
                if (seq === this.fetchSeq) {
                    clearTimeout(this.skeletonTimer)
                    this.skeletonTimer = null
                    this.activeFetch = null
                    this.recordsLoading = false
                    this.pendingListHeight = 0
                    this.showSkeleton = false
                    this.clampSelection()
                }
            }
        },
        restoreAncestorInert() {
            ;(this._uninertedAncestors || []).forEach((node) => { if (node.isConnected) node.setAttribute('inert', '') })
            this._uninertedAncestors = []
        },
        open() {
            if (this.$refs.dialog?.open) return
            this.query = ''; this.selected = 0
            this.cancelPending()
            this.records = []; this.recordsQuery = null; this.settledListHeight = 0; this.recordsError = ''
            this._uninertedAncestors = []
            let ancestor = this.$refs.dialog?.parentElement
            while (ancestor) {
                if (ancestor.hasAttribute('inert')) {
                    this._uninertedAncestors.push(ancestor)
                    ancestor.removeAttribute('inert')
                }
                ancestor = ancestor.parentElement
            }
            try {
                const stored = JSON.parse(localStorage.getItem('admin-command-recent:' + this.adminId) || '[]')
                this.recent = (Array.isArray(stored) ? stored : []).filter(item => (typeof item === 'string' && item) || (item && typeof item === 'object' && typeof item.url === 'string' && item.url))
                    .map(item => typeof item === 'string' ? { kind: 'nav', label: item, url: item } : item).slice(0, 5)
            } catch { this.recent = [] }
            this.$refs.dialog.showModal()
            this.$nextTick(() => this.$refs.search?.focus())
        },
        close() {
            this.cancelPending()
            if (this.$refs.dialog?.open) this.$refs.dialog.close()
            this.restoreAncestorInert()
        },
        toggle() { this.$refs.dialog?.open ? this.close() : this.open() },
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
        canSpaNavigate(rawUrl) {
            if (!window.Livewire || typeof window.Livewire.navigate !== 'function') return false
            try {
                const target = new URL(rawUrl, window.location.origin)
                if (target.origin !== window.location.origin) return false
                const path = target.pathname.replace(/\/+$/, '') || '/'
                if (path !== '/admin' && !path.startsWith('/admin/')) return false
                if (path === '/admin/login' || path.startsWith('/admin/login/') || path === '/admin/logout') return false
                if (path === '/admin/shopee-worker-console' || path.startsWith('/admin/shopee-worker-console/')) return false
                if (path === '/admin/gmail-smtp/save') return false
                if (path.startsWith('/admin/analytics') && path.includes('export')) return false
                return true
            } catch {
                return false
            }
        },
        visit(entry) {
            if (!this.$refs.dialog?.open || !entry || typeof entry.url !== 'string' || !entry.url) return
            const current = this.results.find(result => result.kind === entry.kind && result.url === entry.url)
            if (!current) return
            entry = current
            const recent = entry.kind === 'record'
                ? { kind: 'record', label: entry.label || entry.title || '', url: entry.url, type: entry.type || '' }
                : { kind: 'nav', label: entry.label || '', url: entry.url, group: entry.group || '' }
            try { localStorage.setItem('admin-command-recent:' + this.adminId, JSON.stringify([recent, ...this.recent.filter(item => item.url !== entry.url)].slice(0, 5))) } catch {}
            this.close()
            if (typeof window.__adminPrefsBeforeNavigate === 'function' && window.__adminPrefsBeforeNavigate(entry.url) === false) return
            if (this.canSpaNavigate(entry.url)) {
                window.Livewire.navigate(entry.url)
            } else {
                window.location.assign(entry.url)
            }
        }
    }">
        <button type="button" class="admin-command-trigger" x-on:click="open()" aria-label="Tìm kiếm nhanh" aria-haspopup="dialog">
            <x-filament::icon icon="heroicon-o-magnifying-glass" class="admin-command-icon" />
            <span>Tìm kiếm nhanh</span><kbd>Ctrl K</kbd>
        </button>
        <dialog x-ref="dialog" class="admin-command-dialog" aria-label="Tìm kiếm nhanh trong quản trị" x-on:click.self="close()" x-on:close="cancelPending(); restoreFocus()">
            <div class="admin-command-content">
                <div class="admin-command-search">
                    <x-filament::icon icon="heroicon-o-magnifying-glass" class="admin-command-icon" />
                    <input x-ref="search" x-model="query" x-on:input="selected = 0; scheduleSearch()" x-on:keydown.down.prevent="move(1)" x-on:keydown.up.prevent="move(-1)" x-on:keydown.home.prevent="jump(false)" x-on:keydown.end.prevent="jump(true)" x-on:keydown.enter.prevent="visit(results[selected])" role="combobox" aria-autocomplete="list" aria-controls="admin-command-results" aria-expanded="true" x-bind:aria-activedescendant="results.length ? 'admin-command-result-' + selected : null" placeholder="Tìm trang, cài đặt, mã đơn, thành viên..." aria-label="Tìm trang, chức năng, cài đặt" autocomplete="off" style="font-size: 1rem;">
                    <button type="button" x-on:click="close()" aria-label="Đóng tìm kiếm" style="min-width: 2.75rem; min-height: 2.75rem; display: inline-flex; align-items: center; justify-content: center; flex: none;"><kbd>Esc</kbd></button>
                </div>
                <div class="admin-command-list" x-ref="list" id="admin-command-results" role="listbox" aria-label="Kết quả tìm kiếm" x-bind:aria-busy="recordsLoading ? 'true' : 'false'" x-bind:style="recordsLoading &amp;&amp; pendingListHeight ? 'min-height:min(' + pendingListHeight + 'px,52dvh)' : ''" x-on:mousedown="if (recordsLoading &amp;&amp; !$event.target.closest('[role=option],button,a,input')) $event.preventDefault()">
                    <div class="fi-sr-only" aria-live="polite" aria-atomic="true" x-text="announcement"></div>
                    <template x-for="(entry, index) in results" :key="index + ':' + entry.kind + ':' + entry.url">
                        <div>
                            <div class="admin-command-section" role="presentation" x-show="index === 0 || results[index - 1].section !== entry.section" x-text="entry.section"></div>
                            <div class="admin-command-result" :class="{ 'admin-command-record': entry.kind === 'record' }" role="option" x-bind:id="'admin-command-result-' + index" x-bind:aria-selected="index === selected" x-on:mousemove="selected = index" x-on:click="visit(entry)">
                                <span class="admin-command-row-icon-wrap" x-html="entry.icon ? (icons[entry.icon] || '') : ''"></span>
                                <span class="admin-command-row-main">
                                    <span x-text="entry.label"></span>
                                    <small class="admin-command-row-sub" x-show="entry.kind === 'record' && entry.subtitle" x-text="entry.subtitle"></small>
                                </span>
                                <span class="admin-command-badge" x-bind:data-tone="entry.badgeColor || 'neutral'" x-bind:title="entry.badgeTooltip" x-show="entry.badge || (entry.kind === 'record' && entry.status)" x-text="entry.badge || entry.status"></span>
                                <small x-show="entry.kind !== 'record'" x-text="entry.group"></small>
                                <span aria-hidden="true">↵</span>
                            </div>
                        </div>
                    </template>
                    <div x-show="showSkeleton" x-cloak aria-hidden="true">
                        <div class="admin-skeleton-row" style="min-height: 2.75rem;">
                            <span class="admin-shimmer admin-skeleton-line" style="width: 56%;"></span>
                            <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--sm" style="width: 22%; margin-left: auto;"></span>
                        </div>
                        <div class="admin-skeleton-row" style="min-height: 2.75rem;">
                            <span class="admin-shimmer admin-skeleton-line" style="width: 44%;"></span>
                            <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--sm" style="width: 18%; margin-left: auto;"></span>
                        </div>
                        <div class="admin-skeleton-row" style="min-height: 2.75rem;">
                            <span class="admin-shimmer admin-skeleton-line" style="width: 62%;"></span>
                            <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--sm" style="width: 20%; margin-left: auto;"></span>
                        </div>
                    </div>
                    <div class="admin-error-banner" role="alert" x-show="recordsError" x-cloak style="margin: .5rem;">
                        <div class="admin-error-banner__body" x-text="recordsError"></div>
                        <button type="button" class="admin-error-banner__retry" x-on:click="retrySearch()" style="min-height: 2.75rem;">Thử lại</button>
                    </div>
                    <div class="admin-command-empty admin-empty-state" role="status" x-show="!results.length && !recordsLoading && !recordsError" x-cloak>
                        <p>Không tìm thấy kết quả.</p>
                        <button type="button" class="admin-command-clear-btn" x-show="query.trim().length > 0" x-on:click="clearQuery()">Xóa từ khóa</button>
                    </div>
                </div>
                <div class="admin-command-footer"><kbd>↑</kbd><kbd>↓</kbd> Di chuyển <kbd>Home</kbd><kbd>End</kbd> Đầu/Cuối <kbd>Enter</kbd> Mở trang <kbd>Esc</kbd> Đóng</div>
            </div>
        </dialog>
    </div>
@endif
