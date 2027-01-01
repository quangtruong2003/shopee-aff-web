@php
    $cspNonce = \Illuminate\Support\Facades\Vite::cspNonce();
@endphp
<script @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>
    document.documentElement.toggleAttribute('data-admin-ios-input',
        /iPhone|iPad|iPod/.test(window.navigator.userAgent) ||
        (window.navigator.platform === 'MacIntel' && window.navigator.maxTouchPoints > 1));
</script>
@if (filament()->auth()->check())
    @php
        try {
            $adminPrefsConfig = \App\Support\AdminPreferences::build();
        } catch (\Throwable) {
            $adminPrefsConfig = [
                'adminId' => (int) (filament()->auth()->id() ?? 0),
                'adminName' => 'Quản trị viên',
                'adminEmail' => '',
                'adminInitials' => 'QT',
                'storageKey' => 'shopeeAdminPrefs:v1:admin:'.(int) (filament()->auth()->id() ?? 0),
                'returnKey' => 'shopeeAdminReturn:v1:admin:'.(int) (filament()->auth()->id() ?? 0),
                'noticeKey' => 'shopeeAdminUiNotice:v1:admin:'.(int) (filament()->auth()->id() ?? 0),
                'panelPath' => '/admin',
                'overviewUrl' => url('/admin'),
                'settingsUrl' => url('/admin/admin-settings'),
                'loginEntry' => false,
                'activeKey' => null,
                'pinKey' => null,
                'activeGroupLabel' => null,
                'groupLabels' => [],
                'defaultPinned' => [],
                'entries' => [],
                'startPages' => [['key' => 'overview', 'label' => 'Tổng quan', 'url' => url('/admin')]],
                'tableKeys' => [],
            ];
        }
    @endphp
    <script @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>
        (() => {
            'use strict';

            const config = @js($adminPrefsConfig);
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
            const LEGACY_VALUES = {
                fontFamily: { bevietnam: 'vn' },
                density: { spacious: 'loose' },
                accent: { ochre: 'clay' },
            };
            const panelPath = String(config.panelPath || '/admin').replace(/\/+$/, '') || '/admin';
            const normalizePath = (value) => {
                const clean = String(value || '/').replace(/\/+$/, '');
                return clean === '' ? '/' : clean;
            };
            const startPages = Array.isArray(config.startPages) ? config.startPages : [];
            const startKeys = new Set(startPages.map((page) => page.key));
            startKeys.add('overview');
            const entries = Array.isArray(config.entries) ? config.entries : [];
            const entryKeys = new Set(entries.map((entry) => entry.key));
            entryKeys.add('overview');
            const defaultPinned = (Array.isArray(config.defaultPinned) ? config.defaultPinned : [])
                .filter((key) => typeof key === 'string' && key !== 'overview' && entryKeys.has(key));
            const groupLabels = Array.isArray(config.groupLabels) ? config.groupLabels : [];
            const groupLabelSet = new Set(groupLabels);
            const tableKeySet = new Set(Array.isArray(config.tableKeys) ? config.tableKeys : []);
            const tableKeyPattern = /^[a-z0-9][a-z0-9-]{0,63}$/;

            const readStorage = (key) => {
                try {
                    return window.localStorage.getItem(key);
                } catch {
                    return null;
                }
            };
            const writeStorage = (key, value) => {
                try {
                    window.localStorage.setItem(key, value);
                    return true;
                } catch {
                    return false;
                }
            };

            let storageBlocked = false;
            try {
                const probeKey = config.storageKey + ':probe';
                window.localStorage.setItem(probeKey, '1');
                window.localStorage.removeItem(probeKey);
            } catch {
                storageBlocked = true;
            }

            const legacyTheme = readStorage('filament:theme:mode');
            const legacyThemeMode = ALLOWED.mode.includes(legacyTheme) ? legacyTheme : null;
            const legacySidebarRaw = readStorage('filament:sidebar:desktop_open');
            let legacySidebar = null;
            if (legacySidebarRaw === 'false' || legacySidebarRaw === '"false"') legacySidebar = 'collapsed';
            if (legacySidebarRaw === 'true' || legacySidebarRaw === '"true"') legacySidebar = 'expanded';

            const defaultCollapsedGroups = () => {
                const active = config.activeGroupLabel;
                return groupLabels.filter((label) => label !== active);
            };
            const readLegacyCollapsed = () => {
                const raw = readStorage('filament:sidebar:collapsed_groups');
                if (raw === null || raw === undefined || raw === '' || raw === 'null') return null;
                try {
                    const parsed = JSON.parse(raw);
                    if (!Array.isArray(parsed)) return null;
                    const seen = new Set();
                    const clean = [];
                    parsed.forEach((label) => {
                        if (typeof label !== 'string' || !groupLabelSet.has(label) || seen.has(label)) return;
                        seen.add(label);
                        clean.push(label);
                    });
                    return clean;
                } catch {
                    return null;
                }
            };

            const sanitizeColumns = (value) => {
                if (!Array.isArray(value)) return undefined;
                const seen = new Set();
                const clean = [];
                value.forEach((name) => {
                    if (typeof name !== 'string') return;
                    const trimmed = name.trim();
                    if (!/^[A-Za-z0-9_.-]{1,120}$/.test(trimmed) || seen.has(trimmed)) return;
                    seen.add(trimmed);
                    clean.push(trimmed);
                });
                return clean;
            };

            const sanitizeTablePrefs = (raw) => {
                const clean = {};
                if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return clean;
                Object.keys(raw).slice(0, 200).forEach((tableKey) => {
                    const allowedKey = tableKeySet.size > 0 ? tableKeySet.has(tableKey) : tableKeyPattern.test(tableKey);
                    if (!allowedKey) return;
                    const item = raw[tableKey];
                    if (!item || typeof item !== 'object' || Array.isArray(item)) return;
                    const entry = {};
                    const pageSize = Number(item.pageSize);
                    if (Number.isInteger(pageSize) && ALLOWED.pageSizes.includes(pageSize)) {
                        entry.pageSize = pageSize;
                    }
                    const hidden = sanitizeColumns(item.hiddenColumns);
                    const visible = sanitizeColumns(item.visibleColumns);
                    if (Array.isArray(hidden) && hidden.length > 0) entry.hiddenColumns = hidden;
                    if (Array.isArray(visible) && visible.length > 0) entry.visibleColumns = visible;
                    if (Object.keys(entry).length > 0) clean[tableKey] = entry;
                });
                return clean;
            };

            const sanitizePinned = (raw) => {
                if (raw === undefined || raw === null) return defaultPinned.slice();
                if (!Array.isArray(raw)) return defaultPinned.slice();
                const seen = new Set();
                const clean = [];
                raw.forEach((key) => {
                    if (typeof key !== 'string' || key === 'overview' || !entryKeys.has(key) || seen.has(key)) return;
                    seen.add(key);
                    clean.push(key);
                });
                return clean;
            };

            const sanitizeCollapsed = (raw, fallback) => {
                if (!Array.isArray(raw)) return fallback;
                const seen = new Set();
                const clean = [];
                raw.forEach((label) => {
                    if (typeof label !== 'string' || !groupLabelSet.has(label) || seen.has(label)) return;
                    seen.add(label);
                    clean.push(label);
                });
                return clean;
            };

            let repaired = false;
            let startPageRepairNotice = '';
            let repairedNotice = '';
            let state = null;

            const migratedValue = (field, value) => {
                if (typeof value === 'string' && LEGACY_VALUES[field] && LEGACY_VALUES[field][value]) {
                    repaired = true;
                    return LEGACY_VALUES[field][value];
                }
                return value;
            };

            const sanitizeState = (raw, markRepair = false) => {
                const src = raw && typeof raw === 'object' && !Array.isArray(raw) ? raw : {};
                if (markRepair && (!raw || typeof raw !== 'object' || Array.isArray(raw))) repaired = true;
                const rawPrefs = src.prefs && typeof src.prefs === 'object' && !Array.isArray(src.prefs) ? src.prefs : {};

                let modeRaw = rawPrefs.mode;
                if (modeRaw === undefined && (rawPrefs.theme === 'light' || rawPrefs.theme === 'dark')) {
                    modeRaw = rawPrefs.theme;
                    if (markRepair) repaired = true;
                }
                if (modeRaw === undefined && legacyThemeMode) {
                    modeRaw = legacyThemeMode;
                }

                const fontSizeNumber = Number(rawPrefs.fontSize);
                const fontSize = Number.isInteger(fontSizeNumber) && fontSizeNumber >= 13 && fontSizeNumber <= 20
                    ? fontSizeNumber
                    : DEFAULTS.fontSize;
                if (markRepair && rawPrefs.fontSize !== undefined && fontSize !== fontSizeNumber) repaired = true;

                const rawFont = migratedValue('fontFamily', rawPrefs.fontFamily);
                const fontFamily = ALLOWED.fontFamily.includes(rawFont) ? rawFont : DEFAULTS.fontFamily;
                if (markRepair && rawPrefs.fontFamily !== undefined && fontFamily !== rawPrefs.fontFamily && !LEGACY_VALUES.fontFamily[rawPrefs.fontFamily]) repaired = true;

                const rawDensity = migratedValue('density', rawPrefs.density);
                const density = ALLOWED.density.includes(rawDensity) ? rawDensity : DEFAULTS.density;
                if (markRepair && rawPrefs.density !== undefined && density !== rawPrefs.density && !LEGACY_VALUES.density[rawPrefs.density]) repaired = true;

                const mode = ALLOWED.mode.includes(modeRaw) ? modeRaw : DEFAULTS.mode;
                if (markRepair && modeRaw !== undefined && mode !== modeRaw) repaired = true;

                const rawAccent = migratedValue('accent', rawPrefs.accent);
                const accent = ALLOWED.accent.includes(rawAccent) ? rawAccent : DEFAULTS.accent;
                if (markRepair && rawPrefs.accent !== undefined && accent !== rawPrefs.accent && !LEGACY_VALUES.accent[rawPrefs.accent]) repaired = true;

                const sidebarDesktop = ALLOWED.sidebarDesktop.includes(rawPrefs.sidebarDesktop)
                    ? rawPrefs.sidebarDesktop
                    : (legacySidebar ?? DEFAULTS.sidebarDesktop);
                if (markRepair && rawPrefs.sidebarDesktop !== undefined && sidebarDesktop !== rawPrefs.sidebarDesktop) repaired = true;

                const groupBehavior = ALLOWED.groupBehavior.includes(rawPrefs.groupBehavior) ? rawPrefs.groupBehavior : DEFAULTS.groupBehavior;
                if (markRepair && rawPrefs.groupBehavior !== undefined && groupBehavior !== rawPrefs.groupBehavior) repaired = true;

                const pageSizeNumber = Number(rawPrefs.pageSize);
                const pageSize = ALLOWED.pageSizes.includes(pageSizeNumber) ? pageSizeNumber : DEFAULTS.pageSize;
                if (markRepair && rawPrefs.pageSize !== undefined && pageSize !== pageSizeNumber) repaired = true;

                let startPage = typeof rawPrefs.startPage === 'string' && startKeys.has(rawPrefs.startPage)
                    ? rawPrefs.startPage
                    : 'overview';
                if (markRepair && rawPrefs.startPage !== undefined && rawPrefs.startPage !== startPage) {
                    repaired = true;
                    startPageRepairNotice = 'Trang mở đầu đã bị gỡ hoặc không còn quyền — đã chuyển về Tổng quan.';
                }

                const pinned = sanitizePinned(src.pinned);
                if (markRepair && src.pinned !== undefined && JSON.stringify(pinned) !== JSON.stringify(src.pinned)) repaired = true;

                let pinnedCollapsed = src.pinnedCollapsed === true;
                if (markRepair && src.pinnedCollapsed !== undefined && typeof src.pinnedCollapsed !== 'boolean') repaired = true;

                const collapsedFallback = (() => {
                    const legacy = readLegacyCollapsed();
                    return legacy !== null ? legacy : defaultCollapsedGroups();
                })();
                const collapsedGroups = sanitizeCollapsed(src.collapsedGroups, collapsedFallback);
                if (markRepair && src.collapsedGroups !== undefined && src.collapsedGroups !== null) {
                    if (!Array.isArray(src.collapsedGroups) || JSON.stringify(collapsedGroups) !== JSON.stringify(src.collapsedGroups)) repaired = true;
                }
                if (markRepair && src.version !== undefined && src.version !== 1) repaired = true;

                const tablePrefs = sanitizeTablePrefs(src.tablePrefs);
                if (markRepair && src.tablePrefs !== undefined && (!src.tablePrefs || typeof src.tablePrefs !== 'object' || Array.isArray(src.tablePrefs))) repaired = true;

                return {
                    version: 1,
                    prefs: {
                        fontSize,
                        fontFamily,
                        density,
                        mode,
                        accent,
                        sidebarDesktop,
                        groupBehavior,
                        startPage,
                        pageSize,
                    },
                    tablePrefs,
                    pinned,
                    pinnedCollapsed,
                    collapsedGroups,
                };
            };

            if (storageBlocked) {
                state = sanitizeState(null, false);
                state.collapsedGroups = defaultCollapsedGroups();
            } else {
                const rawStored = readStorage(config.storageKey);
                if (rawStored === null || rawStored === '') {
                    state = sanitizeState(null, false);
                    writeStorage(config.storageKey, JSON.stringify(state));
                } else {
                    let parsed = null;
                    try {
                        parsed = JSON.parse(rawStored);
                    } catch {
                        repaired = true;
                        repairedNotice = 'Dữ liệu thiết lập cục bộ bị hỏng đã được đưa về mặc định an toàn.';
                    }
                    if (parsed === null) {
                        state = sanitizeState(null, false);
                        if (!repairedNotice) repairedNotice = 'Dữ liệu thiết lập cục bộ bị hỏng đã được đưa về mặc định an toàn.';
                    } else {
                        state = sanitizeState(parsed, true);
                    }
                    if (repaired && !repairedNotice) {
                        repairedNotice = 'Dữ liệu thiết lập cục bộ cũ hoặc không hợp lệ đã được chuẩn hóa về giá trị an toàn.';
                    }
                    if (repaired) {
                        if (!writeStorage(config.storageKey, JSON.stringify(state))) storageBlocked = true;
                    }
                }
            }

            const applyEarlyVisuals = (prefs) => {
                const prefersDark = window.matchMedia?.('(prefers-color-scheme: dark)').matches;
                const dark = prefs.mode === 'dark' || (prefs.mode === 'system' && prefersDark);
                const root = document.documentElement;
                root.classList.toggle('dark', dark);
                root.dataset.theme = dark ? 'dark' : 'light';
                root.dataset.font = prefs.fontFamily;
                root.dataset.density = prefs.density;
                root.dataset.accent = prefs.accent;
                root.dataset.adminSidebar = prefs.sidebarDesktop === 'collapsed' ? 'collapsed' : 'expanded';
                root.style.fontSize = `${(Math.round(prefs.fontSize) / 16) * 100}%`;
                root.style.setProperty('--base-size', `${Math.round(prefs.fontSize)}px`);
            };

            applyEarlyVisuals(state.prefs);

            if (!storageBlocked) {
                writeStorage('filament:theme:mode', state.prefs.mode);
                const sidebarOpenValue = state.prefs.sidebarDesktop === 'collapsed' ? 'false' : 'true';
                writeStorage('filament:sidebar:desktop_open', sidebarOpenValue);
                writeStorage('filament:sidebar:open', sidebarOpenValue);
                const nativeCollapsedGroups = state.prefs.groupBehavior === 'expand_all'
                    ? []
                    : (Array.isArray(state.collapsedGroups) ? state.collapsedGroups : []);
                writeStorage('filament:sidebar:collapsed_groups', JSON.stringify(nativeCollapsedGroups));
            }

            let redirected = false;
            const currentPath = normalizePath(window.location.pathname);
            if (config.loginEntry && currentPath === panelPath && state.prefs.startPage !== 'overview') {
                const target = startPages.find((page) => page.key === state.prefs.startPage);
                if (target && typeof target.url === 'string' && target.url !== '') {
                    try {
                        const targetUrl = new URL(target.url, window.location.origin);
                        if (targetUrl.origin === window.location.origin && normalizePath(targetUrl.pathname) !== panelPath) {
                            window.location.replace(targetUrl.href);
                            redirected = true;
                        }
                    } catch {
                        // Ignore malformed start page URL and stay on the overview.
                    }
                }
            }

            window.__ADMIN_PREFS_RUNTIME = {
                config,
                initialState: state,
                storageBlocked,
                repaired,
                repairedNotice,
                startPageRepairNotice,
                redirected,
                getSaved() {
                    return state.prefs;
                },
            };

            window.addEventListener('mousedown', (event) => {
                const guard = window.__adminPrefsEarlyMousedownGuard;
                if (typeof guard === 'function' && guard(event) === false) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                }
            }, true);

            window.addEventListener('click', (event) => {
                const guard = window.__adminPrefsEarlyClickGuard;
                if (typeof guard === 'function' && guard(event) === false) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                }
            }, true);

            document.addEventListener('livewire:navigate', (event) => {
                const guard = window.__adminPrefsEarlyNavigateGuard;
                if (typeof guard === 'function' && guard(event, event.detail?.url || '') === false) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                }
            }, true);
        })();
    </script>
    {{ app(\Illuminate\Foundation\Vite::class)('resources/js/admin-preferences.js') }}
@endif
