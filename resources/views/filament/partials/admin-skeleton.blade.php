@if (filament()->auth()->check())
    @php
        $cspNonce = \Illuminate\Support\Facades\Vite::cspNonce();

        // A cache capability optimizes presentation only. Authentication and
        // all page authorization above and below this hook remain unchanged.
        $skeletonVersion = hash('sha256', (string) hash_file('sha256', resource_path('views/filament/partials/admin-skeleton.blade.php')).':'.(\Illuminate\Support\Facades\Vite::manifestHash() ?? 'hot'));
        $skeletonCapability = (string) request()->header('X-Admin-Skeleton-Capability', '');
        $reuseSkeleton = request()->isMethod('GET')
            && request()->header('X-Livewire-Navigate') === '1'
            && preg_match('/\A([a-f0-9]{64}):([a-f0-9]{32})\z/', $skeletonCapability, $capabilityParts) === 1
            && hash_equals($skeletonVersion, $capabilityParts[1]);
        $skeletonInstance = $reuseSkeleton ? $capabilityParts[2] : bin2hex(random_bytes(16));
    @endphp

    {{-- Only neutral navigation feedback and recovery are persisted by version. --}}
    <template id="admin-spa-skeleton-templates" data-admin-skeleton-version="{{ $skeletonVersion }}" data-admin-skeleton-instance="{{ $skeletonInstance }}" x-persist="admin-skeleton-{{ $skeletonInstance }}">
        @unless ($reuseSkeleton)
        {{-- A single live status in the actual content landmark. --}}
        <div data-archetype="status" class="admin-skel-status fi-sr-only" role="status" aria-live="polite" aria-atomic="true">Đang tải nội dung trang…</div>

        <div data-archetype="error" class="admin-skel-recovery" role="alert" tabindex="-1">
            <span class="admin-skel-recovery__badge" data-admin-skel-error-badge>Kết nối bị gián đoạn</span>
            <h2 class="admin-skel-recovery__title" data-admin-skel-error-title>Không thể tải trang</h2>
            <p class="admin-skel-recovery__body" data-admin-skel-error-detail>
                Trang quản trị phản hồi quá lâu hoặc kết nối mạng tạm thời gián đoạn. Vui lòng thử lại hoặc tải lại toàn bộ trang.
            </p>
            <div class="admin-skel-recovery__actions">
                <button type="button" class="admin-skel-recovery__btn admin-skel-recovery__btn--primary" data-admin-skel-retry>
                    Thử lại
                </button>
                <button type="button" class="admin-skel-recovery__btn admin-skel-recovery__btn--primary" data-admin-skel-login hidden>
                    Đăng nhập lại
                </button>
                <button type="button" class="admin-skel-recovery__btn" data-admin-skel-reload>
                    Tải lại trang
                </button>
                <button type="button" class="admin-skel-recovery__btn" data-admin-skel-dismiss>
                    Đóng
                </button>
            </div>
        </div>
        @endunless
    </template>

    @unless ($reuseSkeleton)
    <script @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>
        (() => {
            const initialTemplate = document.getElementById('admin-spa-skeleton-templates');
            const controllerVersion = initialTemplate?.dataset.adminSkeletonVersion;
            const expectedArchetypes = initialTemplate?.content?.children.length || 0;
            const reloadForNewController = () => {
                if (!window.__shopeeAdminSkeletonReloading) {
                    window.__shopeeAdminSkeletonReloading = true;
                    window.location.reload();
                }
            };
            if (window.__shopeeAdminSkeletonBound) {
                // A running controller belongs to one build. Refresh a full
                // document rather than mixing new markup with old listeners.
                if (controllerVersion && window.__shopeeAdminSkeleton?.version !== controllerVersion) {
                    // Wait for the native swap to finish loading page modules before reloading.
                    document.addEventListener('livewire:navigated', reloadForNewController, { once: true });
                    return;
                }
                window.__shopeeAdminSkeleton?.attachTables?.();
                return;
            }
            window.__shopeeAdminSkeletonBound = true;

            const DELAY_MS = 150;
            const TABLE_DELAY_MS = 150;
            const LONG_LOAD_MS = 5000;
            const TIMEOUT_MS = 15000;
            const PORTAL_ID = 'admin-navigation-status';

            const makeAbortError = (message = 'Admin SPA navigation aborted') => {
                try {
                    return new DOMException(message, 'AbortError');
                } catch {
                    const err = new Error(message);
                    err.name = 'AbortError';
                    return err;
                }
            };

            const isAbortError = (error) => Boolean(error && error.name === 'AbortError');

            const normalizePath = (rawUrl) => {
                try {
                    const parsed = new URL(rawUrl, window.location.origin);
                    const clean = parsed.pathname.replace(/\/+$/, '');
                    return clean === '' ? '/' : clean;
                } catch {
                    return '/admin';
                }
            };

            const normalizeUri = (rawUrl) => {
                try {
                    const parsed = new URL(rawUrl, window.location.origin);
                    const cleanPath = parsed.pathname.replace(/\/+$/, '') || '/';
                    return cleanPath + parsed.search;
                } catch {
                    return '/admin';
                }
            };

            const resolveRoute = (targetUrl, currentUrl = window.location.href) => {
                const settingsPath = path => path === '/admin/manage-settings' || path.startsWith('/admin/manage-settings/');
                return {
                    scope: settingsPath(normalizePath(targetUrl)) && settingsPath(normalizePath(currentUrl))
                        ? 'settings-pane' : 'main',
                };
            };

            const getTemplateNode = (kind) => {
                const template = document.getElementById('admin-spa-skeleton-templates');
                return template?.content?.querySelector('[data-archetype="' + kind + '"]')?.cloneNode(true) ?? null;
            };

            const getTargetContainer = (scope) => {
                if (scope === 'settings-pane') {
                    const pane = document.querySelector('.fi-page-has-sub-navigation .fi-page-content:not(#admin-navigation-status)');
                    if (pane) {
                        return pane;
                    }
                }
                const main = document.getElementById('fi-main-content') || document.querySelector('main.fi-main');
                return main?.querySelector(':scope > .fi-page') || null;
            };

            const inFlightByUri = new Map();
            const pendingPrefetchFallbacks = new Map();
            const recentPrefetchErrors = new Map();
            const lockedTargets = new Map();

            const state = {
                seq: 0,
                phase: 'idle',
                activeIntent: null,
                targetUrl: '',
                route: null,
                triggerElement: null,
                delayTimer: null,
                longLoadTimer: null,
                timeoutTimer: null,
                sessionExpired: false,
                permissionDenied: false,
                loginUrl: '/admin/login',
                lastCommittedUrl: window.location.href,
            };

            // Hide only the native navigation bar in a cycle that actually mounted our feedback.
            // Keep it hidden through NProgress's completion tail, even after the portal fades out.
            let progressObserver = null;
            const clearNativeProgressSuppression = () => {
                progressObserver?.disconnect();
                progressObserver = null;
                delete document.documentElement.dataset.adminSkelProgressSuppressed;
            };

            const syncNativeProgressSuppression = () => {
                if (! progressObserver) {
                    return;
                }
                if (! state.activeIntent && ! document.getElementById(PORTAL_ID) && ! document.getElementById('nprogress')) {
                    clearNativeProgressSuppression();
                    return;
                }
                // Livewire replaces the HTML attributes during a page swap.
                document.documentElement.dataset.adminSkelProgressSuppressed = 'true';
            };

            const suppressNativeProgress = () => {
                document.documentElement.dataset.adminSkelProgressSuppressed = 'true';
                if (! progressObserver) {
                    progressObserver = new MutationObserver(syncNativeProgressSuppression);
                    progressObserver.observe(document.documentElement, { childList: true, subtree: true });
                }
            };

            const clearTimers = () => {
                clearTimeout(state.delayTimer);
                clearTimeout(state.longLoadTimer);
                clearTimeout(state.timeoutTimer);
                state.delayTimer = null;
                state.longLoadTimer = null;
                state.timeoutTimer = null;
            };

            const unlockAllTargets = () => {
                lockedTargets.forEach((previous, el) => {
                    el.inert = previous.inert;
                    el.hidden = previous.hidden;
                    if (previous.busy === null) el.removeAttribute('aria-busy');
                    else el.setAttribute('aria-busy', previous.busy);
                    delete el.dataset.adminSkelLocked;
                    delete el.dataset.adminSkelBusy;
                });
                lockedTargets.clear();
            };

            const lockElements = (targets, focusTarget, collapse = false) => {
                targets.forEach(el => {
                    if (!lockedTargets.has(el)) {
                        lockedTargets.set(el, {
                            inert: el.inert,
                            hidden: el.hidden,
                            busy: el.getAttribute('aria-busy'),
                        });
                    }
                    const active = document.activeElement;
                    if (active && el.contains(active)) {
                        if (focusTarget) focusTarget.focus({ preventScroll: true });
                        else if (active instanceof HTMLElement) active.blur();
                    }
                    el.dataset.adminSkelLocked = 'true';
                    el.dataset.adminSkelBusy = 'true';
                    el.setAttribute('aria-busy', 'true');
                    el.inert = true;
                    if (collapse) el.hidden = true;
                });
            };

            const lockTargetRegion = (scope, focusTarget, collapse = false) => {
                const target = getTargetContainer(scope);
                if (!target) return null;

                // A settings section normally keeps the real subnavigation.
                const targets = [target];
                if (scope === 'settings-pane') {
                    const header = target.closest('.fi-page-header-main-ctn')?.querySelector(':scope > .fi-header');
                    if (header) targets.push(header);
                }
                lockElements(targets, focusTarget, collapse);
                return target;
            };

            const isAuthQuarantined = () => state.sessionExpired || state.permissionDenied;
            const safeAdminUrl = (raw) => {
                try {
                    const url = new URL(raw, window.location.origin);
                    if (url.origin === window.location.origin && (url.pathname === '/admin' || url.pathname.startsWith('/admin/'))) {
                        return url.href;
                    }
                } catch { /* Untrusted or invalid URL. */ }
                return null;
            };
            const committedAdminUrl = () => safeAdminUrl(state.lastCommittedUrl) || new URL('/admin', window.location.origin).href;
            const revalidateDocument = (raw = state.lastCommittedUrl, replace = false) => {
                const target = state.sessionExpired
                    ? (safeAdminUrl(state.loginUrl) || new URL('/admin/login', window.location.origin).href)
                    : (safeAdminUrl(raw) || committedAdminUrl());
                if (replace) window.location.replace(target);
                else window.location.assign(target);
            };
            const lockDeniedShell = (focusTarget = null) => {
                // A 403 cannot distinguish a single denied destination from a
                // revoked admin role. Keep previously authorized business data
                // unavailable until a real, fresh document is authorized.
                document.documentElement.dataset.adminAuthQuarantine = 'true';
                document.body.classList.remove('admin-drawer-open');
                // CSS alone cannot dismiss a native modal from the top layer.
                // Close it before moving focus to the recovery controls.
                document.querySelectorAll('dialog[open]').forEach(dialog => {
                    if (typeof dialog.close === 'function') dialog.close();
                });
                lockTargetRegion('main', focusTarget, true);
                lockElements(document.querySelectorAll(
                    '.fi-main-sidebar, .admin-topbar-left, .fi-topbar-database-notifications-btn, .admin-topbar-gear'
                ), focusTarget);
                lockElements(document.querySelectorAll(
                    '.admin-command-dialog, .fi-modal, .fi-dropdown-panel, .admin-drawer-backdrop, .fi-sidebar-close-overlay, .admin-livewire-error-toast'
                ), focusTarget, true);
            };

            const markBusyOnly = (scope) => {
                // Without a matching controller template, use native navigation
                // progress and the committed page rather than creating fake UI.
                if (!getTemplateNode('status')) return null;
                return lockTargetRegion(scope, null);
            };

            const getOrCreatePortal = (scope) => {
                const target = getTargetContainer(scope);
                if (!target?.parentElement) return null;
                let portal = document.getElementById(PORTAL_ID);
                if (!portal) {
                    portal = document.createElement('div');
                    portal.id = PORTAL_ID;
                    portal.tabIndex = -1;
                }
                portal.className = scope === 'settings-pane'
                    ? 'admin-navigation-status fi-page-content'
                    : 'admin-navigation-status';
                delete portal.dataset.adminSkelLong;
                portal.dataset.adminSkeletonScope = scope;
                if (portal.nextElementSibling !== target) {
                    target.insertAdjacentElement('beforebegin', portal);
                }
                return portal;
            };

            const removePortalImmediately = () => {
                document.getElementById(PORTAL_ID)?.remove();
            };

            // Livewire invokes prefetch.whenFailed synchronously after the rejected
            // promise reaches sendNavigateRequest. Suppress that continuation, not
            // a later genuine click (including a retry of the very same URI).
            const suppressRejectedPrefetch = (entry) => {
                if (! entry.startedAsPrefetch || ! entry.intent || entry.fallbackSuppressed) {
                    return;
                }
                entry.fallbackSuppressed = true;
                let tokens = pendingPrefetchFallbacks.get(entry.uri);
                if (! tokens) {
                    tokens = new Set();
                    pendingPrefetchFallbacks.set(entry.uri, tokens);
                }
                const token = Symbol();
                tokens.add(token);
                // The fallback is in this task's microtask queue. If no fallback
                // is attached, do not poison a future input event's prefetch.
                setTimeout(() => {
                    tokens.delete(token);
                    if (! tokens.size && pendingPrefetchFallbacks.get(entry.uri) === tokens) {
                        pendingPrefetchFallbacks.delete(entry.uri);
                    }
                }, 0);
            };

            const consumeFallbackSuppression = (uri) => {
                const tokens = pendingPrefetchFallbacks.get(uri);
                if (! tokens?.size) {
                    return false;
                }
                tokens.delete(tokens.values().next().value);
                if (! tokens.size) {
                    pendingPrefetchFallbacks.delete(uri);
                }
                return true;
            };

            const cancelTrackedEntry = (entry) => {
                if (! entry || entry.cancelled) {
                    return;
                }
                entry.cancelled = true;
                try {
                    entry.controller.abort();
                } catch {
                    // Ignore controller abort errors.
                }
                entry.cancelReject(makeAbortError());
            };

            const cancelIntent = (intent) => {
                if (! intent || intent.cancelled) {
                    return;
                }
                intent.cancelled = true;
                intent.entries.forEach((entry) => cancelTrackedEntry(entry));
                intent.entries.clear();
            };

            const cancelActiveIntent = () => {
                if (state.activeIntent) {
                    cancelIntent(state.activeIntent);
                    state.activeIntent = null;
                }
            };

            const bindExistingPrefetchesToIntent = (intent) => {
                const set = inFlightByUri.get(intent.uri);
                if (! set) {
                    return;
                }
                set.forEach((entry) => {
                    if (! entry.cancelled && ! entry.intent) {
                        entry.intent = intent;
                        intent.entries.add(entry);
                    }
                });
            };

            const recordPrefetchFailure = (uri, info) => {
                recentPrefetchErrors.set(uri, {
                    ...info,
                    expiresAt: performance.now() + 650,
                });
            };

            const consumePrefetchFailure = (uri) => {
                const hit = recentPrefetchErrors.get(uri);
                if (! hit) {
                    return null;
                }
                recentPrefetchErrors.delete(uri);
                if (performance.now() > hit.expiresAt) {
                    return null;
                }
                return hit;
            };

            const authorizedDestinationLabel = (rawUrl) => {
                const path = normalizePath(rawUrl);
                const section = Array.from(document.querySelectorAll('.fi-page-sub-navigation-sidebar a[href], .fi-page-sub-navigation-dropdown a[href]'))
                    .find(link => normalizePath(link.getAttribute('href')) === path);
                if (section) {
                    return section.querySelector('[class*="label"]')?.textContent.trim() || section.textContent.trim();
                }
                const entries = window.__ADMIN_PREFS_RUNTIME?.config?.entries;
                const entry = Array.isArray(entries) ? entries.find(item => normalizePath(item.path || item.url) === path) : null;
                return typeof entry?.label === 'string' ? entry.label.trim() : '';
            };

            const mountArchetype = (route) => {
                const statusNode = getTemplateNode('status');
                if (!statusNode) return;
                const portal = getOrCreatePortal(route.scope);
                if (!portal) {
                    unlockAllTargets();
                    return;
                }

                // The response has not arrived. We know only the authorized
                // navigation label, not record titles, form fields or actions.
                const label = authorizedDestinationLabel(state.targetUrl);
                statusNode.classList.remove('fi-sr-only');
                statusNode.removeAttribute('data-archetype');
                statusNode.textContent = label ? 'Đang mở ' + label + '…' : 'Đang mở trang…';
                statusNode.dataset.adminNavLabel = statusNode.textContent;

                const indicator = document.createElement('span');
                indicator.className = 'admin-nav-wait-dot';
                indicator.setAttribute('aria-hidden', 'true');
                const cancel = document.createElement('button');
                cancel.type = 'button';
                cancel.className = 'admin-skel-recovery__btn admin-navigation-status__cancel';
                cancel.textContent = 'Dừng';
                cancel.dataset.adminSkelDismiss = '';
                cancel.addEventListener('click', dismissRecovery);

                const row = document.createElement('div');
                row.className = 'admin-navigation-status__row';
                row.append(indicator, statusNode, cancel);
                portal.dataset.adminSkeletonArchetype = 'status';
                portal.replaceChildren(row);
                suppressNativeProgress();
                lockTargetRegion(route.scope, portal, true);

            };

            const restoreTriggerFocus = () => {
                const trigger = state.triggerElement;
                state.triggerElement = null;
                if (trigger && trigger.isConnected) {
                    const rect = trigger.getBoundingClientRect();
                    if (rect.width > 0 && rect.height > 0 && ! trigger.closest('[inert]')) {
                        trigger.focus({ preventScroll: true });
                        return;
                    }
                }
                const main = document.getElementById('fi-main-content') || document.querySelector('main.fi-main');
                if (main instanceof HTMLElement) {
                    main.focus({ preventScroll: true });
                }
            };

            const dismissRecovery = () => {
                if (state.sessionExpired) return;
                if (state.permissionDenied) {
                    // The previously rendered source no longer proves current
                    // authority. Replace it with an actual authorized response.
                    revalidateDocument(state.lastCommittedUrl, true);
                    return;
                }
                cancelActiveIntent();
                clearTimers();
                removePortalImmediately();
                unlockAllTargets();
                state.phase = 'idle';
                state.targetUrl = '';
                state.route = null;
                restoreTriggerFocus();
            };

            const showRecovery = (targetUrl, reasonText, options = {}) => {
                const {
                    badge = 'Kết nối bị gián đoạn',
                    title = 'Không thể tải trang',
                    sessionExpired = false,
                    permissionDenied = false,
                    loginUrl = '/admin/login',
                } = options;
                // A late background error must never downgrade a permission
                // quarantine or expired session and restore old data. Only a
                // fresh authorized document clears it; expiry can upgrade 403.
                if (state.sessionExpired && !sessionExpired) return;
                if (state.permissionDenied && !sessionExpired && !permissionDenied) return;
                const activeUrl = targetUrl || state.targetUrl || window.location.href;
                const authQuarantine = sessionExpired || permissionDenied;
                const scope = authQuarantine ? 'main' : (state.route?.scope || 'main');

                cancelActiveIntent();
                clearTimers();
                state.phase = 'error';
                state.sessionExpired = sessionExpired;
                state.permissionDenied = permissionDenied;
                state.loginUrl = loginUrl;
                if (authQuarantine) lockDeniedShell();
                else unlockAllTargets();

                const node = getTemplateNode('error');
                if (! node) {
                    if (authQuarantine) {
                        revalidateDocument(state.lastCommittedUrl, true);
                        return;
                    }
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                    return;
                }

                const badgeEl = node.querySelector('[data-admin-skel-error-badge]');
                if (badgeEl) {
                    badgeEl.textContent = badge;
                }

                const titleEl = node.querySelector('[data-admin-skel-error-title]');
                if (titleEl) {
                    titleEl.textContent = title;
                }

                const detail = node.querySelector('[data-admin-skel-error-detail]');
                if (detail && reasonText) {
                    detail.textContent = reasonText;
                }

                const retryBtn = node.querySelector('[data-admin-skel-retry]');
                const loginBtn = node.querySelector('[data-admin-skel-login]');

                if (sessionExpired) {
                    if (retryBtn) {
                        retryBtn.hidden = true;
                    }
                    if (loginBtn) {
                        loginBtn.hidden = false;
                        loginBtn.addEventListener('click', () => revalidateDocument(loginUrl, true));
                    }
                } else if (retryBtn) {
                    retryBtn.addEventListener('click', () => {
                        if (state.permissionDenied) {
                            revalidateDocument(activeUrl);
                            return;
                        }
                        cancelActiveIntent();
                        clearTimers();
                        removePortalImmediately();
                        unlockAllTargets();
                        state.phase = 'idle';
                        const retryUri = normalizeUri(activeUrl);
                        recentPrefetchErrors.delete(retryUri);

                        // Queue on next microtask so any aborted prefetch fallback settles first.
                        queueMicrotask(() => {
                            pendingPrefetchFallbacks.delete(retryUri);
                            if (window.Livewire && typeof window.Livewire.navigate === 'function') {
                                window.Livewire.navigate(activeUrl);
                            } else {
                                window.location.assign(activeUrl);
                            }
                        });
                    });
                }

                const reloadBtn = node.querySelector('[data-admin-skel-reload]');
                if (reloadBtn) {
                    reloadBtn.hidden = sessionExpired;
                    reloadBtn.addEventListener('click', () => {
                        if (isAuthQuarantined()) revalidateDocument(activeUrl);
                        else window.location.assign(activeUrl);
                    });
                }

                const dismissBtn = node.querySelector('[data-admin-skel-dismiss]');
                if (dismissBtn) {
                    dismissBtn.hidden = sessionExpired;
                    dismissBtn.addEventListener('click', dismissRecovery);
                }

                const frame = document.createElement('div');
                frame.className = 'admin-skel-frame';
                frame.appendChild(node);

                const portal = getOrCreatePortal(scope);
                if (!portal) {
                    if (authQuarantine) revalidateDocument(state.lastCommittedUrl, true);
                    else unlockAllTargets();
                    return;
                }
                portal.dataset.adminSkeletonArchetype = 'error';
                portal.replaceChildren(frame);
                suppressNativeProgress();

                const primaryFocus = sessionExpired
                    ? (loginBtn || reloadBtn || node)
                    : (retryBtn || reloadBtn || node);
                if (authQuarantine) lockDeniedShell(primaryFocus);
                else lockTargetRegion(scope, primaryFocus, true);
                if (primaryFocus && typeof primaryFocus.focus === 'function') {
                    primaryFocus.focus({ preventScroll: true });
                }
            };

            const isLivewireNavigateFetch = (input, init) => {
                const method = String(init?.method || (input instanceof Request ? input.method : 'GET')).toUpperCase();
                if (method !== 'GET') {
                    return false;
                }
                const headers = init?.headers ?? (input instanceof Request ? input.headers : null);
                if (! headers) {
                    return false;
                }
                if (typeof Headers !== 'undefined' && headers instanceof Headers) {
                    return headers.get('X-Livewire-Navigate') === '1'
                        || headers.get('x-livewire-navigate') === '1';
                }
                if (Array.isArray(headers)) {
                    return headers.some(([k, v]) => String(k).toLowerCase() === 'x-livewire-navigate' && String(v) === '1');
                }
                if (typeof headers === 'object') {
                    return Object.keys(headers).some((k) => k.toLowerCase() === 'x-livewire-navigate' && String(headers[k]) === '1');
                }
                return false;
            };

            const describeStatusRecovery = (status) => {
                if (status === 401 || status === 419) {
                    return {
                        badge: 'Phiên đã hết hạn',
                        title: 'Phiên đăng nhập quản trị đã hết hạn',
                        reason: 'Vui lòng đăng nhập lại để tiếp tục thao tác an toàn.',
                        sessionExpired: true,
                        loginUrl: '/admin/login',
                    };
                }
                if (status === 403) {
                    return {
                        badge: 'Không đủ quyền',
                        title: 'Không có quyền truy cập trang này',
                        reason: 'Tài khoản quản trị hiện tại không có quyền mở trang yêu cầu (403).',
                        sessionExpired: false,
                        permissionDenied: true,
                    };
                }
                if (status === 404) {
                    return {
                        badge: 'Không tìm thấy',
                        title: 'Trang không tồn tại',
                        reason: 'Đường dẫn quản trị yêu cầu không còn tồn tại hoặc đã bị thay đổi (404).',
                        sessionExpired: false,
                    };
                }
                return {
                    badge: `Lỗi máy chủ (${status})`,
                    title: 'Không thể tải trang',
                    reason: `Máy chủ quản trị gặp lỗi (${status}). Vui lòng thử lại hoặc tải lại toàn bộ trang.`,
                    sessionExpired: false,
                };
            };

            if (! window.__shopeeAdminSkeletonFetchWrapped && typeof window.fetch === 'function') {
                window.__shopeeAdminSkeletonFetchWrapped = true;
                const nativeFetch = window.fetch.bind(window);

                window.fetch = (input, init) => {
                    if (! isLivewireNavigateFetch(input, init)) {
                        return nativeFetch(input, init);
                    }

                    const rawUrl = typeof input === 'string' ? input : (input?.url || '');
                    const uri = normalizeUri(rawUrl);

                    const matchesActiveIntent = Boolean(
                        state.activeIntent
                        && ! state.activeIntent.cancelled
                        && state.phase === 'fetching'
                        && state.activeIntent.uri === uri
                    );

                    // A failed bound prefetch may try another fetch even though
                    // its intent has been abandoned, or a new same-URI intent exists.
                    if (consumeFallbackSuppression(uri)) {
                        return Promise.reject(makeAbortError('Suppressed stale navigate fallback'));
                    }

                    const controller = new AbortController();
                    const upstreamSignal = init?.signal ?? (input instanceof Request ? input.signal : null);
                    if (upstreamSignal) {
                        if (upstreamSignal.aborted) {
                            controller.abort();
                        } else {
                            upstreamSignal.addEventListener('abort', () => controller.abort(), { once: true });
                        }
                    }

                    let cancelReject;
                    const cancelPromise = new Promise((_, reject) => {
                        cancelReject = reject;
                    });
                    // Prevent unhandled rejection if cancelReject fires after nativeFetch already settled.
                    cancelPromise.catch(() => {});

                    const entry = {
                        uri,
                        rawUrl,
                        controller,
                        cancelled: false,
                        startedAsPrefetch: ! matchesActiveIntent,
                        intent: matchesActiveIntent ? state.activeIntent : null,
                        cancelReject,
                    };

                    if (entry.intent) {
                        entry.intent.entries.add(entry);
                    }

                    let uriSet = inFlightByUri.get(uri);
                    if (! uriSet) {
                        uriSet = new Set();
                        inFlightByUri.set(uri, uriSet);
                    }
                    uriSet.add(entry);

                    const cleanupEntry = () => {
                        const set = inFlightByUri.get(uri);
                        if (set) {
                            set.delete(entry);
                            if (set.size === 0) {
                                inFlightByUri.delete(uri);
                            }
                        }
                        if (entry.intent) {
                            entry.intent.entries.delete(entry);
                        }
                    };

                    const mergedInit = { ...(init || {}), signal: controller.signal };
                    // Only advertise a complete template attached to this
                    // authenticated shell and the matching running controller.
                    const current = document.getElementById('admin-spa-skeleton-templates');
                    let target;
                    try {
                        target = new URL(rawUrl, window.location.origin);
                    } catch {
                        target = null;
                    }
                    const instance = current?.dataset.adminSkeletonInstance;
                    if (target?.origin === window.location.origin
                        && (target.pathname === '/admin' || target.pathname.startsWith('/admin/'))
                        && current?.dataset.adminSkeletonVersion === controllerVersion
                        && expectedArchetypes === 2 && current.content?.children.length === expectedArchetypes
                        && current.content.querySelector('[data-archetype="status"]')
                        && current.content.querySelector('[data-archetype="error"]')
                        && /^[a-f0-9]{64}$/.test(controllerVersion || '')
                        && /^[a-f0-9]{32}$/.test(instance || '')) {
                        const headers = new Headers(mergedInit.headers ?? (input instanceof Request ? input.headers : undefined));
                        headers.set('X-Admin-Skeleton-Capability', `${controllerVersion}:${instance}`);
                        mergedInit.headers = headers;
                    }
                    const fetchPromise = nativeFetch(input, mergedInit);
                    // Suppress unhandled rejection if cancelPromise wins the race first.
                    fetchPromise.catch(() => {});

                    const entryIsStale = () => entry.cancelled
                        || (entry.intent && (entry.intent.cancelled || entry.intent !== state.activeIntent));

                    const rejectEntry = (error) => {
                        cleanupEntry();
                        suppressRejectedPrefetch(entry);
                        throw error;
                    };

                    const handleNetworkFailure = (error) => {
                        if (entryIsStale()) {
                            return rejectEntry(makeAbortError());
                        }

                        const isActiveNow = Boolean(
                            entry.intent
                            && entry.intent === state.activeIntent
                            && ! entry.intent.cancelled
                            && state.phase === 'fetching'
                        );

                        if (! isAbortError(error) && ! controller.signal.aborted) {
                            const netInfo = {
                                badge: 'Mất kết nối',
                                title: 'Không thể tải trang',
                                reason: navigator.onLine === false
                                    ? 'Thiết bị đang ngoại tuyến. Hãy kết nối lại mạng rồi bấm Thử lại.'
                                    : 'Không thể kết nối tới máy chủ quản trị. Vui lòng kiểm tra mạng và thử lại.',
                                sessionExpired: false,
                            };
                            if (isActiveNow) {
                                showRecovery(entry.intent.targetUrl || rawUrl, netInfo.reason, netInfo);
                                return rejectEntry(makeAbortError('Admin SPA network error handled'));
                            }
                            recordPrefetchFailure(uri, netInfo);
                            return rejectEntry(makeAbortError('Admin SPA prefetch network error'));
                        }

                        return rejectEntry(isAbortError(error) ? error : makeAbortError());
                    };

                    return Promise.race([fetchPromise, cancelPromise]).then((response) => {
                        if (entryIsStale()) {
                            return rejectEntry(makeAbortError());
                        }

                        const isActiveNow = Boolean(
                            entry.intent
                            && entry.intent === state.activeIntent
                            && ! entry.intent.cancelled
                            && state.phase === 'fetching'
                        );

                        if (response && response.redirected) {
                            const finalPath = normalizePath(response.url || '');
                            if (finalPath === '/admin/login' || finalPath.startsWith('/admin/login/')) {
                                const info = describeStatusRecovery(401);
                                const loginUrl = safeAdminUrl(response.url) || '/admin/login';
                                if (isActiveNow) {
                                    showRecovery(entry.intent.targetUrl || rawUrl, info.reason, { ...info, loginUrl });
                                    revalidateDocument(loginUrl, true);
                                } else {
                                    recordPrefetchFailure(uri, { ...info, loginUrl });
                                }
                                return rejectEntry(makeAbortError('Redirecting to admin login'));
                            }
                        }

                        if (response && (response.status === 401 || response.status === 419 || response.status === 403 || response.status === 404 || response.status >= 500)) {
                            const info = describeStatusRecovery(response.status);
                            if (isActiveNow) {
                                showRecovery(entry.intent.targetUrl || rawUrl, info.reason, info);
                            } else {
                                recordPrefetchFailure(uri, info);
                            }
                            return rejectEntry(makeAbortError(`Admin SPA HTTP ${response.status}`));
                        }

                        if (response && typeof response.text === 'function') {
                            const originalText = response.text.bind(response);
                            // Keep the entry linked to the intent for the entire
                            // body read; receiving headers does not mean HTML is ready.
                            response.text = () => Promise.race([
                                Promise.resolve().then(originalText),
                                cancelPromise,
                            ]).then((html) => {
                                if (entryIsStale()) return rejectEntry(makeAbortError());
                                cleanupEntry();
                                return html;
                            }, handleNetworkFailure);
                        } else {
                            cleanupEntry();
                        }

                        return response;
                    }, handleNetworkFailure);
                };
            }

            // Bubble on window so ALL document-level guards (admin-preferences-head capture + Filament unsaved-changes-alert) run first.
            window.addEventListener('livewire:navigate', (event) => {
                if (isAuthQuarantined()) {
                    event.preventDefault();
                    // Never let a cached history entry or a navigation triggered
                    // by stale shell metadata render after a denial.
                    revalidateDocument(event.detail?.url || state.lastCommittedUrl);
                    return;
                }
                if (event.defaultPrevented) return;

                if (! document.getElementById(PORTAL_ID)) {
                    clearNativeProgressSuppression();
                }

                const detail = event.detail || {};
                if (detail.cached) {
                    cancelActiveIntent();
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                    state.targetUrl = '';
                    state.route = null;
                    return;
                }

                const rawUrl = detail.url instanceof URL ? detail.url.href : String(detail.url || '');
                if (! rawUrl) {
                    return;
                }

                let dest;
                try {
                    dest = new URL(rawUrl, window.location.origin);
                    if (dest.origin !== window.location.origin) {
                        return;
                    }
                    if (
                        dest.pathname === window.location.pathname
                        && dest.search === window.location.search
                        && dest.hash !== ''
                    ) {
                        return;
                    }
                    if (dest.pathname !== '/admin' && ! dest.pathname.startsWith('/admin/')) {
                        return;
                    }
                } catch {
                    return;
                }

                const uri = normalizeUri(dest.href);
                const route = resolveRoute(dest.href, window.location.href);

                // If mousedown prefetch for this exact click just failed (500/network/401/419), show recovery immediately without double-fetching.
                const prefetchFailure = consumePrefetchFailure(uri);
                if (prefetchFailure) {
                    event.preventDefault();
                    cancelActiveIntent();
                    state.triggerElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;
                    state.targetUrl = dest.href;
                    state.route = route;
                    showRecovery(dest.href, prefetchFailure.reason, prefetchFailure);
                    return;
                }

                cancelActiveIntent();
                clearTimers();

                const seq = ++state.seq;
                const intent = {
                    seq,
                    uri,
                    targetUrl: dest.href,
                    route,
                    fromPath: normalizePath(window.location.pathname),
                    toPath: normalizePath(dest.href),
                    entries: new Set(),
                    cancelled: false,
                };

                state.activeIntent = intent;
                state.phase = 'fetching';
                state.targetUrl = dest.href;
                state.route = route;
                state.triggerElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;

                bindExistingPrefetchesToIntent(intent);
                // The committed sidebar/ARIA state is authoritative until the
                // server's real page is swapped. Superseded locks are restored
                // and replaced synchronously, even for a different pane.
                unlockAllTargets();
                markBusyOnly(route.scope);

                const alreadyVisible = Boolean(document.getElementById(PORTAL_ID));
                if (alreadyVisible) {
                    mountArchetype(route);
                } else {
                    state.delayTimer = setTimeout(() => {
                        if (intent.cancelled || state.activeIntent !== intent || state.phase !== 'fetching') {
                            return;
                        }
                        mountArchetype(route);
                    }, DELAY_MS);
                }

                state.longLoadTimer = setTimeout(() => {
                    if (intent.cancelled || state.activeIntent !== intent || state.phase !== 'fetching') {
                        return;
                    }
                    const portal = document.getElementById(PORTAL_ID);
                    if (! portal) {
                        return;
                    }
                    portal.dataset.adminSkelLong = 'true';
                    const statusNode = portal.querySelector('.admin-skel-status');
                    if (statusNode) {
                        statusNode.textContent = (statusNode.dataset.adminNavLabel || 'Đang mở trang…') + ' Đang chờ phản hồi từ máy chủ.';
                    }
                }, LONG_LOAD_MS);

                state.timeoutTimer = setTimeout(() => {
                    if (intent.cancelled || state.activeIntent !== intent || state.phase !== 'fetching') {
                        return;
                    }
                    showRecovery(
                        dest.href,
                        'Trang phản hồi quá 15 giây. Bạn có thể thử điều hướng lại hoặc tải lại toàn bộ trang.',
                        {
                            badge: 'Phản hồi quá chậm',
                            title: 'Không thể tải trang',
                        }
                    );
                }, TIMEOUT_MS);
            });

            window.addEventListener('popstate', (event) => {
                if (isAuthQuarantined()) {
                    event.stopImmediatePropagation();
                    revalidateDocument(window.location.href, true);
                    return;
                }
                if (state.activeIntent && state.phase === 'fetching') {
                    cancelActiveIntent();
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                }
            }, true);

            // Native retry may leave the denied document in the browser's
            // back-forward cache. A restored document is not a fresh authorization.
            window.addEventListener('pageshow', (event) => {
                if (event.persisted && isAuthQuarantined()) {
                    lockDeniedShell();
                    revalidateDocument(window.location.href, true);
                }
            });

            let lastSwappedIntent = null;

            document.addEventListener('livewire:navigating', (event) => {
                if (isAuthQuarantined()) {
                    lockDeniedShell();
                    event.detail?.onSwap?.(() => lockDeniedShell());
                    revalidateDocument(state.lastCommittedUrl, true);
                    return;
                }
                const currentIntent = state.activeIntent;
                lastSwappedIntent = currentIntent;

                if (state.phase === 'fetching') {
                    state.phase = 'swapping';
                    clearTimeout(state.delayTimer);
                    clearTimeout(state.longLoadTimer);
                    clearTimeout(state.timeoutTimer);
                    state.delayTimer = null;
                    state.longLoadTimer = null;
                    state.timeoutTimer = null;
                }

                // Livewire snapshots the outgoing HTML immediately after this
                // event. Never persist transient hidden/inert/loader DOM in Back.
                removePortalImmediately();
                unlockAllTargets();
                activeTableTrackers.forEach(tracker => {
                    tracker.destroy();
                    tracker.ctn.removeAttribute('aria-busy');
                    tracker.ctn.classList.remove('fi-ta-content-loading');
                });
                activeTableTrackers.clear();

                if (typeof event?.detail?.onSwap === 'function') {
                    event.detail.onSwap(syncNativeProgressSuppression);
                }
            });

            const placePostNavigationFocus = (intent) => {
                if (! intent || intent.fromPath === intent.toPath) {
                    return;
                }
                const params = new URLSearchParams(window.location.search);
                if (intent.toPath === '/admin/admin-settings' && params.has('section')) {
                    return;
                }
                const active = document.activeElement;
                if (active && active !== document.body && active !== document.documentElement && active.matches?.('[autofocus], input, textarea, select')) {
                    return;
                }
                const container = getTargetContainer(intent.route?.scope || 'main');
                const heading = container?.querySelector('h1') || document.querySelector('main.fi-main h1');
                if (heading instanceof HTMLElement) {
                    if (! heading.hasAttribute('tabindex')) {
                        heading.setAttribute('tabindex', '-1');
                    }
                    heading.focus({ preventScroll: true });
                    return;
                }
                const main = document.getElementById('fi-main-content') || document.querySelector('main.fi-main');
                if (main instanceof HTMLElement) {
                    main.focus({ preventScroll: true });
                }
            };

            document.addEventListener('livewire:navigated', () => {
                if (isAuthQuarantined()) {
                    lockDeniedShell();
                    revalidateDocument(state.lastCommittedUrl, true);
                    return;
                }
                state.lastCommittedUrl = window.location.href;
                const currentTemplate = document.getElementById('admin-spa-skeleton-templates');
                const currentVersion = currentTemplate?.dataset.adminSkeletonVersion;
                if (currentVersion && currentVersion !== controllerVersion) {
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    reloadForNewController();
                    return;
                }
                const finishedIntent = lastSwappedIntent || state.activeIntent;
                lastSwappedIntent = null;

                state.activeIntent = null;
                state.triggerElement = null;
                queueMicrotask(syncNativeProgressSuppression);

                clearTimeout(state.delayTimer);
                clearTimeout(state.longLoadTimer);
                clearTimeout(state.timeoutTimer);
                state.delayTimer = null;
                state.longLoadTimer = null;
                state.timeoutTimer = null;

                unlockAllTargets();

                if (state.phase !== 'error') {
                    clearTimers();
                    removePortalImmediately();
                    state.phase = 'idle';
                    state.targetUrl = '';
                    state.route = null;
                    state.sessionExpired = false;
                }

                placePostNavigationFocus(finishedIntent);
                cleanupDetachedTables();
                attachAllTables();
            });

            // Keyboard protection while covered by loading overlay or recovery card.
            document.addEventListener('keydown', (event) => {
                if (isAuthQuarantined() && (event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    return;
                }
                const portal = document.getElementById(PORTAL_ID);
                if (! portal) {
                    return;
                }
                if (event.key === 'Escape' && state.phase === 'error') {
                    event.preventDefault();
                    if (!state.sessionExpired) dismissRecovery();
                    return;
                }
                const active = document.activeElement;
                if (state.phase === 'fetching') {
                    if (active === portal && (event.key === 'Enter' || event.key === ' ')) {
                        event.preventDefault();
                        return;
                    }
                    const locked = document.querySelector('[data-admin-skel-locked="true"]');
                    if (locked && active && locked.contains(active) && (event.key === 'Enter' || event.key === ' ')) {
                        event.preventDefault();
                        event.stopImmediatePropagation();
                    }
                }
            }, true);

            window.addEventListener('offline', () => {
                if (state.phase === 'fetching') {
                    showRecovery(
                        state.targetUrl,
                        'Thiết bị đang ngoại tuyến. Hãy kết nối lại mạng rồi bấm Thử lại.',
                        {
                            badge: 'Ngoại tuyến',
                            title: 'Không có kết nối mạng',
                        }
                    );
                }
            });

            /* Native Filament loading: preserve the actual table, labels, controls
               and layout. Only record values/actions are masked in their own cells. */
            const observedTables = new WeakSet();
            const activeTableTrackers = new Set();

            const cleanupDetachedTables = () => {
                activeTableTrackers.forEach((tracker) => {
                    if (! tracker.ctn.isConnected) {
                        tracker.destroy();
                        activeTableTrackers.delete(tracker);
                    }
                });
            };

            const attachTableObserver = (ctn) => {
                if (observedTables.has(ctn)) return;
                observedTables.add(ctn);

                const lockedRegions = new Map();
                let timer = null;
                const isTableBusy = () => (ctn.hasAttribute('aria-busy') && ctn.getAttribute('aria-busy') !== 'false')
                    || ctn.classList.contains('fi-ta-content-loading');

                const restoreRegions = () => {
                    lockedRegions.forEach((wasInert, region) => { region.inert = wasInert; });
                    lockedRegions.clear();
                };

                const removeMask = () => {
                    clearTimeout(timer);
                    timer = null;
                    restoreRegions();
                    delete ctn.dataset.adminTaSkel;
                };

                const syncRegions = () => {
                    const tableMain = ctn.closest('.fi-ta-main');
                    const regions = new Set([
                        ...ctn.querySelectorAll(':scope > .fi-ta-table > tbody, :scope > .fi-ta-content'),
                        ...tableMain?.querySelectorAll(':scope > .fi-ta-empty-state-ctn') || [],
                    ]);
                    lockedRegions.forEach((wasInert, region) => {
                        if (!regions.has(region)) {
                            region.inert = wasInert;
                            lockedRegions.delete(region);
                        }
                    });
                    regions.forEach(region => {
                        if (lockedRegions.has(region)) return;
                        if (region.contains(document.activeElement)) {
                            const control = ctn.closest('.fi-ta')?.querySelector('.fi-ta-search-field input, .fi-ta-header-toolbar button:not([disabled])');
                            if (control) control.focus({ preventScroll: true });
                            else if (document.activeElement instanceof HTMLElement) document.activeElement.blur();
                        }
                        lockedRegions.set(region, region.inert);
                        region.inert = true;
                    });
                };

                const syncTableLoading = () => {
                    if (!ctn.isConnected) {
                        tracker.destroy();
                        activeTableTrackers.delete(tracker);
                        return;
                    }
                    if (!isTableBusy()) {
                        removeMask();
                        return;
                    }

                    syncRegions();
                    if (ctn.dataset.adminTaSkel === 'visible' || timer !== null) return;
                    timer = setTimeout(() => {
                        timer = null;
                        if (ctn.isConnected && isTableBusy()) {
                            ctn.dataset.adminTaSkel = 'visible';
                        }
                    }, TABLE_DELAY_MS);
                };

                const observer = new MutationObserver(syncTableLoading);
                observer.observe(ctn, {
                    attributes: true,
                    attributeFilter: ['aria-busy', 'class'],
                    childList: true,
                    subtree: true,
                });
                const tracker = {
                    ctn,
                    destroy: () => {
                        observer.disconnect();
                        removeMask();
                        observedTables.delete(ctn);
                    },
                };
                activeTableTrackers.add(tracker);
                syncTableLoading();
            };

            const attachAllTables = () => {
                cleanupDetachedTables();
                document.querySelectorAll('.fi-ta-content-ctn').forEach(attachTableObserver);
            };

            attachAllTables();
            document.addEventListener('alpine:initialized', attachAllTables, { once: true });

            window.__shopeeAdminSkeleton = {
                version: controllerVersion,
                resolveRoute,
                showRecovery,
                cancelActiveNavigation: () => {
                    if (isAuthQuarantined()) return;
                    cancelActiveIntent();
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                },
                hide: () => {
                    if (isAuthQuarantined()) return;
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                },
                attachTables: attachAllTables,
                timing: { DELAY_MS, TABLE_DELAY_MS, LONG_LOAD_MS, TIMEOUT_MS },
            };
        })();
    </script>
    @endunless
@endif
