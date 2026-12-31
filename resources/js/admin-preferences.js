const runtime = window.__ADMIN_PREFS_RUNTIME;

if (runtime) {
    bootAdminPreferences(runtime);
}

function bootAdminPreferences(prefsRuntime) {
    const config = prefsRuntime.config || {};
    const PANEL_PATH = normalizePath(config.panelPath || '/admin');
    const OVERVIEW_PATH = normalizePath(pathnameOf(config.overviewUrl || PANEL_PATH));
    const SETTINGS_PATH = normalizePath(pathnameOf(config.settingsUrl || `${PANEL_PATH}/admin-settings`));
    const entries = Array.isArray(config.entries) ? config.entries : [];
    const startPages = Array.isArray(config.startPages) ? config.startPages : [];
    const startPageKeys = new Set(startPages.map((page) => page.key));
    const groupLabelSet = new Set(Array.isArray(config.groupLabels) ? config.groupLabels : []);
    const tableKeySet = new Set(Array.isArray(config.tableKeys) ? config.tableKeys : []);
    const DEFAULTS = {
        fontSize: 15,
        fontFamily: 'inter',
        density: 'standard',
        mode: 'system',
        accent: 'blue',
        sidebarDesktop: 'expanded',
        groupBehavior: 'remember',
        startPage: 'overview',
        pageSize: 10,
    };
    const ALLOWED = {
        fontFamily: ['inter', 'vn', 'system'],
        density: ['compact', 'standard', 'loose'],
        mode: ['light', 'dark', 'system'],
        accent: ['blue', 'indigo', 'clay'],
        sidebarDesktop: ['expanded', 'collapsed'],
        groupBehavior: ['remember', 'expand_all'],
        pageSizes: [5, 10, 25, 50],
    };
    const PREFS_FIELDS = ['fontSize', 'fontFamily', 'density', 'mode', 'accent', 'sidebarDesktop', 'groupBehavior', 'startPage', 'pageSize'];
    const DENSITY_LABELS = { compact: 'Gọn', standard: 'Tiêu chuẩn', loose: 'Thoáng' };
    const MODE_LABELS = { light: 'Sáng', dark: 'Tối', system: 'Theo máy' };
    const FONT_LABELS = { inter: 'Inter Variable', vn: 'Be Vietnam Pro', system: 'Hệ thống' };
    const ACCENT_LABELS = { blue: 'Xanh dương', indigo: 'Chàm', clay: 'Cam đất' };

    let state = cloneValue(prefsRuntime.initialState);
    const exposeSavedGetter = () => {
        if (window.__ADMIN_PREFS_RUNTIME) {
            window.__ADMIN_PREFS_RUNTIME.getSaved = () => state.prefs;
        }
        prefsRuntime.getSaved = () => state.prefs;
    };
    exposeSavedGetter();
    let draft = null;
    let dirtyFields = new Set();
    let storageBlocked = Boolean(prefsRuntime.storageBlocked);
    let bypassLeaveGuard = false;
    let pendingLeaveUrl = null;
    let pendingLeaveTraversal = null;
    let dirtyHistoryOrigin = null;
    let returningToDirtyOrigin = null;
    let committedHistoryEntry = null;
    let nativeTraversal = null;
    let pendingNativeHistoryRead = null;
    let returningFromDeclinedTraversal = null;
    const HISTORY_INDEX = '__shopeeAdminHistoryIndex';
    let suppressThemeEvent = false;
    let syncingSidebarStore = false;
    let syncingStoreGroups = false;
    let expandAllCollapsed = new Set();
    let pendingReturnScroll = null;
    let restoreOnOverviewArrival = false;
    let pendingNavigationTarget = null;
    let wasPopState = false;
    let lastHandledPath = normalizePath(window.location.pathname);
    let initialized = false;
    let toastTimer = null;

    let tableRuntime = null;
    let plotResizeBound = false;
    let tableInitTimer = null;
    let tableInitRetries = 0;
    let tableSyncTimers = [];
    let applyingScriptedChange = null;

    let modalReturnFocus = null;
    let themeMenuReturnFocus = null;
    let lastPinnedSignature = null;
    const pendingMorphFocus = new WeakMap();

    function normalizePath(value) {
        const clean = String(value || '/').replace(/\/+$/, '');
        return clean === '' ? '/' : clean;
    }

    function pathnameOf(url) {
        try {
            return new URL(String(url || '/'), window.location.origin).pathname;
        } catch {
            return '/';
        }
    }

    function cloneValue(value) {
        return JSON.parse(JSON.stringify(value));
    }

    function formatNumber(value) {
        return Number(value || 0).toLocaleString('vi-VN');
    }

    function isSettingsPage() {
        return normalizePath(window.location.pathname) === SETTINGS_PATH;
    }

    function isOverviewPage() {
        return normalizePath(window.location.pathname) === OVERVIEW_PATH;
    }

    function getSidebarStore() {
        try {
            return window.Alpine?.store ? window.Alpine.store('sidebar') : null;
        } catch {
            return null;
        }
    }

    function effectiveDark(mode) {
        if (mode === 'dark') return true;
        if (mode === 'light') return false;
        return Boolean(window.matchMedia?.('(prefers-color-scheme: dark)').matches);
    }

    function activePrefs() {
        return isSettingsPage() && draft ? draft : state.prefs;
    }

    function currentVisualPrefs() {
        return activePrefs();
    }

    function readStoredRaw() {
        if (storageBlocked) return null;
        try {
            const raw = window.localStorage.getItem(config.storageKey);
            if (!raw) return null;
            return JSON.parse(raw);
        } catch {
            return null;
        }
    }

    function markStorageBlocked() {
        if (storageBlocked) return;
        storageBlocked = true;
        renderSystemNotices();
    }

    function writePrefsStorage() {
        if (storageBlocked) return false;
        try {
            window.localStorage.setItem(config.storageKey, JSON.stringify(state));
            return true;
        } catch {
            markStorageBlocked();
            return false;
        }
    }

    function writeAuxStorage(key, value) {
        if (storageBlocked) return false;
        try {
            window.localStorage.setItem(key, value);
            return true;
        } catch {
            return false;
        }
    }

    function writeAuxSession(key, value) {
        try {
            window.sessionStorage.setItem(key, value);
            return true;
        } catch {
            return false;
        }
    }

    function readAuxSession(key) {
        try {
            return window.sessionStorage.getItem(key);
        } catch {
            return null;
        }
    }

    function syncFilamentKeys() {
        if (storageBlocked) return;
        writeAuxStorage('filament:theme:mode', state.prefs.mode);
        const sidebarOpen = state.prefs.sidebarDesktop === 'collapsed' ? 'false' : 'true';
        writeAuxStorage('filament:sidebar:desktop_open', sidebarOpen);
        writeAuxStorage('filament:sidebar:open', sidebarOpen);
        writeAuxStorage('filament:sidebar:collapsed_groups', JSON.stringify(Array.isArray(state.collapsedGroups) ? state.collapsedGroups : []));
    }

    function persistState() {
        const ok = writePrefsStorage();
        if (ok) {
            storageBlocked = false;
            syncFilamentKeys();
        } else {
            markStorageBlocked();
        }
        renderSystemNotices();
        return ok;
    }

    function syncAlpineThemeStore(dark) {
        try {
            const alpine = window.Alpine;
            if (alpine?.store) {
                alpine.store('theme', dark ? 'dark' : 'light');
            }
        } catch {
            // Ignore store availability during early boot.
        }
    }

    let sidebarAnimationTimer = null;

    function animateDesktopSidebarChange(root) {
        if (!window.matchMedia('(min-width: 1001px)').matches || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        if (sidebarAnimationTimer !== null) window.clearTimeout(sidebarAnimationTimer);
        root.dataset.adminSidebarAnimating = 'true';
        // This only retires the opt-in motion attribute; it never delays a route or its content.
        sidebarAnimationTimer = window.setTimeout(() => {
            delete root.dataset.adminSidebarAnimating;
            sidebarAnimationTimer = null;
        }, 180);
    }

    function applyVisualPrefs(prefs, animateSidebar = false) {
        const root = document.documentElement;
        const dark = effectiveDark(prefs.mode);
        root.classList.toggle('dark', dark);
        root.dataset.theme = dark ? 'dark' : 'light';
        root.dataset.font = prefs.fontFamily;
        root.dataset.density = prefs.density;
        root.dataset.accent = prefs.accent;
        const nextSidebar = prefs.sidebarDesktop === 'collapsed' ? 'collapsed' : 'expanded';
        if (animateSidebar && ALLOWED.sidebarDesktop.includes(root.dataset.adminSidebar) && root.dataset.adminSidebar !== nextSidebar) {
            animateDesktopSidebarChange(root);
        }
        root.dataset.adminSidebar = nextSidebar;
        root.style.fontSize = `${(Math.round(prefs.fontSize) / 16) * 100}%`;
        root.style.setProperty('--base-size', `${Math.round(prefs.fontSize)}px`);
        syncPageSizeCookie(prefs.pageSize);
        syncAlpineThemeStore(dark);
        syncSidebarStoreFromPrefs(prefs);
        previewGroupBehavior(prefs);
        updateThemeButton(prefs);
        updateFooter();
    }

    function syncPageSizeCookie(pageSize) {
        if (storageBlocked) return;
        try {
            const value = ALLOWED.pageSizes.includes(Number(pageSize)) ? Number(pageSize) : DEFAULTS.pageSize;
            document.cookie = `shopee_admin_page_size=${value}; path=${PANEL_PATH || '/'}; max-age=31536000; SameSite=Lax`;
        } catch {
            // Cookie mirror is only an optimization; localStorage remains the source of truth.
        }
    }

    function syncSidebarStoreFromPrefs(prefs) {
        const store = getSidebarStore();
        if (!store || window.innerWidth <= 1000) return;
        const openDesktop = prefs.sidebarDesktop !== 'collapsed';
        if (syncingSidebarStore) return;
        syncingSidebarStore = true;
        try {
            store.isOpenDesktop = openDesktop;
            store.isOpen = openDesktop;
        } finally {
            syncingSidebarStore = false;
        }
    }

    function setStoreCollapsedGroups(list) {
        const store = getSidebarStore();
        const clean = Array.isArray(list) ? list.filter((label) => groupLabelSet.has(label)) : [];
        if (store && JSON.stringify(store.collapsedGroups ?? null) !== JSON.stringify(clean)) {
            syncingStoreGroups = true;
            try {
                store.collapsedGroups = clean.slice();
            } finally {
                syncingStoreGroups = false;
            }
        }
        writeAuxStorage('filament:sidebar:collapsed_groups', JSON.stringify(clean));
    }

    function previewGroupBehavior(prefs) {
        const store = getSidebarStore();
        if (!store) return;
        const desired = prefs.groupBehavior === 'expand_all'
            ? Array.from(expandAllCollapsed)
            : (Array.isArray(state.collapsedGroups) ? state.collapsedGroups : []);
        setStoreCollapsedGroups(desired);
        updateFooter();
    }

    function updateThemeButton(prefs) {
        const mode = prefs?.mode || state.prefs.mode;
        const button = document.querySelector('[data-admin-action="theme-menu"]');
        const menu = document.getElementById('admin-theme-menu');
        if (button) {
            button.setAttribute('aria-label', `Chế độ hiển thị (hiện tại: ${MODE_LABELS[mode] || mode})`);
            button.setAttribute('title', `Chế độ hiển thị: ${MODE_LABELS[mode] || mode}`);
            button.dataset.mode = mode;
            button.setAttribute('aria-expanded', menu && !menu.hidden ? 'true' : 'false');
        }
        if (menu) {
            menu.querySelectorAll('[data-admin-theme-option]').forEach((option) => {
                const selected = option.dataset.adminThemeOption === mode;
                option.setAttribute('aria-checked', selected ? 'true' : 'false');
                option.classList.toggle('is-selected', selected);
            });
        }
    }

    function toggleThemeMenu(force) {
        const menu = document.getElementById('admin-theme-menu');
        const button = document.querySelector('[data-admin-action="theme-menu"]');
        if (!menu || !button) return;
        const willOpen = force !== undefined ? force : menu.hidden;
        if (willOpen) {
            themeMenuReturnFocus = document.activeElement instanceof HTMLElement ? document.activeElement : button;
            menu.hidden = false;
            button.setAttribute('aria-expanded', 'true');
            const current = menu.querySelector('.is-selected') || menu.querySelector('[data-admin-theme-option]');
            current?.focus?.();
        } else {
            menu.hidden = true;
            button.setAttribute('aria-expanded', 'false');
            const target = themeMenuReturnFocus && themeMenuReturnFocus.isConnected ? themeMenuReturnFocus : button;
            themeMenuReturnFocus = null;
            target?.focus?.();
        }
    }

    function svgIcon(name) {
        const paths = {
            arrowLeft: '<path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18"/>',
            chevronRight: '<path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5"/>',
            chevronDown: '<path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5"/>',
            pin: '<path stroke-linecap="round" stroke-linejoin="round" d="M16 12V4m0 0H8m8 0 1 4-3 3v5l-2 3-2-3v-5L7 8l1-4m-4 17 5-5m8-2 4 4"/>',
            x: '<path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/>',
        };
        return `<svg class="admin-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">${paths[name] || ''}</svg>`;
    }

    function showToast(message, tone = 'info') {
        let region = document.getElementById('admin-toast-region');
        if (!region) {
            region = document.createElement('div');
            region.id = 'admin-toast-region';
            region.className = 'admin-toast';
            region.setAttribute('role', 'status');
            region.setAttribute('aria-live', 'polite');
            region.hidden = true;
            document.body.appendChild(region);
        }
        region.className = `admin-toast admin-toast--${tone}`;
        region.textContent = message;
        region.hidden = false;
        if (toastTimer) window.clearTimeout(toastTimer);
        toastTimer = window.setTimeout(() => {
            region.hidden = true;
            toastTimer = null;
        }, 4500);
    }

    function renderSystemNotices() {
        const slots = [
            document.getElementById('admin-prefs-notice-slot'),
            document.getElementById('admin-settings-notices'),
        ].filter(Boolean);
        const notices = [];
        if (storageBlocked) {
            notices.push({ tone: 'warn', text: 'Trình duyệt đang chặn lưu. Tùy chọn chỉ có hiệu lực tạm thời.' });
        }
        if (prefsRuntime.repairedNotice) {
            notices.push({ tone: 'warn', text: prefsRuntime.repairedNotice });
        }
        if (prefsRuntime.startPageRepairNotice) {
            notices.push({ tone: 'warn', text: prefsRuntime.startPageRepairNotice });
        }
        slots.forEach((slot) => {
            slot.innerHTML = '';
            notices.forEach((notice) => {
                const el = document.createElement('div');
                el.className = `admin-notice admin-notice--inline admin-notice--${notice.tone === 'warn' ? 'warn' : 'info'}`;
                el.setAttribute('role', 'status');
                el.textContent = notice.text;
                slot.appendChild(el);
            });
        });
    }

    function findEntryForPath(path, exactOnly = false) {
        const clean = normalizePath(path);
        const exact = entries.find((entry) => normalizePath(entry.path || pathnameOf(entry.url)) === clean);
        if (exact || exactOnly) return exact || null;
        let best = null;
        let bestLen = 0;
        entries.forEach((entry) => {
            if (entry.key === 'overview') return;
            const entryPath = normalizePath(entry.path || pathnameOf(entry.url));
            if (clean.startsWith(`${entryPath}/`) && entryPath.length > bestLen) {
                best = entry;
                bestLen = entryPath.length;
            }
        });
        return best;
    }

    function resolvePinEntryForPath(path) {
        const clean = normalizePath(path);
        const exact = entries.find((entry) => normalizePath(entry.path || pathnameOf(entry.url)) === clean);
        if (exact) return exact;
        const settingsBase = `${SETTINGS_PATH}/manage-settings`;
        if (clean === settingsBase || clean.startsWith(`${settingsBase}/`)) {
            return entries.find((entry) => entry.key === 'manage-settings') || null;
        }
        return null;
    }

    function currentPinEntry() {
        return resolvePinEntryForPath(window.location.pathname);
    }

    function getPageHeadingText() {
        const h1 = document.querySelector('main.fi-main h1, .fi-main h1, .admin-page-title');
        return (h1?.textContent || '').replace(/\s+/g, ' ').trim();
    }

    function updateTopbarContext() {
        if (pendingNativeHistoryRead || returningFromDeclinedTraversal) return;
        const crumb = document.querySelector('[data-admin-breadcrumb]');
        const pinBtn = document.querySelector('[data-admin-action="toggle-pin"]');
        if (!crumb) return;
        const path = normalizePath(window.location.pathname);
        crumb.innerHTML = '';
        if (path === OVERVIEW_PATH) {
            if (pinBtn) pinBtn.hidden = true;
            const icon = document.createElement('span');
            icon.className = 'admin-crumb-icon';
            icon.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/></svg>';
            const current = document.createElement('span');
            current.className = 'admin-crumb-current';
            current.textContent = 'Tổng quan';
            crumb.appendChild(icon);
            crumb.appendChild(current);
        } else {
            const entry = findEntryForPath(path, true) || findEntryForPath(path, false);
            const pinEntry = resolvePinEntryForPath(path);
            const heading = getPageHeadingText() || entry?.label || pinEntry?.label || 'Quản trị';
            const groupLabel = entry?.groupLabel || (pinEntry?.groupLabel ?? null);
            if (pinBtn) {
                const pinned = Boolean(pinEntry && state.pinned.includes(pinEntry.key));
                pinBtn.hidden = !pinEntry;
                pinBtn.setAttribute('aria-pressed', pinned ? 'true' : 'false');
                const pinLabel = pinEntry ? `${pinned ? 'Bỏ ghim' : 'Ghim'} ${heading}` : 'Ghim trang';
                pinBtn.setAttribute('aria-label', pinLabel);
                pinBtn.setAttribute('title', pinLabel);
                pinBtn.dataset.pinKey = pinEntry?.key || '';
            }
            if (groupLabel) {
                const parent = document.createElement('span');
                parent.className = 'admin-crumb-parent';
                parent.textContent = groupLabel;
                const sep = document.createElement('span');
                sep.className = 'admin-crumb-sep';
                sep.innerHTML = svgIcon('chevronRight');
                crumb.appendChild(parent);
                crumb.appendChild(sep);
            }
            const current = document.createElement('span');
            current.className = 'admin-crumb-current';
            current.textContent = heading;
            current.title = heading;
            crumb.appendChild(current);
        }
        updateDocumentTitle();
    }

    function updateDocumentTitle() {
        const path = normalizePath(window.location.pathname);
        const h1 = getPageHeadingText();
        if (h1) {
            document.title = `${h1} · ${document.querySelector('.admin-brand-link')?.getAttribute('aria-label')?.split(' — ')[0] || 'Quản trị'}`;
        }
        void path;
    }

    function ensureSkipLink() {
        document.querySelectorAll('a.fi-skip-link').forEach((link) => {
            const text = (link.textContent || '').trim();
            if (!text || /^skip to content$/i.test(text)) {
                link.textContent = 'Chuyển tới nội dung chính';
            }
            if (link.dataset.adminSkipBound === 'true') return;
            link.dataset.adminSkipBound = 'true';
            link.addEventListener('click', (event) => {
                const href = link.getAttribute('href') || '#fi-main-content';
                const targetId = href.startsWith('#') ? href.slice(1) : 'fi-main-content';
                const target = document.getElementById(targetId) || document.querySelector('main.fi-main');
                if (!(target instanceof HTMLElement)) return;
                event.preventDefault();
                if (!target.hasAttribute('tabindex')) {
                    target.setAttribute('tabindex', '-1');
                }
                if (window.location.hash !== `#${targetId}`) {
                    window.history.replaceState(window.history.state, '', `${window.location.pathname}${window.location.search}#${targetId}`);
                    rememberDirtyHistoryOrigin();
                }
                target.focus({ preventScroll: false });
            });
        });
    }

    function enhanceUserMenu() {
        const trigger = document.querySelector('.fi-user-menu-trigger');
        if (!trigger) return;
        const label = trigger.querySelector('.fi-user-menu-trigger-text') || trigger.querySelector('.account-name');
        if (label && !label.textContent.trim()) {
            label.textContent = config.adminName || 'Quản trị viên';
        }
        trigger.setAttribute('aria-label', trigger.getAttribute('aria-label') || `Menu tài khoản ${config.adminName || ''}`.trim());
    }

    function applySidebarAriaLabels() {
        document.querySelectorAll('.fi-main-sidebar .fi-sidebar-item-btn[data-admin-full-label]').forEach((link) => {
            const full = link.dataset.adminFullLabel;
            if (!full) return;
            link.setAttribute('aria-label', full);
            if (link._tippy && typeof link._tippy.setContent === 'function') {
                link._tippy.setContent(full);
            } else if (link.getAttribute('title') !== full) {
                link.setAttribute('title', full);
            }
        });
    }

    function enhanceSidebarBadges() {
        const sidebar = document.querySelector('.fi-main-sidebar');
        if (!sidebar) return;

        sidebar.querySelectorAll('.fi-sidebar-item').forEach((item) => {
            const link = item.querySelector('a.fi-sidebar-item-btn');
            if (!link) return;
            const pending = Number.parseInt(item.dataset.adminPending || '0', 10) || 0;
            const total = Number.parseInt(item.dataset.adminTotal || '0', 10) || 0;
            const overdueCount = Number.parseInt(item.dataset.adminOverdueCount || '0', 10) || 0;
            const overdue = item.dataset.adminOverdue === 'true' || overdueCount > 0;
            const hasStats = item.dataset.adminTotal !== undefined;
            const labelEl = item.querySelector('.fi-sidebar-item-label');
            const label = (labelEl?.textContent || '').replace(/\s+/g, ' ').trim();
            if (!label) return;
            const badgeCtn = item.querySelector('.fi-sidebar-item-badge-ctn');
            if (badgeCtn) {
                let chip = badgeCtn.querySelector('.admin-nav-pending');
                if (pending > 0) {
                    if (!chip) {
                        chip = document.createElement('span');
                        chip.className = 'admin-nav-pending';
                        chip.setAttribute('aria-hidden', 'true');
                        badgeCtn.insertBefore(chip, badgeCtn.firstChild);
                    }
                    chip.textContent = `${formatNumber(pending)} chờ`;
                    chip.classList.toggle('is-danger', overdue);
                    chip.hidden = false;
                } else if (chip) {
                    chip.remove();
                }
                const totalBadge = badgeCtn.querySelector('.fi-badge');
                if (totalBadge) {
                    totalBadge.classList.add('admin-nav-total');
                    if (pending > 0) totalBadge.setAttribute('aria-hidden', 'true');
                }
            }
            let fullLabel = label;
            if (hasStats) {
                fullLabel += ` — Tổng ${formatNumber(total)}`;
                if (pending > 0) {
                    fullLabel += ` · ${formatNumber(pending)} chờ`;
                    if (overdueCount > 0) fullLabel += ` (${formatNumber(overdueCount)} quá hạn)`;
                }
            }
            link.dataset.adminFullLabel = fullLabel;
            link.dataset.adminTooltip = fullLabel;
            applySidebarLinkLabel(link);
        });

        sidebar.querySelectorAll('.fi-sidebar-group').forEach((group) => {
            const label = group.dataset.groupLabel || '';
            if (!label) return;
            const items = Array.from(group.querySelectorAll('.fi-sidebar-item'));
            const pending = items.some((item) => (Number.parseInt(item.dataset.adminPending || '0', 10) || 0) > 0);
            group.classList.toggle('admin-has-pending', pending);

            const button = group.querySelector('.fi-sidebar-group-btn');
            if (button) {
                let dot = button.querySelector('.admin-group-dot');
                if (pending && !dot) {
                    dot = document.createElement('span');
                    dot.className = 'admin-group-dot';
                    dot.setAttribute('aria-label', 'Có mục đang chờ xử lý');
                    dot.title = 'Có mục đang chờ xử lý';
                    const collapseBtn = button.querySelector('.fi-sidebar-group-collapse-btn');
                    button.insertBefore(dot, collapseBtn || null);
                } else if (!pending && dot) {
                    dot.remove();
                }
            }

            const dropdownBtn = group.querySelector('.fi-sidebar-group-dropdown-trigger-btn');
            if (dropdownBtn) {
                const statsItems = items.filter((item) => item.dataset.adminTotal !== undefined);
                let fullGroupLabel = label;
                if (statsItems.length > 0) {
                    let groupTotal = 0;
                    let groupPending = 0;
                    let groupOverdue = 0;
                    statsItems.forEach((item) => {
                        groupTotal += Number.parseInt(item.dataset.adminTotal || '0', 10) || 0;
                        groupPending += Number.parseInt(item.dataset.adminPending || '0', 10) || 0;
                        groupOverdue += Number.parseInt(item.dataset.adminOverdueCount || '0', 10) || 0;
                    });
                    fullGroupLabel = `${label} — Tổng ${formatNumber(groupTotal)}`;
                    if (groupPending > 0) fullGroupLabel += ` · ${formatNumber(groupPending)} chờ`;
                    if (groupOverdue > 0) fullGroupLabel += ` (${formatNumber(groupOverdue)} quá hạn)`;
                }
                dropdownBtn.dataset.adminFullLabel = fullGroupLabel;
                dropdownBtn.setAttribute('aria-label', fullGroupLabel);
                dropdownBtn.setAttribute('title', fullGroupLabel);
                if (dropdownBtn._tippy && typeof dropdownBtn._tippy.setContent === 'function') {
                    dropdownBtn._tippy.setContent(fullGroupLabel);
                }
            }
        });

        sidebar.querySelectorAll('a.fi-dropdown-list-item[data-admin-total]').forEach((anchor) => {
            const pending = Number.parseInt(anchor.dataset.adminPending || '0', 10) || 0;
            const total = Number.parseInt(anchor.dataset.adminTotal || '0', 10) || 0;
            const overdueCount = Number.parseInt(anchor.dataset.adminOverdueCount || '0', 10) || 0;
            const overdue = anchor.dataset.adminOverdue === 'true' || overdueCount > 0;
            const labelEl = anchor.querySelector('.fi-dropdown-list-item-label');
            const label = (labelEl?.textContent || '').replace(/\s+/g, ' ').trim();
            if (!label) return;
            let fullLabel = `${label} — Tổng ${formatNumber(total)}`;
            if (pending > 0) {
                fullLabel += ` · ${formatNumber(pending)} chờ`;
                if (overdueCount > 0) fullLabel += ` (${formatNumber(overdueCount)} quá hạn)`;
            }
            anchor.setAttribute('aria-label', fullLabel);
            anchor.setAttribute('title', fullLabel);
            const badge = anchor.querySelector('.fi-badge');
            let chip = anchor.querySelector('.admin-nav-pending');
            if (pending > 0) {
                if (!chip) {
                    chip = document.createElement('span');
                    chip.className = 'admin-nav-pending';
                    chip.setAttribute('aria-hidden', 'true');
                    anchor.insertBefore(chip, badge || null);
                }
                chip.textContent = `${formatNumber(pending)} chờ`;
                chip.classList.toggle('is-danger', overdue);
                chip.hidden = false;
            } else if (chip) {
                chip.remove();
            }
            if (badge) badge.setAttribute('aria-hidden', 'true');
        });
    }

    function applySidebarLinkLabel(link) {
        const full = link.dataset.adminFullLabel;
        if (!full) return;
        link.setAttribute('aria-label', full);
        if (link._tippy && typeof link._tippy.setContent === 'function') {
            link._tippy.setContent(full);
        } else if (link.getAttribute('title') !== full) {
            link.setAttribute('title', full);
        }
    }

    function scheduleSidebarTooltipSync() {
        [40, 180, 500].forEach((delay) => {
            window.setTimeout(() => {
                if (!document.querySelector('.fi-main-sidebar')) return;
                applySidebarAriaLabels();
                renderPinned();
            }, delay);
        });
    }

    function renderPinned() {
        const nav = document.querySelector('.fi-main-sidebar .fi-sidebar-nav-groups');
        if (!nav) return;
        const pinned = (state.pinned || []).filter((key) => entries.some((entry) => entry.key === key) && key !== 'overview');
        const currentPath = normalizePath(window.location.pathname);
        const signature = JSON.stringify([pinned, state.pinnedCollapsed === true, currentPath, entries.length]);
        const existingWrap = nav.querySelector('.admin-pinned-wrap');
        if (signature === lastPinnedSignature && (pinned.length === 0 ? !existingWrap : existingWrap)) return;
        lastPinnedSignature = signature;
        nav.querySelectorAll('.admin-pinned-wrap').forEach((node) => node.remove());
        if (pinned.length === 0) return;

        const wrap = document.createElement('li');
        wrap.className = 'admin-pinned-wrap';
        wrap.setAttribute('role', 'presentation');
        wrap.dataset.adminPinnedWrap = 'true';

        const expanded = !state.pinnedCollapsed;
        const toggleId = 'admin-pinned-subnav';
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'admin-pinned-toggle';
        toggle.dataset.adminAction = 'toggle-pinned';
        toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        toggle.setAttribute('aria-controls', toggleId);
        toggle.innerHTML = `${svgIcon('pin')}<span class="admin-pinned-toggle__label">Đã ghim</span><span class="admin-pinned-toggle__tail">${svgIcon(expanded ? 'chevronDown' : 'chevronRight')}</span>`;

        const subnav = document.createElement('div');
        subnav.className = 'admin-pinned-subnav';
        subnav.id = toggleId;
        subnav.hidden = !expanded;

        pinned.forEach((key) => {
            const entry = entries.find((item) => item.key === key);
            if (!entry) return;
            const row = document.createElement('div');
            row.className = 'admin-pinline';
            const link = document.createElement('a');
            link.className = 'admin-pinned-link';
            link.href = entry.url;
            link.dataset.adminSpaLink = 'true';
            link.setAttribute('aria-label', entry.label);
            const entryPath = normalizePath(entry.path || pathnameOf(entry.url));
            if (currentPath === entryPath) {
                link.classList.add('is-active');
                link.setAttribute('aria-current', 'page');
            }
            const text = document.createElement('span');
            text.className = 'admin-pinned-label';
            text.textContent = entry.label;
            link.appendChild(text);
            const unpin = document.createElement('button');
            unpin.type = 'button';
            unpin.className = 'admin-pinline__unpin';
            unpin.dataset.adminAction = 'unpin';
            unpin.dataset.pinKey = key;
            unpin.setAttribute('aria-label', `Bỏ ghim ${entry.label}`);
            unpin.setAttribute('title', `Bỏ ghim ${entry.label}`);
            unpin.innerHTML = svgIcon('x');
            row.appendChild(link);
            row.appendChild(unpin);
            subnav.appendChild(row);
        });

        wrap.appendChild(toggle);
        wrap.appendChild(subnav);

        const overviewGroup = nav.querySelector('.fi-sidebar-group[data-group-label=""]');
        if (overviewGroup && overviewGroup.parentElement === nav) {
            overviewGroup.insertAdjacentElement('afterend', wrap);
        } else {
            nav.insertBefore(wrap, nav.firstChild);
        }
    }

    function enhanceSidebarSeparators() {
        const nav = document.querySelector('.fi-main-sidebar .fi-sidebar-nav-groups');
        if (!nav) return;
        nav.querySelectorAll('.admin-nav-sep').forEach((sep) => sep.remove());
        const separatorGroups = ['Affiliate', 'Nội dung & Blog', 'Pháp lý & Riêng tư'];
        separatorGroups.forEach((label) => {
            const group = nav.querySelector(`.fi-sidebar-group[data-group-label="${label}"]`);
            if (!group) return;
            const sep = document.createElement('li');
            sep.className = 'admin-nav-sep';
            sep.setAttribute('role', 'presentation');
            sep.innerHTML = '<div class="admin-nav-sep__line"></div>';
            group.parentElement.insertBefore(sep, group);
        });
        // The search plus overview are rendered before groups; add a separator before the first business group too.
        const firstGroup = nav.querySelector('.fi-sidebar-group[data-group-label="Đơn hàng & Hoàn tiền"]');
        const pinnedWrap = nav.querySelector('.admin-pinned-wrap');
        const anchor = pinnedWrap || nav.querySelector('.fi-sidebar-group[data-group-label=""]');
        if (firstGroup && anchor) {
            const sep = document.createElement('li');
            sep.className = 'admin-nav-sep admin-nav-sep--top';
            sep.setAttribute('role', 'presentation');
            sep.innerHTML = '<div class="admin-nav-sep__line"></div>';
            anchor.insertAdjacentElement('afterend', sep);
        }
    }

    function updateFooter() {
        if (pendingNativeHistoryRead || returningFromDeclinedTraversal) return;
        const footer = document.querySelector('[data-admin-sidebar-footer]');
        if (!footer) return;
        const desktop = window.innerWidth > 1000;
        const prefs = currentVisualPrefs();
        const collapsed = prefs.sidebarDesktop === 'collapsed';
        const settingsLink = footer.querySelector('[data-admin-footer-settings]');
        if (settingsLink) {
            settingsLink.classList.toggle('is-active', isSettingsPage());
            settingsLink.setAttribute('aria-current', isSettingsPage() ? 'page' : 'false');
            if (!isSettingsPage()) settingsLink.removeAttribute('aria-current');
        }
        const toggleBtn = footer.querySelector('[data-admin-action="toggle-sidebar"]');
        if (toggleBtn) {
            toggleBtn.hidden = !desktop;
            const label = collapsed ? 'Mở rộng thanh bên' : 'Thu gọn thanh bên';
            toggleBtn.setAttribute('aria-label', label);
            toggleBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            toggleBtn.classList.toggle('is-collapsed', collapsed);
            const span = toggleBtn.querySelector('[data-footer-label]');
            if (span) span.textContent = label;
        }
        const closeBtn = footer.querySelector('[data-admin-action="close-mobile-nav"]');
        if (closeBtn) closeBtn.hidden = true;
    }

    function applyGroupBehaviorOnNavigation(isPathChange) {
        const store = getSidebarStore();
        if (!store) return;
        const prefs = currentVisualPrefs();
        if (prefs.groupBehavior === 'expand_all') {
            if (isPathChange) {
                // Temporary collapse state survives navigation within this session but not reload.
                Array.from(expandAllCollapsed).forEach((label) => {
                    if (!groupLabelSet.has(label)) expandAllCollapsed.delete(label);
                });
            }
            setStoreCollapsedGroups(Array.from(expandAllCollapsed));
            updateFooter();
            return;
        }
        let desired = Array.isArray(state.collapsedGroups) ? state.collapsedGroups.slice() : [];
        if (isPathChange) {
            const activeGroup = document.querySelector('.fi-main-sidebar .fi-sidebar-group.fi-active[data-group-label]');
            const activeLabel = activeGroup?.dataset.groupLabel || '';
            if (activeLabel && desired.includes(activeLabel)) {
                desired = desired.filter((label) => label !== activeLabel);
                state.collapsedGroups = desired;
                persistState();
            }
        }
        setStoreCollapsedGroups(desired);
        updateFooter();
    }

    function bindAlpineSidebar() {
        if (window.__adminSidebarBound) return;
        const store = getSidebarStore();
        if (!window.Alpine || !store) return;
        window.__adminSidebarBound = true;
        try {
            window.Alpine.effect(() => {
                const alpineStore = getSidebarStore();
                if (!alpineStore) return;
                const collapsed = alpineStore.collapsedGroups;
                const open = alpineStore.isOpen;
                if (!syncingStoreGroups) {
                    const clean = Array.isArray(collapsed) ? collapsed.filter((label) => groupLabelSet.has(label)) : [];
                    const prefs = currentVisualPrefs();
                    if (prefs.groupBehavior === 'expand_all') {
                        expandAllCollapsed = new Set(clean);
                    } else if (!isSettingsPage()) {
                        if (JSON.stringify(clean) !== JSON.stringify(state.collapsedGroups)) {
                            state.collapsedGroups = clean;
                            persistState();
                            updateFooter();
                        }
                    }
                }
                if (open !== undefined) {
                    updateFooter();
                    document.body.classList.toggle('admin-drawer-open', window.innerWidth <= 1000 && Boolean(alpineStore.isOpen));
                    const backdrop = document.querySelector('[data-admin-drawer-backdrop]');
                    if (backdrop) backdrop.hidden = !(window.innerWidth <= 1000 && Boolean(alpineStore.isOpen));
                }
            });
        } catch {
            // Ignore reactive binding failure.
        }
        updateFooter();
    }

    function ensureDrawerBackdrop() {
        if (document.querySelector('[data-admin-drawer-backdrop]')) return;
        const backdrop = document.createElement('div');
        backdrop.className = 'admin-drawer-backdrop';
        backdrop.dataset.adminDrawerBackdrop = '';
        backdrop.hidden = true;
        backdrop.addEventListener('click', () => closeMobileDrawer(true));
        document.body.appendChild(backdrop);
    }

    function ensureMobileDrawerHead() {
        const nav = document.querySelector('.fi-main-sidebar .fi-sidebar-nav');
        if (!nav || nav.querySelector('.admin-drawer-head')) return;
        const head = document.createElement('div');
        head.className = 'admin-drawer-head';
        const brandLink = document.querySelector('.admin-brand-link');
        if (brandLink) {
            const clone = brandLink.cloneNode(true);
            clone.classList.add('admin-drawer-brand');
            head.appendChild(clone);
        }
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'admin-ico-btn admin-drawer-close';
        close.setAttribute('aria-label', 'Đóng menu');
        close.innerHTML = svgIcon('x');
        close.addEventListener('click', () => closeMobileDrawer(true));
        head.appendChild(close);
        nav.prepend(head);
    }

    function openMobileDrawer() {
        const store = getSidebarStore();
        if (!store) return;
        const trigger = document.querySelector('[data-admin-action="open-sidebar"]');
        store.open(trigger);
        ensureDrawerBackdrop();
        document.body.classList.add('admin-drawer-open');
        const backdrop = document.querySelector('[data-admin-drawer-backdrop]');
        if (backdrop) backdrop.hidden = false;
    }

    function closeMobileDrawer(restoreFocus = false) {
        const store = getSidebarStore();
        if (store?.close) store.close();
        document.body.classList.remove('admin-drawer-open');
        const backdrop = document.querySelector('[data-admin-drawer-backdrop]');
        if (backdrop) backdrop.hidden = true;
        if (restoreFocus) {
            const trigger = document.querySelector('[data-admin-action="open-sidebar"]');
            trigger?.focus?.();
        }
    }

    function saveReturnContext(targetPath = null) {
        if (!isOverviewPage()) return;
        const params = new URLSearchParams(window.location.search);
        const rawDays = Number(params.get('days'));
        const period = [7, 14, 30, 90].includes(rawDays) ? rawDays : 30;
        const context = {
            url: window.location.href,
            period,
            scrollY: window.scrollY || 0,
        };
        const resolvedTarget = targetPath || pendingNavigationTarget;
        if (resolvedTarget) context.targetPath = resolvedTarget;
        writeAuxSession(config.returnKey, JSON.stringify(context));
    }

    function readReturnContext() {
        const raw = readAuxSession(config.returnKey);
        if (!raw) return null;
        try {
            const parsed = JSON.parse(raw);
            if (!parsed || typeof parsed !== 'object' || typeof parsed.url !== 'string') return null;
            return parsed;
        } catch {
            return null;
        }
    }

    function getOverviewBackLink(rawUrl) {
        const url = new URL(rawUrl, window.location.href);
        const path = normalizePath(url.pathname);
        const context = readReturnContext();
        const targetPath = context?.targetPath ? normalizePath(context.targetPath) : null;
        const matchesContextTarget = Boolean(
            targetPath
            && path !== OVERVIEW_PATH
            && (path === targetPath || path.startsWith(`${targetPath}/`)),
        );
        const fromOverview = url.searchParams.get('from') === 'overview' || matchesContextTarget;
        if (!fromOverview || path === OVERVIEW_PATH || path === SETTINGS_PATH) return null;
        return {
            href: context?.url && matchesContextTarget ? context.url : (config.overviewUrl || PANEL_PATH),
            period: context?.period ? Number(context.period) : null,
        };
    }

    // The incoming skeleton reserves this same slot without adding a second focusable link.
    window.__adminPrefsHasOverviewReturnLink = (url) => Boolean(getOverviewBackLink(url));

    function renderBackLink() {
        if (pendingNativeHistoryRead || returningFromDeclinedTraversal) return;
        const slot = document.getElementById('admin-back-overview-slot');
        if (!slot) return;
        const back = getOverviewBackLink(window.location.href);
        if (!back) {
            if (!slot.hidden || slot.childNodes.length > 0) {
                slot.hidden = true;
                slot.replaceChildren();
            }
            return;
        }
        const { href, period } = back;
        const fullLabel = period ? `Quay lại Tổng quan (kỳ ${period} ngày)` : 'Quay lại Tổng quan';
        const resolvedHref = new URL(href, window.location.href).href;
        const existing = slot.querySelector('a.admin-back-link');
        if (existing) {
            if (existing.getAttribute('href') !== resolvedHref) existing.setAttribute('href', resolvedHref);
            existing.dataset.adminAction = 'back-to-overview';
            if (existing.getAttribute('aria-label') !== fullLabel) existing.setAttribute('aria-label', fullLabel);
            if (existing.getAttribute('title') !== fullLabel) existing.setAttribute('title', fullLabel);
            if (!existing.querySelector('span')) {
                existing.insertAdjacentHTML('beforeend', '<span>Quay lại</span>');
            }
            if (slot.hidden) slot.hidden = false;
            return;
        }
        const link = document.createElement('a');
        link.className = 'admin-back-link';
        link.href = resolvedHref;
        link.dataset.adminAction = 'back-to-overview';
        link.innerHTML = `${svgIcon('arrowLeft')}<span>Quay lại</span>`;
        link.setAttribute('aria-label', fullLabel);
        link.setAttribute('title', fullLabel);
        slot.replaceChildren(link);
        slot.hidden = false;
    }

    function restoreOverviewScroll(y) {
        if (typeof y !== 'number' || y <= 0) return;
        const targets = [0, 60, 180, 360];
        targets.forEach((delay) => {
            window.setTimeout(() => {
                if (!isOverviewPage()) return;
                window.scrollTo(0, y);
                if (Math.abs(window.scrollY - y) > 4) {
                    window.scrollTo(0, y);
                }
            }, delay);
        });
    }

    function isInternalAdminUrl(url) {
        const target = new URL(url, window.location.origin);
        if (target.origin !== window.location.origin) return false;
        const path = normalizePath(target.pathname);
        if (path !== PANEL_PATH && !path.startsWith(`${PANEL_PATH}/`)) return false;
        if (path === `${PANEL_PATH}/login` || path.startsWith(`${PANEL_PATH}/login/`) || path === `${PANEL_PATH}/logout`) return false;
        if (path === `${PANEL_PATH}/shopee-worker-console` || path.startsWith(`${PANEL_PATH}/shopee-worker-console/`)) return false;
        if (path === `${PANEL_PATH}/gmail-smtp/save`) return false;
        if (path.startsWith(`${PANEL_PATH}/analytics`) && path.includes('export')) return false;
        return true;
    }

    function navigateAdmin(url) {
        const target = new URL(url, window.location.href);
        if (!isInternalAdminUrl(target.href)) {
            window.location.assign(target.href);
            return;
        }
        if (typeof window.Livewire?.navigate === 'function') {
            window.Livewire.navigate(target.href);
        } else {
            window.location.assign(target.href);
        }
    }

    function getSettingsSection() {
        const section = new URLSearchParams(window.location.search).get('section');
        return ['theme', 'font', 'navigation', 'tables'].includes(section) ? section : null;
    }

    function scrollToSettingsSection(section) {
        if (!section) return;
        window.setTimeout(() => {
            const target = document.querySelector(`[data-settings-section="${section === 'font' ? 'theme' : section}"]`);
            if (!target) return;
            const heading = target.querySelector('h2');
            if (heading) {
                heading.setAttribute('tabindex', '-1');
                heading.scrollIntoView({ block: 'start' });
                heading.focus({ preventScroll: true });
            } else {
                target.scrollIntoView({ block: 'start' });
            }
        }, 60);
    }

    function jumpToSettingsSection(search) {
        const current = new URL(window.location.href);
        const next = new URL(search, window.location.href);
        const section = next.searchParams.get('section');
        if (next.searchParams.toString() !== current.searchParams.toString()) {
            window.history.replaceState(window.history.state, '', `${current.pathname}${next.search}`);
            rememberDirtyHistoryOrigin();
        }
        scrollToSettingsSection(['theme', 'font', 'navigation', 'tables'].includes(section) ? section : null);
    }

    // Native traversal changes the browser's entry BEFORE popstate. Record
    // the actual committed settings entry rather than inferring it from its URL.
    function historyEntry() {
        const native = window.navigation?.currentEntry;
        if (native && Number.isSafeInteger(native.index) && native.index >= 0) {
            return { index: native.index, key: native.key, url: window.location.href };
        }
        const index = window.history.state?.[HISTORY_INDEX];
        return Number.isSafeInteger(index) ? { index, key: null, url: window.location.href } : null;
    }

    function rememberDirtyHistoryOrigin() {
        if (dirtyFields.size > 0 && isSettingsPage() && !returningToDirtyOrigin) {
            dirtyHistoryOrigin = historyEntry();
        }
    }

    function sameHistoryEntry(a, b) {
        return a && b && a.index === b.index && (!a.key || !b.key || a.key === b.key);
    }

    function rememberCommittedHistoryEntry() {
        if (!returningToDirtyOrigin && !returningFromDeclinedTraversal && !nativeTraversal && !pendingNativeHistoryRead) {
            committedHistoryEntry = historyEntry();
        }
    }

    // Older engines lack Navigation.currentEntry. Stamp only the app's ordinary
    // history state, retaining Livewire's alpine metadata and real stack entries.
    function installHistoryIndexFallback() {
        if (window.navigation?.currentEntry) return;
        const history = window.history;
        const push = history.pushState.bind(history);
        const replace = history.replaceState.bind(history);
        const indexOf = () => Number.isSafeInteger(history.state?.[HISTORY_INDEX])
            ? history.state[HISTORY_INDEX] : 0;
        const tagged = (data, index) => ({ ...(data ?? {}), [HISTORY_INDEX]: index });
        if (!historyEntry()) replace(tagged(history.state, 0), '', window.location.href);
        history.pushState = (data, unused, url) => push(tagged(data, indexOf() + 1), unused, url);
        history.replaceState = (data, unused, url) => {
            replace(tagged(data, indexOf()), unused, url);
            rememberDirtyHistoryOrigin();
            rememberCommittedHistoryEntry();
        };
    }

    function requestNativeHistoryLeave(target, trigger = null) {
        openLeaveDialog(target.url, trigger, target);
    }

    function returnNativeTraversal(traversal) {
        returningFromDeclinedTraversal = traversal;
        // Schedule after the complete native event, including the vendor's
        // snapshot bookkeeping. Re-check the actual position before moving.
        window.setTimeout(() => {
            if (returningFromDeclinedTraversal !== traversal) return;
            const here = historyEntry();
            if (here && here.index !== traversal.origin.index) {
                window.history.go(traversal.origin.index - here.index);
            }
        }, 0);
    }

    function recoverFailedNativeHistoryRead(rawUrl) {
        const traversal = pendingNativeHistoryRead || nativeTraversal;
        if (!traversal || !sameHistoryEntry(historyEntry(), traversal.target)) return null;
        try {
            if (new URL(rawUrl, window.location.origin).href !== traversal.target.url) return null;
        } catch {
            return null;
        }
        pendingNativeHistoryRead = null;
        if (nativeTraversal === traversal) nativeTraversal = null;

        // The destination was evicted from Livewire's cache. Its GET failed
        // after the address bar moved but before the source DOM was replaced.
        // Repair the real source entry, not just the highlighted menu.
        let resolve;
        let reject;
        const ready = new Promise((accept, fail) => { resolve = accept; reject = fail; });
        ready.catch(() => {}); // The recovery may be dismissed much later.
        const restoring = { ...traversal, preserveRecoveryFocus: true, finishRestore: resolve };
        restoring.restoreTimer = window.setTimeout(() => {
            if (returningFromDeclinedTraversal !== restoring) return;
            returningFromDeclinedTraversal = null;
            reject(new Error('Could not restore the committed admin history entry'));
        }, 5000);
        returnNativeTraversal(restoring);
        return {
            ready,
            retry() {
                const current = historyEntry();
                if (!sameHistoryEntry(current, traversal.origin)) return false;
                const target = traversal.target.key
                    ? window.navigation?.entries().find(entry => entry.key === traversal.target.key)
                    : traversal.target;
                const step = target ? target.index - current.index : 0;
                if (!step) return false;
                window.history.go(step);
                return true;
            },
        };
    }

    function installHistoryLeaveGuard() {
        installHistoryIndexFallback();
        // Use one popstate contract on every engine. Some traversals cannot
        // be canceled beforehand. Restore the existing entry before presenting
        // a custom leave dialog; preserve both stack and Livewire cache.
        rememberCommittedHistoryEntry();
        window.navigation?.addEventListener('currententrychange', (event) => {
            if (event.navigationType === 'replace') {
                rememberDirtyHistoryOrigin();
                rememberCommittedHistoryEntry();
            }
        });

        // Generic Filament forms already own their confirmation. Do not replace
        // it or prompt twice. If that guard declines a native traversal, send
        // the browser back to the committed entry; let Livewire restore its
        // snapshot bookkeeping on arrival, but cancel the actual DOM swap
        // before Filament's confirmation listener sees the restoration.
        document.addEventListener('livewire:navigate', (event) => {
            if (returningFromDeclinedTraversal?.arrived && event.detail?.history) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        }, true);
        window.addEventListener('livewire:navigate', (event) => {
            if (!event.detail?.history) {
                // An accepted ordinary intent supersedes the native read.
                // Keep blocked/declined clicks from discarding its recovery.
                if (!event.defaultPrevented) pendingNativeHistoryRead = null;
                return;
            }
            const traversal = nativeTraversal;
            if (!traversal) return;
            nativeTraversal = null;
            if (!event.defaultPrevented) {
                pendingNativeHistoryRead = event.detail.cached ? null : traversal;
                return;
            }
            pendingNativeHistoryRead = null;
            returnNativeTraversal(traversal);
        });
        window.addEventListener('popstate', (event) => {
            // Capture before Livewire's bubble listener observes a stale URL.
            const here = historyEntry();
            const declined = returningFromDeclinedTraversal;
            if (declined) {
                if (!sameHistoryEntry(here, declined.origin)) {
                    event.stopImmediatePropagation();
                    if (here && here.index !== declined.origin.index) {
                        window.history.go(declined.origin.index - here.index);
                    }
                    return;
                }
                declined.arrived = true;
                // Keep the vendor popstate listener running so its current
                // snapshot key is repaired. Our document capture above vetoes
                // the restore navigation without a second confirm or morph.
                window.setTimeout(() => {
                    if (returningFromDeclinedTraversal !== declined) return;
                    returningFromDeclinedTraversal = null;
                    wasPopState = false;
                    if (declined.restoreTimer) window.clearTimeout(declined.restoreTimer);
                    rememberCommittedHistoryEntry();
                    if (declined.preserveRecoveryFocus) {
                        // Timers from the previous page must not leave its
                        // breadcrumb/footer describing the failed URL.
                        updateTopbarContext();
                        renderBackLink();
                        updateFooter();
                    } else if (declined.focus instanceof HTMLElement && declined.focus.isConnected) {
                        declined.focus.focus({ preventScroll: true });
                    }
                    declined.finishRestore?.();
                }, 0);
                return;
            }
            const restoring = returningToDirtyOrigin;
            if (restoring) {
                event.stopImmediatePropagation();
                if (sameHistoryEntry(here, restoring.origin)) {
                    returningToDirtyOrigin = null;
                    requestNativeHistoryLeave(restoring.target, restoring.focus);
                } else if (here && here.index !== restoring.origin.index) {
                    window.history.go(restoring.origin.index - here.index);
                }
                return;
            }
            if (!dirtyFields.size || bypassLeaveGuard || !dirtyHistoryOrigin || !here || sameHistoryEntry(here, dirtyHistoryOrigin)) {
                wasPopState = true;
                // The vendor event is synchronous during popstate. Record its
                // source in advance so an existing guard's preventDefault()
                // means Stay instead of a changed URL with the old form.
                const origin = committedHistoryEntry;
                nativeTraversal = origin && here && origin.index !== here.index
                    ? { origin, target: here, focus: document.activeElement, arrived: false }
                    : null;
                const attempt = nativeTraversal;
                // Native event propagation checkpoints microtasks between
                // capture and bubble listeners. Keep the attempt alive for
                // the full dispatch (clean up only in the next task).
                window.setTimeout(() => {
                    if (nativeTraversal === attempt) nativeTraversal = null;
                }, 0);
                return;
            }
            event.stopImmediatePropagation();
            // The browser already moved, but Livewire hasn't seen the event.
            // Traverse back to the exact origin; never push/replace an entry or
            // replay navigation until the administrator explicitly discards.
            returningToDirtyOrigin = {
                origin: dirtyHistoryOrigin,
                target: here,
                focus: document.activeElement,
            };
            window.history.go(dirtyHistoryOrigin.index - here.index);
        }, true);
    }

    function openLeaveDialog(url, trigger = null, traversal = null) {
        pendingLeaveUrl = url;
        pendingLeaveTraversal = traversal;
        const dialog = document.getElementById('admin-leave-dialog');
        if (!dialog) {
            if (traversal) {
                pendingLeaveUrl = null;
                pendingLeaveTraversal = null;
                showToast('Không thể mở xác nhận. Bản nháp vẫn được giữ.', 'warning');
                return;
            }
            discardDraftForNavigation();
            if (url) navigateAdmin(url);
            return;
        }
        if (!dialog.open) {
            modalReturnFocus = (trigger instanceof HTMLElement && trigger.isConnected)
                ? trigger
                : (document.activeElement instanceof HTMLElement ? document.activeElement : null);
            dialog.showModal();
            const stay = dialog.querySelector('[data-admin-action="leave-stay"]');
            stay?.focus?.();
        } else if (!traversal && trigger instanceof HTMLElement && trigger.isConnected) {
            modalReturnFocus = trigger;
        }
    }

    function closeLeaveDialog(restoreFocus = true) {
        const dialog = document.getElementById('admin-leave-dialog');
        if (!dialog) return;
        if (dialog.open) dialog.close();
        if (restoreFocus && modalReturnFocus && modalReturnFocus.isConnected) {
            modalReturnFocus.focus({ preventScroll: true });
        }
        modalReturnFocus = null;
    }

    function openRestoreDialog() {
        const dialog = document.getElementById('admin-restore-dialog');
        if (!dialog) return;
        if (!dialog.open) {
            modalReturnFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
            dialog.showModal();
            dialog.querySelector('[data-admin-action="cancel-restore"]')?.focus?.();
        }
    }

    function closeRestoreDialog(restoreFocus = true) {
        const dialog = document.getElementById('admin-restore-dialog');
        if (!dialog) return;
        if (dialog.open) dialog.close();
        if (restoreFocus && modalReturnFocus && modalReturnFocus.isConnected) {
            modalReturnFocus.focus({ preventScroll: true });
        }
        modalReturnFocus = null;
    }

    function openExampleDialog() {
        const dialog = document.getElementById('admin-example-dialog');
        if (!dialog) return;
        const inputValue = (document.getElementById('admin-demo-input')?.value || 'RT-0837').trim() || 'RT-0837';
        const codeEl = document.getElementById('admin-example-dialog-code');
        if (codeEl) codeEl.textContent = inputValue;
        if (!dialog.open) {
            modalReturnFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
            dialog.showModal();
            dialog.querySelector('[data-admin-action="close-example-dialog"]')?.focus?.();
        }
    }

    function closeExampleDialog(restoreFocus = true) {
        const dialog = document.getElementById('admin-example-dialog');
        if (!dialog) return;
        if (dialog.open) dialog.close();
        if (restoreFocus && modalReturnFocus && modalReturnFocus.isConnected) {
            modalReturnFocus.focus({ preventScroll: true });
        }
        modalReturnFocus = null;
    }

    function discardDraftForNavigation() {
        draft = null;
        dirtyFields = new Set();
        dirtyHistoryOrigin = null;
        applyVisualPrefs(state.prefs);
        syncFilamentKeys();
    }

    function clampFontSize(value) {
        const number = Number(value);
        if (!Number.isFinite(number)) return DEFAULTS.fontSize;
        return Math.max(13, Math.min(20, Math.round(number)));
    }

    function normalizeDraftValue(field, value) {
        if (field === 'fontSize') return clampFontSize(value);
        if (field === 'pageSize') {
            const number = Number(value);
            return ALLOWED.pageSizes.includes(number) ? number : state.prefs.pageSize;
        }
        if (field === 'fontFamily' && ALLOWED.fontFamily.includes(value)) return value;
        if (field === 'density' && ALLOWED.density.includes(value)) return value;
        if (field === 'mode' && ALLOWED.mode.includes(value)) return value;
        if (field === 'accent' && ALLOWED.accent.includes(value)) return value;
        if (field === 'sidebarDesktop' && ALLOWED.sidebarDesktop.includes(value)) return value;
        if (field === 'groupBehavior' && ALLOWED.groupBehavior.includes(value)) return value;
        if (field === 'startPage' && startPageKeys.has(value)) return value;
        return state.prefs[field];
    }

    function recomputeDirty() {
        if (!isSettingsPage() || !draft) {
            dirtyFields = new Set();
            return;
        }
        const next = new Set();
        PREFS_FIELDS.forEach((field) => {
            if (draft[field] !== state.prefs[field]) next.add(field);
        });
        dirtyFields = next;
        rememberDirtyHistoryOrigin();
    }

    function setDraftField(field, rawValue) {
        if (!isSettingsPage()) return;
        if (!draft) draft = cloneValue(state.prefs);
        const value = normalizeDraftValue(field, rawValue);
        draft[field] = value;
        recomputeDirty();
        applyVisualPrefs(draft, field === 'sidebarDesktop');
        updateSettingsControlsFromDraft();
        updateDirtyMarkers();
        refreshPreviewText();
        updateSaveBar();
    }

    function setSavedPref(field, rawValue) {
        const value = normalizeDraftValue(field, rawValue);
        state.prefs[field] = value;
        persistState();
        applyVisualPrefs(state.prefs, field === 'sidebarDesktop');
        if (field === 'sidebarDesktop') syncFilamentKeys();
    }

    function updateSettingsControlsFromDraft() {
        if (!draft) return;
        document.querySelectorAll('[data-admin-setting]').forEach((control) => {
            const field = control.dataset.adminSetting;
            if (!PREFS_FIELDS.includes(field)) return;
            if (control.tagName === 'BUTTON') {
                control.setAttribute('aria-pressed', String(draft[field]) === String(control.dataset.value) ? 'true' : 'false');
            } else if (control.tagName === 'SELECT') {
                const value = String(draft[field]);
                if (Array.from(control.options).some((option) => option.value === value)) {
                    control.value = value;
                }
            }
        });
        const valueEl = document.getElementById('admin-font-size-value');
        if (valueEl) valueEl.textContent = `${draft.fontSize} px`;
        const dec = document.querySelector('[data-admin-action="font-dec"]');
        const inc = document.querySelector('[data-admin-action="font-inc"]');
        if (dec) dec.disabled = draft.fontSize <= 13;
        if (inc) inc.disabled = draft.fontSize >= 20;
    }

    function updateDirtyMarkers() {
        document.querySelectorAll('.admin-settings [data-setting-row]').forEach((row) => {
            row.classList.toggle('is-dirty', dirtyFields.has(row.dataset.settingRow));
        });
    }

    function refreshPreviewText() {
        if (!draft) return;
        const meta = document.getElementById('admin-preview-meta');
        const hint = document.getElementById('admin-preview-hint');
        const baseText = `Cỡ chữ ${draft.fontSize} px · ${FONT_LABELS[draft.fontFamily] || draft.fontFamily} · ${DENSITY_LABELS[draft.density] || draft.density} · ${MODE_LABELS[draft.mode] || draft.mode} · ${ACCENT_LABELS[draft.accent] || draft.accent} · Mở đầu: ${startPages.find((page) => page.key === draft.startPage)?.label || 'Tổng quan'}`;
        if (meta) meta.textContent = baseText;
        if (hint) hint.textContent = dirtyFields.size > 0 ? 'Đang xem thử. Hãy lưu để giữ thay đổi.' : 'Mẫu dùng cùng cỡ chữ và màu với giao diện hiện tại.';
    }

    function updateSaveBar() {
        const bar = document.getElementById('admin-save-bar');
        if (!bar) return;
        const dirty = isSettingsPage() && dirtyFields.size > 0;
        bar.classList.toggle('is-dirty', dirty);
        const cancel = bar.querySelector('[data-admin-action="cancel-settings"]');
        const save = bar.querySelector('[data-admin-action="save-settings"]');
        if (cancel) cancel.disabled = !dirty;
        if (save) save.disabled = !dirty;
    }

    function initSettingsPage() {
        if (!isSettingsPage()) {
            if (draft) discardDraftForNavigation();
            return;
        }
        if (!draft) {
            draft = cloneValue(state.prefs);
            dirtyFields = new Set();
        }
        updateSettingsControlsFromDraft();
        updateDirtyMarkers();
        refreshPreviewText();
        updateSaveBar();
        applyVisualPrefs(draft);
        scrollToSettingsSection(getSettingsSection());
    }

    function saveSettings() {
        if (!isSettingsPage() || !draft) return;
        recomputeDirty();
        if (dirtyFields.size === 0) {
            showToast('Thiết lập đang ở mặc định — không có thay đổi cần lưu.', 'info');
            return;
        }
        const dirtyPatch = {};
        dirtyFields.forEach((field) => {
            if (PREFS_FIELDS.includes(field)) dirtyPatch[field] = draft[field];
        });
        const latestRaw = readStoredRaw();
        const latest = latestRaw && typeof latestRaw === 'object' ? latestRaw : cloneValue(state);
        const latestPrefs = latest.prefs && typeof latest.prefs === 'object' ? latest.prefs : cloneValue(state.prefs);
        const mergedPrefs = { ...state.prefs, ...latestPrefs, ...dirtyPatch };
        mergedPrefs.fontSize = clampFontSize(mergedPrefs.fontSize);
        if (!ALLOWED.fontFamily.includes(mergedPrefs.fontFamily)) mergedPrefs.fontFamily = DEFAULTS.fontFamily;
        if (!ALLOWED.density.includes(mergedPrefs.density)) mergedPrefs.density = DEFAULTS.density;
        if (!ALLOWED.mode.includes(mergedPrefs.mode)) mergedPrefs.mode = DEFAULTS.mode;
        if (!ALLOWED.accent.includes(mergedPrefs.accent)) mergedPrefs.accent = DEFAULTS.accent;
        if (!ALLOWED.sidebarDesktop.includes(mergedPrefs.sidebarDesktop)) mergedPrefs.sidebarDesktop = DEFAULTS.sidebarDesktop;
        if (!ALLOWED.groupBehavior.includes(mergedPrefs.groupBehavior)) mergedPrefs.groupBehavior = DEFAULTS.groupBehavior;
        if (!ALLOWED.pageSizes.includes(Number(mergedPrefs.pageSize))) mergedPrefs.pageSize = DEFAULTS.pageSize;
        if (!startPageKeys.has(mergedPrefs.startPage)) mergedPrefs.startPage = 'overview';

        state = {
            version: 1,
            prefs: mergedPrefs,
            tablePrefs: latest.tablePrefs && typeof latest.tablePrefs === 'object' ? latest.tablePrefs : state.tablePrefs,
            pinned: Array.isArray(latest.pinned) ? latest.pinned : state.pinned,
            pinnedCollapsed: typeof latest.pinnedCollapsed === 'boolean' ? latest.pinnedCollapsed : state.pinnedCollapsed,
            collapsedGroups: Array.isArray(latest.collapsedGroups) ? latest.collapsedGroups : state.collapsedGroups,
        };
        draft = cloneValue(state.prefs);
        dirtyFields = new Set();
        const persisted = persistState();
        exposeSavedGetter();
        applyVisualPrefs(state.prefs);
        updateSettingsControlsFromDraft();
        updateDirtyMarkers();
        refreshPreviewText();
        updateSaveBar();
        if (persisted) {
            showToast('Đã lưu thiết lập trên trình duyệt này.', 'success');
        } else {
            markStorageBlocked();
            showToast('Đã áp dụng tạm trong phiên — trình duyệt đang chặn lưu trữ nên thiết lập chưa được lưu bền vững.', 'warning');
        }
    }

    function cancelSettings() {
        if (!isSettingsPage()) return;
        draft = cloneValue(state.prefs);
        dirtyFields = new Set();
        applyVisualPrefs(draft);
        syncFilamentKeys();
        updateSettingsControlsFromDraft();
        updateDirtyMarkers();
        refreshPreviewText();
        updateSaveBar();
        showToast('Đã hủy thay đổi — khôi phục cấu hình đã lưu.', 'info');
    }

    function confirmRestoreDefaults() {
        if (!isSettingsPage()) return;
        if (!draft) draft = cloneValue(state.prefs);
        PREFS_FIELDS.forEach((field) => {
            draft[field] = DEFAULTS[field];
        });
        recomputeDirty();
        closeRestoreDialog(false);
        applyVisualPrefs(draft);
        updateSettingsControlsFromDraft();
        updateDirtyMarkers();
        refreshPreviewText();
        updateSaveBar();
        if (dirtyFields.size > 0) {
            document.querySelector('[data-admin-action="save-settings"]')?.focus?.();
            showToast('Đã đưa mặc định vào bản nháp — chọn Lưu để áp dụng hoặc Hủy để quay lại.', 'info');
        } else {
            showToast('Thiết lập đang ở mặc định — không có thay đổi cần lưu.', 'info');
        }
    }

    function togglePin() {
        const entry = currentPinEntry();
        if (!entry) return;
        const pinned = Array.isArray(state.pinned) ? state.pinned.slice() : [];
        const index = pinned.indexOf(entry.key);
        if (index >= 0) pinned.splice(index, 1);
        else pinned.push(entry.key);
        state.pinned = pinned;
        persistState();
        renderPinned();
        updateTopbarContext();
        updateFooter();
    }

    function unpinKey(key) {
        if (!key) return;
        state.pinned = (state.pinned || []).filter((item) => item !== key);
        persistState();
        renderPinned();
        updateTopbarContext();
        updateFooter();
        const trigger = document.querySelector('[data-admin-action="toggle-pin"]');
        if (trigger && !trigger.hidden) trigger.focus({ preventScroll: true });
    }

    function togglePinnedSection() {
        state.pinnedCollapsed = !state.pinnedCollapsed;
        persistState();
        renderPinned();
        const toggle = document.querySelector('[data-admin-action="toggle-pinned"]');
        toggle?.focus?.({ preventScroll: true });
    }

    function setThemeMode(mode) {
        if (!ALLOWED.mode.includes(mode)) return;
        if (isSettingsPage()) {
            setDraftField('mode', mode);
        } else {
            state.prefs.mode = mode;
            persistState();
            suppressThemeEvent = true;
            try {
                window.dispatchEvent(new CustomEvent('theme-changed', { detail: mode }));
            } finally {
                suppressThemeEvent = false;
            }
            applyVisualPrefs(state.prefs);
        }
        toggleThemeMenu(false);
    }

    function handleThemeChanged(event) {
        if (suppressThemeEvent) return;
        const mode = ALLOWED.mode.includes(event.detail) ? event.detail : null;
        if (!mode) return;
        if (isSettingsPage()) {
            if (!draft) draft = cloneValue(state.prefs);
            if (draft.mode !== mode) setDraftField('mode', mode);
            return;
        }
        if (state.prefs.mode !== mode) {
            state.prefs.mode = mode;
            persistState();
        }
        applyVisualPrefs(state.prefs);
    }

    function handleToggleSidebar() {
        if (window.innerWidth <= 1000) {
            const store = getSidebarStore();
            if (!store) return;
            if (store.isOpen) closeMobileDrawer(true);
            else openMobileDrawer();
            return;
        }
        const next = currentVisualPrefs().sidebarDesktop === 'collapsed' ? 'expanded' : 'collapsed';
        if (isSettingsPage()) setDraftField('sidebarDesktop', next);
        else setSavedPref('sidebarDesktop', next);
    }

    function resolveDirtyLeaveAnchor(event) {
        if (!isSettingsPage() || dirtyFields.size === 0 || bypassLeaveGuard) return null;
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return null;
        if (target.closest('#admin-leave-dialog, #admin-restore-dialog, #admin-example-dialog, #admin-theme-menu')) return null;
        const anchor = target.closest('a[href]');
        if (!anchor || anchor.target === '_blank' || anchor.hasAttribute('download')) return null;
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return null;
        if ('button' in event && event.button !== 0) return null;
        const href = anchor.getAttribute('href');
        if (!href || href.startsWith('#') || href.startsWith('javascript:')) return null;
        let url;
        try {
            url = new URL(href, window.location.href);
        } catch {
            return null;
        }
        if (url.origin !== window.location.origin) return null;
        if (normalizePath(url.pathname) === SETTINGS_PATH) return null;
        return { anchor, url };
    }

    function earlyMousedownGuard(event) {
        const match = resolveDirtyLeaveAnchor(event);
        if (!match) return true;
        return false;
    }

    function earlyClickGuard(event) {
        if (!isSettingsPage() || dirtyFields.size === 0 || bypassLeaveGuard) {
            const mobileLink = event.target instanceof Element ? event.target.closest('.fi-main-sidebar a[href]') : null;
            if (mobileLink && window.innerWidth <= 1000) closeMobileDrawer(false);
            return true;
        }
        const match = resolveDirtyLeaveAnchor(event);
        if (!match) return true;
        event.preventDefault();
        event.stopImmediatePropagation();
        openLeaveDialog(match.url.href, match.anchor);
        return false;
    }

    function earlyNavigateGuard(event, rawUrl) {
        if (!isSettingsPage() || dirtyFields.size === 0 || bypassLeaveGuard) return true;
        if (!rawUrl) return true;
        let target;
        try {
            target = new URL(rawUrl, window.location.href);
        } catch {
            return true;
        }
        if (target.origin !== window.location.origin) return true;
        const targetPath = normalizePath(target.pathname);
        if (targetPath === SETTINGS_PATH) {
            event.preventDefault();
            jumpToSettingsSection(target.search);
            return false;
        }
        if (!isInternalAdminUrl(target.href)) return true;
        event.preventDefault();
        openLeaveDialog(target.href);
        return false;
    }

    function handleAlpineNavigate(event) {
        if (event.defaultPrevented) return;
        if (!isSettingsPage() || dirtyFields.size === 0 || bypassLeaveGuard) return;
        const detailUrl = event.detail?.url;
        if (!detailUrl) return;
        let target;
        try {
            target = new URL(detailUrl, window.location.href);
        } catch {
            return;
        }
        if (target.origin !== window.location.origin) return;
        if (normalizePath(target.pathname) === SETTINGS_PATH) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        openLeaveDialog(target.href);
    }

    function beforeAdminNavigate(url) {
        const target = new URL(url, window.location.href);
        if (isSettingsPage() && normalizePath(target.pathname) === SETTINGS_PATH) {
            jumpToSettingsSection(target.search);
            return false;
        }
        if (isSettingsPage() && dirtyFields.size > 0 && !bypassLeaveGuard && isInternalAdminUrl(target.href)) {
            openLeaveDialog(target.href);
            return false;
        }
        return true;
    }

    function initOverviewPlots() {
        document.querySelectorAll('[data-admin-plot]').forEach((el) => {
            if (!el.dataset.adminPlotReady) {
                el.dataset.adminPlotReady = 'true';
                attachPlotEvents(el);
            }
            renderPlot(el);
        });
    }

    function plotColors() {
        return {
            line: getComputedStyle(document.documentElement).getPropertyValue('--plot').trim() || '#0e73ee',
            grid: getComputedStyle(document.documentElement).getPropertyValue('--line').trim() || '#e2e4e7',
            muted: getComputedStyle(document.documentElement).getPropertyValue('--muted').trim() || '#60656c',
            bg: getComputedStyle(document.documentElement).getPropertyValue('--bg').trim() || '#ffffff',
        };
    }

    function plotNiceStep(maxValue) {
        const rawStep = Math.max(1, Number(maxValue || 1)) / 4;
        const magnitude = 10 ** Math.floor(Math.log10(rawStep));
        const normalized = rawStep / magnitude;
        const candidates = [1, 1.5, 2, 2.5, 3, 4, 5, 7.5, 10];
        const base = candidates.find((item) => normalized <= item) || 10;
        return base * magnitude;
    }

    function plotCompact(value, format) {
        if (format !== 'currency') return formatNumber(Math.round(value));
        if (value >= 1000000) return `${String(Number((value / 1000000).toFixed(1))).replace('.', ',')}tr`;
        if (value >= 1000) return `${String(Number((value / 1000).toFixed(1))).replace('.', ',')}k`;
        return formatNumber(Math.round(value));
    }

    function renderPlot(el) {
        const width = el.clientWidth;
        if (width < 60) return;
        let series = [];
        let labels = [];
        try {
            series = JSON.parse(el.dataset.series || '[]');
            labels = JSON.parse(el.dataset.labels || '[]');
        } catch {
            series = [];
        }
        if (!Array.isArray(series) || series.length === 0) return;
        const format = el.dataset.format || 'currency';
        const height = 132;
        const left = format === 'currency' ? 43 : 29;
        const right = width - 9;
        const bottom = 106;
        const topValue = plotNiceStep(el.dataset.max || Math.max(...series, 1)) * 4;
        const count = series.length;
        const colors = plotColors();
        const xAt = (index) => (count === 1 ? left + (right - left) / 2 : left + ((right - left) * index) / (count - 1));
        const yAt = (index) => bottom - (Math.min(topValue, Math.max(0, Number(series[index] || 0))) / topValue) * 95;
        const path = series.map((_, index) => `${index ? 'L' : 'M'}${xAt(index).toFixed(2)},${yAt(index).toFixed(2)}`).join('');

        let marks = '';
        for (let grid = 0; grid < 5; grid += 1) {
            const yy = bottom - (grid * 95) / 4;
            marks += `<path d="M${left},${yy}H${right}" stroke="${colors.grid}" stroke-width="0.85"/><text x="${left - 8}" y="${yy + 3}" text-anchor="end">${plotCompact((topValue / 4) * grid, format)}</text>`;
        }
        const tickCount = Math.min(count, Math.max(2, Math.floor((right - left) / 76) + 1));
        for (let tick = 0; tick < tickCount; tick += 1) {
            const index = Math.round((tick * (count - 1)) / Math.max(1, tickCount - 1));
            const date = String(labels[index] || '').split(' · ')[0];
            marks += `<text x="${xAt(index)}" y="126" text-anchor="${tick === 0 ? 'start' : (tick === tickCount - 1 ? 'end' : 'middle')}">${date}</text>`;
        }
        const gradientId = `admin-plot-wash-${el.id}`;
        el.querySelector('.admin-plot__svg').innerHTML = `<defs><linearGradient id="${gradientId}" x1="0" x2="0" y1="0" y2="1"><stop offset="0%" stop-color="${colors.line}" stop-opacity="0.24"/><stop offset="100%" stop-color="${colors.line}" stop-opacity="0.02"/></linearGradient></defs>${marks}<path d="${path}L${right},${bottom}H${left}Z" fill="url(#${gradientId})"/><path d="${path}" fill="none" stroke="${colors.line}" stroke-width="1.6" stroke-linejoin="round"/><g class="admin-plot__active" hidden><path d="M0,6V${bottom}" stroke="${colors.muted}" stroke-width="1" stroke-dasharray="3 3"/><circle r="4" cx="0" cy="0" stroke="${colors.bg}" stroke-width="2" fill="${colors.line}"/></g>`;
        const svgEl = el.querySelector('.admin-plot__svg');
        svgEl.setAttribute('height', String(height));
        svgEl.setAttribute('width', String(width));
        svgEl.style.fontSize = '11px';
        svgEl.style.fill = colors.muted;
        el.dataset.plotLeft = String(left);
        el.dataset.plotRight = String(right);
        el.dataset.plotBottom = String(bottom);
        el.dataset.plotCount = String(count);
        const active = svgEl.querySelector('.admin-plot__active');
        const tip = el.querySelector('.admin-plot__tip');
        let activeIndex = Math.max(0, count - 1);
        const show = (index, visible = true) => {
            activeIndex = Math.max(0, Math.min(count - 1, index));
            const label = labels[activeIndex] || '';
            el.setAttribute('aria-valuenow', String(activeIndex + 1));
            el.setAttribute('aria-valuetext', label);
            el.dataset.activeIndex = String(activeIndex);
            if (active) {
                active.hidden = !visible;
                if (visible) {
                    const x = xAt(activeIndex);
                    const y = yAt(activeIndex);
                    const line = active.querySelector('path');
                    const circle = active.querySelector('circle');
                    if (line) line.setAttribute('d', `M${x},6V${bottom}`);
                    if (circle) {
                        circle.setAttribute('cx', String(x));
                        circle.setAttribute('cy', String(y));
                    }
                }
            }
            if (tip) {
                tip.hidden = !visible;
                if (visible) {
                    tip.textContent = label;
                    const tipWidth = tip.offsetWidth || 130;
                    tip.style.left = `${Math.max(0, Math.min(width - tipWidth, xAt(activeIndex) + 9))}px`;
                }
            }
        };
        el._plotShow = show;
        show(activeIndex, false);
    }

    function attachPlotEvents(el) {
        const indexFromEvent = (event) => {
            const rect = el.getBoundingClientRect();
            const left = Number(el.dataset.plotLeft || 43);
            const right = Number(el.dataset.plotRight || Math.max(60, rect.width - 9));
            const count = Number(el.dataset.plotCount || 1);
            const ratio = (event.clientX - rect.left - left) / Math.max(1, right - left);
            return Math.round(ratio * (count - 1));
        };
        el.addEventListener('pointermove', (event) => {
            if (!el._plotShow) return;
            el._plotShow(indexFromEvent(event), true);
        });
        el.addEventListener('click', (event) => {
            if (!el._plotShow) return;
            el._plotShow(indexFromEvent(event), true);
        });
        el.addEventListener('pointerleave', () => {
            if (el._plotShow) el._plotShow(Number(el.dataset.activeIndex || 0), false);
        });
        el.addEventListener('focus', () => {
            if (el._plotShow) el._plotShow(Number(el.dataset.activeIndex || 0), true);
        });
        el.addEventListener('blur', () => {
            if (el._plotShow) el._plotShow(Number(el.dataset.activeIndex || 0), false);
        });
        el.addEventListener('keydown', (event) => {
            const count = Number(el.dataset.plotCount || 1);
            const current = Number(el.dataset.activeIndex || count - 1);
            let next = null;
            if (event.key === 'ArrowLeft') next = current - 1;
            else if (event.key === 'ArrowRight') next = current + 1;
            else if (event.key === 'Home') next = 0;
            else if (event.key === 'End') next = count - 1;
            if (next === null) return;
            event.preventDefault();
            el._plotShow?.(next, true);
        });
    }

    function getCurrentTableKey(rawPath = window.location.pathname) {
        const path = normalizePath(rawPath);
        if (!path.startsWith(`${PANEL_PATH}/`)) return null;
        const rest = path.slice(PANEL_PATH.length + 1);
        if (!rest || rest.includes('/')) return null;
        if (tableKeySet.size > 0 && !tableKeySet.has(rest)) return null;
        return /^[a-z0-9][a-z0-9-]{0,63}$/.test(rest) ? rest : null;
    }

    function getTableContainer() {
        const main = document.getElementById('fi-main') || document.querySelector('main.fi-main') || document.querySelector('.fi-main');
        return main?.querySelector('.fi-ta') || main?.querySelector('[class*="fi-ta-"]') || null;
    }

    function getTableWireId(tableEl) {
        const root = tableEl?.closest('[wire\\:id]');
        return root?.getAttribute('wire:id') || null;
    }

    function getTableWire() {
        if (!tableRuntime?.wireId) return null;
        return window.Livewire?.find ? window.Livewire.find(tableRuntime.wireId) : null;
    }

    function findPageSizeSelects() {
        return Array.from(document.querySelectorAll('select')).filter((select) => (
            select.getAttribute('wire:model.live') === 'tableRecordsPerPage'
            || Array.from(select.attributes).some((attr) => attr.name.startsWith('wire:model') && attr.value === 'tableRecordsPerPage')
        ));
    }

    function clearTableSyncTimers() {
        tableSyncTimers.forEach((timer) => window.clearTimeout(timer));
        tableSyncTimers = [];
    }

    function scheduleTableInitRetry() {
        if (tableInitTimer || tableInitRetries >= 20) return;
        tableInitRetries += 1;
        tableInitTimer = window.setTimeout(() => {
            tableInitTimer = null;
            void initTableEnhancements();
        }, 120);
    }

    async function initTableEnhancements() {
        const tableKey = getCurrentTableKey();
        const tableEl = getTableContainer();
        if (!tableKey) {
            tableRuntime = null;
            return;
        }
        if (!tableEl) {
            tableRuntime = null;
            scheduleTableInitRetry();
            return;
        }
        const wireId = getTableWireId(tableEl);
        if (!wireId) {
            scheduleTableInitRetry();
            return;
        }
        const wire = window.Livewire?.find ? window.Livewire.find(wireId) : null;
        if (!wire) {
            scheduleTableInitRetry();
            return;
        }
        const locationKey = window.location.pathname + window.location.search;
        if (
            tableRuntime
            && tableRuntime.wireId === wireId
            && tableRuntime.path === locationKey
            && (tableRuntime.initializing || tableRuntime.baselineReady)
        ) {
            return;
        }
        tableRuntime = { wireId, tableKey, path: locationKey, baseline: new Map(), baselineReady: false, initializing: true, applying: false, token: Date.now() + Math.random() };
        const token = tableRuntime.token;

        try {
            const columns = await wire.get('tableColumns');
            if (token !== tableRuntime?.token) return;
            if (!Array.isArray(columns) || columns.length === 0) {
                tableRuntime = null;
                scheduleTableInitRetry();
                return;
            }
            const toggleable = columns.filter((column) => column && column.isToggleable !== false && column.type !== 'group');
            const toggleableNames = new Set(toggleable.map((column) => column.name));
            const stored = state.tablePrefs && typeof state.tablePrefs === 'object' ? state.tablePrefs[tableKey] : null;
            const hasStoredColumns = Boolean(
                stored
                && typeof stored === 'object'
                && (Array.isArray(stored.hiddenColumns) || Array.isArray(stored.visibleColumns)),
            );
            if (toggleable.length === 0 && hasStoredColumns && tableInitRetries < 20) {
                tableRuntime = null;
                scheduleTableInitRetry();
                return;
            }
            tableRuntime.baseline = new Map(toggleable.map((column) => [column.name, Boolean(column.isToggled)]));
            tableRuntime.baselineReady = true;
            tableRuntime.initializing = false;
            tableInitRetries = 0;

            if (stored && typeof stored === 'object' && toggleable.length > 0) {
                const filteredHidden = Array.isArray(stored.hiddenColumns) ? stored.hiddenColumns.filter((name) => toggleableNames.has(name)) : undefined;
                const filteredVisible = Array.isArray(stored.visibleColumns) ? stored.visibleColumns.filter((name) => toggleableNames.has(name)) : undefined;
                let changed = false;
                if (Array.isArray(stored.hiddenColumns) && JSON.stringify(filteredHidden) !== JSON.stringify(stored.hiddenColumns)) {
                    changed = true;
                }
                if (Array.isArray(stored.visibleColumns) && JSON.stringify(filteredVisible) !== JSON.stringify(stored.visibleColumns)) {
                    changed = true;
                }
                if (changed) {
                    if (filteredHidden && filteredHidden.length > 0) stored.hiddenColumns = filteredHidden;
                    else delete stored.hiddenColumns;
                    if (filteredVisible && filteredVisible.length > 0) stored.visibleColumns = filteredVisible;
                    else delete stored.visibleColumns;
                    if (Object.keys(stored).length === 0) delete state.tablePrefs[tableKey];
                    persistState();
                }
            }

            const hidden = new Set(Array.isArray(stored?.hiddenColumns) ? stored.hiddenColumns : []);
            const visible = new Set(Array.isArray(stored?.visibleColumns) ? stored.visibleColumns : []);
            if (hidden.size > 0 || visible.size > 0) {
                const nextColumns = columns.map((column) => {
                    if (!column || column.isToggleable === false || column.type === 'group') return { ...column };
                    const copy = { ...column };
                    if (hidden.has(copy.name)) copy.isToggled = false;
                    else if (visible.has(copy.name)) copy.isToggled = true;
                    return copy;
                });
                if (JSON.stringify(nextColumns) !== JSON.stringify(columns)) {
                    tableRuntime.applying = true;
                    await wire.call('applyTableColumnManager', nextColumns, false);
                    window.setTimeout(() => {
                        if (tableRuntime?.token === token) tableRuntime.applying = false;
                    }, 280);
                }
            }

            const select = findPageSizeSelects().find((el) => el.options.length > 0);
            const optionValues = select ? Array.from(select.options).map((option) => Number(option.value)) : [];
            const urlOverrideRaw = new URLSearchParams(window.location.search).get('tableRecordsPerPage');
            const urlOverride = Number(urlOverrideRaw);
            const tableOverride = Number(stored?.pageSize);
            let desired = urlOverrideRaw !== null && optionValues.includes(urlOverride)
                ? urlOverride
                : (ALLOWED.pageSizes.includes(tableOverride) && optionValues.includes(tableOverride)
                    ? tableOverride
                    : Number(state.prefs.pageSize));
            if (!optionValues.includes(desired)) desired = null;
            if (desired !== null) {
                const urlPage = Number(new URLSearchParams(window.location.search).get('page') || 0);
                const rawCurrent = await wire.get('tableRecordsPerPage');
                const current = rawCurrent === null || rawCurrent === undefined || rawCurrent === ''
                    ? Number(select?.value || 0)
                    : Number(rawCurrent);
                if (token !== tableRuntime?.token) return;
                if (current !== desired) {
                    await applyRecordsPerPage(wire, desired);
                    if (urlPage > 1 && token === tableRuntime?.token) {
                        await new Promise((resolve) => window.setTimeout(resolve, 360));
                        if (token !== tableRuntime?.token) return;
                        if (Number(new URLSearchParams(window.location.search).get('page') || 0) !== urlPage) {
                            const pageButton = Array.from(document.querySelectorAll('.fi-pagination button')).find((button) =>
                                (button.getAttribute('wire:click') || '').includes(`gotoPage(${urlPage}`),
                            );
                            pageButton?.click();
                        }
                    }
                }
            }
        } catch {
            if (token === tableRuntime?.token) tableRuntime = null;
            scheduleTableInitRetry();
            // Keep table usable if Livewire morphs mid-initialization.
        }
    }

    async function applyRecordsPerPage(wire, value) {
        const wireId = tableRuntime?.wireId;
        if (!wireId || getTableWireId(getTableContainer()) !== wireId) return;
        const operation = { wireId };
        applyingScriptedChange = operation;
        try {
            if (typeof wire.set === 'function') {
                try {
                    await wire.set('tableRecordsPerPage', value, true);
                    return;
                } catch {
                    // Fall back to native select change below.
                }
            }
            // A failed old component write must never fall back to a
            // selector belonging to the newly mounted table.
            const selects = findPageSizeSelects().filter(select => getTableWireId(select) === wireId);
            const visibleSelect = selects.find((select) => select.offsetParent !== null) || selects[0];
            if (visibleSelect && visibleSelect.isConnected) {
                visibleSelect.value = String(value);
                visibleSelect.dispatchEvent(new Event('change', { bubbles: true }));
            }
        } finally {
            window.setTimeout(() => {
                if (applyingScriptedChange === operation) applyingScriptedChange = null;
            }, 180);
        }
    }

    function scheduleColumnStateSync(delays = [120, 350, 700, 1200]) {
        clearTableSyncTimers();
        delays.forEach((delay) => {
            tableSyncTimers.push(window.setTimeout(() => {
                void syncColumnsFromComponent();
            }, delay));
        });
    }

    async function syncColumnsFromComponent() {
        const rt = tableRuntime;
        if (!rt || rt.applying || !rt.baselineReady) return;
        const wire = getTableWire();
        if (!wire) return;
        try {
            const columns = await wire.get('tableColumns');
            if (!Array.isArray(columns) || tableRuntime?.token !== rt.token) return;
            const toggleable = columns.filter((column) => column && column.isToggleable !== false && column.type !== 'group');
            const baseline = rt.baseline instanceof Map ? rt.baseline : new Map();
            const hidden = [];
            const visible = [];
            let differs = false;
            toggleable.forEach((column) => {
                const isToggled = Boolean(column.isToggled);
                const base = baseline.has(column.name) ? baseline.get(column.name) : isToggled;
                if (isToggled !== base) differs = true;
                if (isToggled) visible.push(column.name);
                else hidden.push(column.name);
            });
            if (!state.tablePrefs || typeof state.tablePrefs !== 'object') state.tablePrefs = {};
            const current = state.tablePrefs[rt.tableKey] ? { ...state.tablePrefs[rt.tableKey] } : {};
            if (!differs) {
                delete current.hiddenColumns;
                delete current.visibleColumns;
            } else {
                if (hidden.length > 0) current.hiddenColumns = hidden;
                else delete current.hiddenColumns;
                if (visible.length > 0) current.visibleColumns = visible;
                else delete current.visibleColumns;
            }
            if (Object.keys(current).length === 0) delete state.tablePrefs[rt.tableKey];
            else state.tablePrefs[rt.tableKey] = current;
            persistState();
        } catch {
            // Ignore transient Livewire errors.
        }
    }

    function handleTablePageSizeChange(select) {
        const table = getTableContainer();
        const wireId = getTableWireId(select);
        if (!wireId || !table?.contains(select) || wireId !== getTableWireId(table)) return;
        if (applyingScriptedChange?.wireId === wireId) return;
        // onSwap commits the visible destination before the delayed
        // navigated notification. Only trust the runtime if it owns this
        // actual select; otherwise use the committed route, not a pending
        // popstate URL or the previous table's key.
        const tableKey = tableRuntime?.wireId === wireId
            ? tableRuntime.tableKey
            : getCurrentTableKey(pathnameOf(committedHistoryEntry?.url || window.location.href));
        if (!tableKey) return;
        const numeric = Number(select.value);
        if (!ALLOWED.pageSizes.includes(numeric)) return;
        if (!state.tablePrefs || typeof state.tablePrefs !== 'object') state.tablePrefs = {};
        state.tablePrefs[tableKey] = { ...(state.tablePrefs[tableKey] || {}), pageSize: numeric };
        persistState();
    }

    function layoutReadyPass(isPathChange) {
        if (returningToDirtyOrigin || returningFromDeclinedTraversal || pendingNativeHistoryRead) return;
        ensureSkipLink();
        enhanceSidebarSeparators();
        enhanceSidebarBadges();
        renderPinned();
        ensureMobileDrawerHead();
        ensureDrawerBackdrop();
        bindAlpineSidebar();
        updateFooter();
        updateTopbarContext();
        enhanceUserMenu();
        renderSystemNotices();
        renderBackLink();
        applySidebarAriaLabels();
        scheduleSidebarTooltipSync();
        applyGroupBehaviorOnNavigation(isPathChange);
        if (isSettingsPage()) {
            initSettingsPage();
        } else if (draft) {
            discardDraftForNavigation();
        }
        if (isOverviewPage()) {
            initOverviewPlots();
            bindPlotResize();
        } else {
            clearTableSyncTimers();
            void initTableEnhancements();
        }
    }

    let plotResizeTimer = null;
    function bindPlotResize() {
        if (plotResizeBound) return;
        plotResizeBound = true;
        window.addEventListener('resize', () => {
            if (plotResizeTimer) window.clearTimeout(plotResizeTimer);
            plotResizeTimer = window.setTimeout(() => {
                if (isOverviewPage()) initOverviewPlots();
            }, 140);
        });
    }

    function onNavigating(event) {
        saveReturnContext();
        closeMobileDrawer(false);
        toggleThemeMenu(false);
        hideMobileContextMenu();
        if (typeof event?.detail?.onSwap === 'function') {
            event.detail.onSwap(() => {
                pendingNativeHistoryRead = null;
                rememberCommittedHistoryEntry();
                if (tableRuntime && tableRuntime.wireId !== getTableWireId(getTableContainer())) {
                    tableRuntime = null;
                    clearTableSyncTimers();
                    if (tableInitTimer) window.clearTimeout(tableInitTimer);
                    tableInitTimer = null;
                    tableInitRetries = 0;
                }
                applyVisualPrefs(currentVisualPrefs());
                ensureSkipLink();
            });
        }
    }

    function onNavigated() {
        if (returningToDirtyOrigin || returningFromDeclinedTraversal || pendingNativeHistoryRead) return;
        rememberCommittedHistoryEntry();
        clearTableSyncTimers();
        if (tableInitTimer) {
            window.clearTimeout(tableInitTimer);
            tableInitTimer = null;
        }
        tableInitRetries = 0;
        tableRuntime = null;
        exposeSavedGetter();
        const currentPath = normalizePath(window.location.pathname);
        const pathChanged = currentPath !== lastHandledPath;
        lastHandledPath = currentPath;
        if (!isSettingsPage() && draft) {
            draft = null;
            dirtyFields = new Set();
        }
        applyVisualPrefs(currentVisualPrefs());
        layoutReadyPass(pathChanged);
        window.setTimeout(() => layoutReadyPass(false), 140);
        window.setTimeout(() => {
            updateTopbarContext();
            renderBackLink();
            if (isOverviewPage()) initOverviewPlots();
        }, 420);
        window.setTimeout(() => {
            renderBackLink();
        }, 900);

        if (isOverviewPage()) {
            const context = readReturnContext();
            if (pendingReturnScroll !== null) {
                restoreOverviewScroll(pendingReturnScroll);
                pendingReturnScroll = null;
                restoreOnOverviewArrival = false;
            } else if ((restoreOnOverviewArrival || wasPopState) && context && normalizePath(pathnameOf(context.url)) === OVERVIEW_PATH) {
                restoreOverviewScroll(Number(context.scrollY) || 0);
                restoreOnOverviewArrival = false;
            }
        } else {
            pendingReturnScroll = null;
        }
        wasPopState = false;
    }

    function hideMobileContextMenu() {
        document.querySelectorAll('.admin-mobile-context-menu').forEach((node) => node.remove());
    }

    function handleDocumentClick(event) {
        if (!(event.target instanceof Element)) return;
        if (!event.target.closest('[data-admin-theme-option]') && !event.target.closest('#admin-theme-menu') && !event.target.closest('[data-admin-action="theme-menu"]')) {
            const menu = document.getElementById('admin-theme-menu');
            if (menu && !menu.hidden) toggleThemeMenu(false);
        }

        const actionEl = event.target.closest('[data-admin-action]');
        if (actionEl) {
            const action = actionEl.dataset.adminAction;
            if (action === 'toggle-pin') {
                event.preventDefault();
                togglePin();
                return;
            }
            if (action === 'toggle-pinned') {
                event.preventDefault();
                togglePinnedSection();
                return;
            }
            if (action === 'unpin') {
                event.preventDefault();
                unpinKey(actionEl.dataset.pinKey);
                return;
            }
            if (action === 'theme-menu') {
                event.preventDefault();
                toggleThemeMenu();
                return;
            }
            if (action === 'theme-set') {
                event.preventDefault();
                setThemeMode(actionEl.dataset.adminThemeOption);
                return;
            }
            if (action === 'open-sidebar') {
                event.preventDefault();
                openMobileDrawer();
                return;
            }
            if (action === 'open-settings') {
                event.preventDefault();
                navigateAdmin(config.settingsUrl || `${PANEL_PATH}/admin-settings`);
                return;
            }
            if (action === 'toggle-sidebar') {
                event.preventDefault();
                handleToggleSidebar();
                return;
            }
            if (action === 'close-mobile-nav') {
                event.preventDefault();
                closeMobileDrawer(true);
                return;
            }
            if (action === 'open-palette') {
                event.preventDefault();
                if (typeof window.__adminOpenPalette === 'function') window.__adminOpenPalette(actionEl);
                return;
            }
            if (action === 'back-to-overview') {
                event.preventDefault();
                const context = readReturnContext();
                if (context?.url && normalizePath(pathnameOf(context.url)) === OVERVIEW_PATH) {
                    pendingReturnScroll = Number(context.scrollY) || 0;
                    restoreOnOverviewArrival = true;
                    navigateAdmin(context.url);
                } else {
                    navigateAdmin(config.overviewUrl || PANEL_PATH);
                }
                return;
            }
            if (action === 'open-restore') {
                event.preventDefault();
                openRestoreDialog();
                return;
            }
            if (action === 'cancel-restore') {
                event.preventDefault();
                closeRestoreDialog();
                return;
            }
            if (action === 'confirm-restore') {
                event.preventDefault();
                confirmRestoreDefaults();
                return;
            }
            if (action === 'cancel-settings') {
                event.preventDefault();
                if (!actionEl.disabled) cancelSettings();
                return;
            }
            if (action === 'save-settings') {
                event.preventDefault();
                if (!actionEl.disabled) saveSettings();
                return;
            }
            if (action === 'font-dec' || action === 'font-inc') {
                event.preventDefault();
                if (!isSettingsPage() || !draft) return;
                const delta = action === 'font-inc' ? 1 : -1;
                const next = clampFontSize(draft.fontSize + delta);
                if (next === draft.fontSize) return;
                setDraftField('fontSize', next);
                return;
            }
            if (action === 'open-example-dialog') {
                event.preventDefault();
                openExampleDialog();
                return;
            }
            if (action === 'close-example-dialog') {
                event.preventDefault();
                closeExampleDialog();
                return;
            }
            if (action === 'leave-stay') {
                event.preventDefault();
                pendingLeaveUrl = null;
                pendingLeaveTraversal = null;
                closeLeaveDialog(true);
                return;
            }
            if (action === 'leave-discard') {
                event.preventDefault();
                const target = pendingLeaveUrl;
                const traversal = pendingLeaveTraversal;
                pendingLeaveUrl = null;
                pendingLeaveTraversal = null;
                if (traversal) {
                    const current = historyEntry();
                    const existing = traversal.key
                        ? window.navigation?.entries().find(entry => entry.key === traversal.key)
                        : traversal;
                    const step = existing && current ? existing.index - current.index : 0;
                    if (!step) {
                        closeLeaveDialog(true);
                        showToast('Trang trong lịch sử không còn khả dụng. Bản nháp vẫn được giữ.', 'warning');
                        return;
                    }
                    closeLeaveDialog(false);
                    discardDraftForNavigation();
                    window.history.go(step);
                    return;
                }
                closeLeaveDialog(false);
                discardDraftForNavigation();
                bypassLeaveGuard = true;
                window.setTimeout(() => { bypassLeaveGuard = false; }, 1200);
                if (target) navigateAdmin(target);
                else if (window.history.length > 1) window.history.back();
                else navigateAdmin(config.overviewUrl || PANEL_PATH);
                return;
            }
        }

        if (event.target.closest('[data-admin-setting]')) {
            const button = event.target.closest('button[data-admin-setting]');
            if (button && !button.disabled) {
                event.preventDefault();
                setDraftField(button.dataset.adminSetting, button.dataset.value);
                return;
            }
        }

        const themeOption = event.target.closest('[data-admin-theme-option]');
        if (themeOption) {
            event.preventDefault();
            setThemeMode(themeOption.dataset.adminThemeOption);
            return;
        }

        if (event.target.closest('.admin-task--overlay .admin-task__sublink')) {
            return;
        }

        const spaLink = event.target.closest('a[data-admin-spa-link]');
        if (spaLink && !(event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) && event.button === 0) {
            const href = spaLink.getAttribute('href');
            if (href) {
                event.preventDefault();
                if (openSettingsOrScrollOnSamePage(href)) return;
                if (isSettingsPage() && dirtyFields.size > 0 && !bypassLeaveGuard) {
                    openLeaveDialog(new URL(href, window.location.href).href);
                    return;
                }
                navigateAdmin(href);
                return;
            }
        }

        const columnManagerClick = event.target.closest('.fi-ta-col-manager, .fi-dropdown-panel [role="menu"], [aria-label="Quản lý cột"]');
        if (columnManagerClick || (event.target.closest('button, a') && /Áp dụng cột|^Xóa$/i.test((event.target.closest('button, a').textContent || '').trim()))) {
            if (tableRuntime) scheduleColumnStateSync();
        }
    }

    function openSettingsOrScrollOnSamePage(href) {
        try {
            const target = new URL(href, window.location.href);
            if (isSettingsPage() && normalizePath(target.pathname) === SETTINGS_PATH) {
                jumpToSettingsSection(target.search);
                return true;
            }
        } catch {
            // Ignore malformed URL.
        }
        return false;
    }

    function handleDocumentChange(event) {
        const target = event.target;
        if (!(target instanceof Element)) return;
        const selects = findPageSizeSelects();
        if (selects.includes(target)) {
            handleTablePageSizeChange(target);
            return;
        }
        if (target.matches('[data-admin-setting]') && target.tagName === 'SELECT') {
            setDraftField(target.dataset.adminSetting, target.value);
            return;
        }
        if (target.closest('.fi-ta-col-manager') || target.matches('.fi-ta-col-manager input[type="checkbox"]')) {
            scheduleColumnStateSync();
        }
    }

    function handleDocumentInput(event) {
        const target = event.target;
        if (!(target instanceof HTMLInputElement)) return;
        if (target.id === 'admin-demo-input') {
            const value = target.value.trim() || 'RT-0837';
            const codeEl = document.getElementById('admin-preview-example-code');
            if (codeEl) codeEl.textContent = `${value} · Lê Hoàng Phương Thảo`;
            return;
        }
    }

    function handleDocumentKeydown(event) {
        if (event.key === 'Escape') {
            const themeMenu = document.getElementById('admin-theme-menu');
            if (themeMenu && !themeMenu.hidden) {
                event.preventDefault();
                toggleThemeMenu(false);
                return;
            }
            const exampleDialog = document.getElementById('admin-example-dialog');
            if (exampleDialog?.open) {
                event.preventDefault();
                closeExampleDialog(true);
                return;
            }
            const restoreDialog = document.getElementById('admin-restore-dialog');
            if (restoreDialog?.open) {
                event.preventDefault();
                closeRestoreDialog(true);
                return;
            }
            const leaveDialog = document.getElementById('admin-leave-dialog');
            if (leaveDialog?.open) {
                event.preventDefault();
                pendingLeaveUrl = null;
                pendingLeaveTraversal = null;
                closeLeaveDialog(true);
                return;
            }
            if (window.innerWidth <= 1000 && getSidebarStore()?.isOpen) {
                closeMobileDrawer(true);
                return;
            }
        }
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k' && isSettingsPage() && dirtyFields.size > 0) {
            const palette = document.querySelector('.admin-command-trigger');
            if (palette) {
                // Store return focus for palette before it opens.
                window.__adminPaletteReturnFocus = document.activeElement instanceof HTMLElement ? document.activeElement : palette;
            }
        }
        if (event.key === 'Tab') {
            const openDialog = document.querySelector('dialog[open]');
            if (openDialog) {
                const focusable = Array.from(openDialog.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'))
                    .filter((el) => el.offsetParent !== null);
                if (focusable.length > 0) {
                    const first = focusable[0];
                    const last = focusable[focusable.length - 1];
                    if (event.shiftKey && document.activeElement === first) {
                        event.preventDefault();
                        last.focus();
                    } else if (!event.shiftKey && document.activeElement === last) {
                        event.preventDefault();
                        first.focus();
                    }
                }
            }
        }
    }

    function handleBeforeUnload(event) {
        if (isSettingsPage() && dirtyFields.size > 0 && !bypassLeaveGuard) {
            event.preventDefault();
            event.returnValue = '';
        }
    }

    function handleResize() {
        if (window.innerWidth > 1000) {
            closeMobileDrawer(false);
        }
        applyVisualPrefs(currentVisualPrefs());
        updateFooter();
    }

    function handleVisibilityAndMedia() {
        const media = window.matchMedia?.('(prefers-color-scheme: dark)');
        media?.addEventListener?.('change', () => {
            if (currentVisualPrefs().mode === 'system') {
                applyVisualPrefs(currentVisualPrefs());
            }
        });
        installHistoryLeaveGuard();
    }

    function registerLivewireMorphHooks() {
        if (!window.Livewire || typeof window.Livewire.hook !== 'function' || window.__adminTableMorphHooked) {
            return;
        }
        window.__adminTableMorphHooked = true;
        window.Livewire.hook('morph', ({ el }) => {
            const active = document.activeElement;
            if (!(active instanceof HTMLElement) || !el || !el.contains(active)) return;
            let selector = null;
            if (active.matches('.fi-topbar-database-notifications-btn') || active.closest('.fi-topbar-database-notifications-btn')) {
                selector = '.fi-topbar-database-notifications-btn';
            } else if (active.id) {
                selector = `#${CSS.escape(active.id)}`;
            } else if (active.getAttribute('aria-label')) {
                selector = `${active.tagName.toLowerCase()}[aria-label="${CSS.escape(active.getAttribute('aria-label'))}"]`;
            }
            pendingMorphFocus.set(el, { active, selector });
        });
        window.Livewire.hook('morphed', ({ el }) => {
            const saved = el ? pendingMorphFocus.get(el) : null;
            if (saved) {
                pendingMorphFocus.delete(el);
                const active = document.activeElement;
                const droppedToBody = !active || active === document.body || active === document.documentElement || !active.isConnected;
                if (droppedToBody) {
                    const candidate = (saved.active && saved.active.isConnected && !saved.active.disabled)
                        ? saved.active
                        : (saved.selector ? (el.querySelector(saved.selector) || document.querySelector(saved.selector)) : null);
                    if (candidate instanceof HTMLElement && candidate.isConnected) {
                        const rect = candidate.getBoundingClientRect();
                        if (rect.width > 0 && rect.height > 0) {
                            candidate.focus({ preventScroll: true });
                        }
                    }
                }
            }
            if (tableRuntime) {
                void syncColumnsFromComponent();
                scheduleColumnStateSync([90, 280]);
            }
        });
    }

    function init() {
        if (initialized) return;
        initialized = true;

        window.__adminPrefsBeforeNavigate = beforeAdminNavigate;
        window.__adminPrefsRecoverHistoryRead = recoverFailedNativeHistoryRead;
        window.__adminPrefsEarlyMousedownGuard = earlyMousedownGuard;
        window.__adminPrefsEarlyClickGuard = earlyClickGuard;
        window.__adminPrefsEarlyNavigateGuard = earlyNavigateGuard;

        ensureDrawerBackdrop();
        ensureMobileDrawerHead();
        layoutReadyPass(false);

        document.addEventListener('livewire:navigating', onNavigating);
        document.addEventListener('livewire:navigated', onNavigated);
        document.addEventListener('livewire:init', registerLivewireMorphHooks);
        document.addEventListener('livewire:navigate', (event) => {
            if (event.defaultPrevented) return;
            if (!isOverviewPage()) return;
            const raw = event.detail?.url;
            if (!raw) return;
            try {
                pendingNavigationTarget = normalizePath(new URL(raw, window.location.href).pathname);
                saveReturnContext(pendingNavigationTarget);
            } catch {
                pendingNavigationTarget = null;
            }
        });
        document.addEventListener('alpine:navigate', handleAlpineNavigate);
        document.addEventListener('alpine:navigated', () => window.setTimeout(() => layoutReadyPass(true), 30));
        document.addEventListener('keydown', handleDocumentKeydown);

        registerLivewireMorphHooks();

        handleVisibilityAndMedia();
        window.setTimeout(() => layoutReadyPass(false), 180);
    }

    window.addEventListener('click', handleDocumentClick, true);
    window.addEventListener('change', handleDocumentChange, true);
    window.addEventListener('input', handleDocumentInput, true);
    window.addEventListener('theme-changed', handleThemeChanged);
    window.addEventListener('beforeunload', handleBeforeUnload);
    window.addEventListener('resize', () => {
        if (handleResize._timer) window.clearTimeout(handleResize._timer);
        handleResize._timer = window.setTimeout(handleResize, 120);
    });
    document.addEventListener('alpine:initialized', () => {
        bindAlpineSidebar();
        updateFooter();
        const prompt = document.querySelector('[data-admin-action="theme-menu"]');
        if (prompt && !prompt.dataset.adminBoundTheme) {
            prompt.dataset.adminBoundTheme = 'true';
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
}
