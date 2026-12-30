import { initAnalytics, syncAnalytics, pauseAnalytics } from './seo-analytics';
import { initInternalAnalytics, syncInternalAnalytics } from './internal-analytics';
import { initHomeScreenInstall } from './home-screen-install';

const numberFormat = new Intl.NumberFormat('vi-VN');
const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
const PAGE_SKELETON_DELAY_MS = 0;
const SKELETON_MIN_SHOW_MS = 180;
const SKELETON_FADE_MS = 150;
const shimmerDelay = PAGE_SKELETON_DELAY_MS;

function waitMinSkeleton(shownAt, signal) {
    if (shownAt === null) return Promise.resolve();
    const remaining = Math.max(0, SKELETON_MIN_SHOW_MS - (performance.now() - shownAt));
    if (remaining <= 0 || signal?.aborted) return Promise.resolve();
    return new Promise((resolve) => {
        const onAbort = () => {
            clearTimeout(timer);
            resolve();
        };
        const timer = setTimeout(() => {
            signal?.removeEventListener('abort', onAbort);
            resolve();
        }, remaining);
        signal?.addEventListener('abort', onAbort, { once: true });
    });
}

function cloneVariantDetail(variant, selector) {
    const node = document.getElementById('page-navigation-template')?.content
        .querySelector(`[data-page-variant="${variant}"] ${selector}`);
    return node ? node.cloneNode(true) : null;
}

function reveal(element) {
    if (!reducedMotion.matches) {
        element.animate?.([{ opacity: 0, transform: 'translateY(6px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: SKELETON_FADE_MS, easing: 'ease-out' });
    }
}

function showImageFallback(image) {
    image.hidden = true;
    const placeholder = image.nextElementSibling;
    if (placeholder?.hasAttribute('data-image-placeholder')) placeholder.hidden = false;
}

function initImageFallbacks() {
    document.addEventListener('error', (event) => {
        if (event.target instanceof HTMLImageElement && event.target.hasAttribute('data-image-fallback')) {
            showImageFallback(event.target);
        }
    }, true);
    for (const image of document.querySelectorAll('img[data-image-fallback]')) {
        if (image.complete && !image.naturalWidth) showImageFallback(image);
    }
}

function setFieldFeedback(feedback, message = '') {
    feedback.textContent = message;
    feedback.hidden = !message;
    if (!feedback.id) return;
    const control = feedback.closest('form')?.querySelector(`[aria-describedby~="${CSS.escape(feedback.id)}"]`);
    control?.setAttribute('aria-invalid', String(Boolean(message)));
    return control;
}

function responseServerNowMs(response) {
    const parsed = Date.parse(response?.headers?.get?.('date') || '');
    return Number.isFinite(parsed) ? parsed : Date.now();
}

function resolveServerDeadlineMs(payload, absoluteKey = 'expires') {
    const ttl = Number(payload?.expires_in ?? payload?.remaining_seconds ?? payload?.ttl_seconds);
    if (Number.isFinite(ttl) && ttl >= 0) return Date.now() + ttl * 1000;
    const absolute = Number(payload?.[absoluteKey]);
    if (!Number.isFinite(absolute) || absolute <= 0) return null;
    const payloadServerNow = Number(payload?._serverNowMs);
    const serverTime = Number(payload?.server_time);
    const serverNowMs = Number.isFinite(payloadServerNow)
        ? payloadServerNow
        : Number.isFinite(serverTime) && serverTime > 0 ? serverTime * 1000 : null;
    if (serverNowMs !== null) return Date.now() + Math.max(0, absolute * 1000 - serverNowMs);
    return absolute * 1000;
}

function followAuthRedirect(response) {
    if (!response.redirected) return false;
    const destination = new URL(response.url, location.origin);
    if (destination.origin !== location.origin) return false;
    window.location.assign(destination.href);
    return true;
}

function handleExpiredSession(response) {
    if (followAuthRedirect(response)) return true;
    if (response.status === 401 || response.status === 419) {
        window.location.reload();
        return true;
    }
    return false;
}

function showErrorWithReload(element, message) {
    const link = document.createElement('a');
    link.href = location.href;
    link.className = 'text-link';
    link.dataset.pageFullReload = '';
    link.textContent = 'Tải lại trang';
    element.replaceChildren(document.createTextNode(message + ' '), link);
    element.hidden = false;
}

export function stripVietnameseDiacritics(value) {
    return String(value ?? '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/[đĐ]/g, (ch) => (ch === 'đ' ? 'd' : 'D'));
}

export function normalizeBankAccountName(value) {
    return stripVietnameseDiacritics(value)
        .toUpperCase()
        .replace(/[^A-Z\s]/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
}

export function formatVnd(amount) {
    const num = Math.round(Number(amount) || 0);
    return `${numberFormat.format(num)}đ`;
}

export async function copyToClipboard(text) {
    if (!text) return false;

    if (navigator.clipboard && window.isSecureContext) {
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch {
            // Fall through to legacy execCommand fallback
        }
    }

    const previousFocus = document.activeElement;
    const host = document.querySelector('dialog[open]') || document.body;
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.style.position = 'fixed';
    textarea.style.opacity = '0';
    textarea.style.pointerEvents = 'none';
    host.appendChild(textarea);
    textarea.select();

    try {
        return document.execCommand('copy');
    } catch {
        return false;
    } finally {
        textarea.remove();
        previousFocus?.focus?.({ preventScroll: true });
    }
}

/* ============================================================================
   2. Top 2px Orange Navigation Progress Bar
   ============================================================================ */

const NavProgress = (() => {
    let bar = null;
    let activeCount = 0;
    let trickleTimer = null;
    let hideTimer = null;
    let width = 0;

    function getBar() {
        if (!bar) {
            bar = document.getElementById('nav-progress-bar');
        }
        return bar;
    }

    function setWidth(pct) {
        const el = getBar();
        if (!el) return;
        width = pct;
        el.style.transform = 'scaleX(' + pct / 100 + ')';
    }

    function start() {
        const el = getBar();
        if (!el) return;

        activeCount += 1;
        clearTimeout(hideTimer);

        if (activeCount === 1) {
            el.classList.add('is-active');
            setWidth(18);
            clearInterval(trickleTimer);
            trickleTimer = setInterval(() => {
                if (width < 84) {
                    const step = width < 45 ? 12 : width < 70 ? 6 : 2;
                    setWidth(Math.min(86, width + step));
                }
            }, 220);
        }
    }

    function done(force = false) {
        const el = getBar();
        if (!el) return;

        activeCount = force ? 0 : Math.max(0, activeCount - 1);
        if (activeCount > 0) return;

        clearInterval(trickleTimer);
        setWidth(100);

        hideTimer = setTimeout(() => {
            el.classList.remove('is-active');
            setTimeout(() => {
                if (activeCount === 0) setWidth(0);
            }, 220);
        }, 160);
    }

    function init() {
        document.addEventListener('click', (event) => {
            if (event.defaultPrevented || event.button !== 0) return;
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;

            const link = event.target.closest('a[href]');
            if (!link) return;
            if (link.hasAttribute('download') || link.hasAttribute('data-no-progress') || link.hasAttribute('data-ajax-link') || link.closest('[data-ajax-pagination]')) {
                return;
            }
            if (link.target && link.target !== '_self') return;

            const href = link.getAttribute('href') || '';
            if (href === '' || href.startsWith('#') || href.startsWith('javascript:') || href.startsWith('mailto:') || href.startsWith('tel:')) {
                return;
            }

            try {
                const url = new URL(link.href, window.location.origin);
                if (url.origin !== window.location.origin) return;
                if (url.pathname === window.location.pathname && url.search === window.location.search && url.hash) {
                    return;
                }
                start();
            } catch {
                // Ignore malformed URLs
            }
        });

        document.addEventListener('submit', (event) => {
            if (event.defaultPrevented) return;
            const form = event.target;
            if (!(form instanceof HTMLFormElement)) return;
            if (form.method === 'dialog' || form.getAttribute('method')?.toLowerCase() === 'dialog'
                || form.hasAttribute('data-no-progress') || form.hasAttribute('data-ajax-form')) return;
            start();
        });

        window.addEventListener('pageshow', () => done(true));
    }

    return { init, start, done };
})();

/* ============================================================================
   3. Toast Notification Stack
   ============================================================================ */

const TOAST_ICONS = {
    success: "<svg class=\"ui-icon\" fill=\"none\" viewBox=\"0 0 24 24\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"12\" r=\"10\" /><path d=\"m16 9-5.5 5.5L8 12\" /></svg>",
    error: "<svg class=\"ui-icon\" fill=\"none\" viewBox=\"0 0 24 24\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"12\" r=\"10\" /><line x1=\"12\" x2=\"12\" y1=\"8\" y2=\"12\" /><line x1=\"12\" x2=\"12.01\" y1=\"16\" y2=\"16\" /></svg>",
    warning: "<svg class=\"ui-icon\" fill=\"none\" viewBox=\"0 0 24 24\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3\" /><path d=\"M12 9v4\" /><path d=\"M12 17h.01\" /></svg>",
    info: "<svg class=\"ui-icon\" fill=\"none\" viewBox=\"0 0 24 24\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"12\" r=\"10\" /><path d=\"M12 16v-4\" /><path d=\"M12 8h.01\" /></svg>",
};

export function showToast(message, tone = 'info', duration = 3800) {
    const root = document.getElementById('toast-root');
    if (!root || !message) return;

    // Limit to 3 stacked toasts
    while (root.children.length >= 3) {
        root.firstElementChild?.remove();
    }

    const item = document.createElement('div');
    item.className = 'toast-item';
    item.dataset.tone = tone;
    item.setAttribute('role', tone === 'error' ? 'alert' : 'status');

    const iconWrap = document.createElement('span');
    iconWrap.innerHTML = TOAST_ICONS[tone] || TOAST_ICONS.info;

    const textWrap = document.createElement('p');
    textWrap.className = 'text-sm font-medium text-foreground leading-snug flex-1';
    textWrap.textContent = message;

    const closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'toast-dismiss';
    closeBtn.setAttribute('aria-label', 'Đóng thông báo');
    closeBtn.innerHTML = "<svg class=\"ui-icon\" fill=\"none\" viewBox=\"0 0 24 24\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M18 6 6 18\" /><path d=\"m6 6 12 12\" /></svg>";

    let dismissed = false;
    let dismissTimer = null;
    let remaining = duration;
    let timerStartedAt = 0;

    const cleanup = () => {
        item.remove();
        if (root.children.length === 0 && typeof root.hidePopover === 'function') {
            try { root.hidePopover(); } catch { /* Popover may already be closed. */ }
        }
    };

    const dismiss = () => {
        if (dismissed) return;
        dismissed = true;
        clearTimeout(dismissTimer);
        if (reducedMotion.matches) { cleanup(); return; }
        const animation = item.animate?.([{ opacity: 1 }, { opacity: 0 }], { duration: 130 });
        if (animation) animation.finished.then(cleanup, cleanup);
        else cleanup();
    };

    const scheduleDismiss = (delay) => {
        if (delay <= 0 || dismissed) return;
        clearTimeout(dismissTimer);
        timerStartedAt = Date.now();
        dismissTimer = setTimeout(dismiss, delay);
    };

    const pauseDismiss = () => {
        if (duration <= 0 || dismissed || !dismissTimer) return;
        clearTimeout(dismissTimer);
        dismissTimer = null;
        remaining = Math.max(800, remaining - (Date.now() - timerStartedAt));
    };

    closeBtn.addEventListener('click', dismiss);
    item.addEventListener('mouseenter', pauseDismiss);
    item.addEventListener('focusin', pauseDismiss);
    item.addEventListener('mouseleave', () => scheduleDismiss(remaining));
    item.addEventListener('focusout', (event) => {
        if (!item.contains(event.relatedTarget)) scheduleDismiss(remaining);
    });

    item.append(iconWrap, textWrap, closeBtn);
    root.appendChild(item);
    if (typeof root.showPopover === 'function') {
        try {
            if (!root.matches(':popover-open')) root.showPopover();
        } catch {
            // Fall back to fixed z-index positioning when popover is unsupported.
        }
    }
    reveal(item);

    if (duration > 0) {
        scheduleDismiss(duration);
    }
}

function initFlashToasts() {
    const root = document.getElementById('toast-root');
    if (!root || !root.dataset.flashToasts) return;

    try {
        const items = JSON.parse(root.dataset.flashToasts);
        if (Array.isArray(items)) {
            items.forEach((entry, idx) => {
                if (entry && entry.message) {
                    setTimeout(() => showToast(entry.message, entry.tone || 'info'), idx * 140);
                }
            });
        }
    } catch {
        // Ignore invalid flash JSON
    }
}

/* ============================================================================
   4. Declarative One-Tap Copy Buttons
   ============================================================================ */

function initCopyButtons() {
    document.addEventListener('click', async (event) => {
        const btn = event.target.closest('[data-copy-text], [data-copy-target]');
        if (!btn) return;
        if (btn.hasAttribute('data-voucher-copy')) {
            const card = btn.closest('[data-voucher-id]') ?? btn.closest('[data-voucher-terms-dialog]')?.voucherCard;
            if (btn.disabled || !card?.isConnected || voucherNeedsRefresh(card)) {
                showToast('Thông tin voucher đã thay đổi. Hãy cập nhật danh sách trước khi sao chép.', 'warning');
                return;
            }
        }

        let text = btn.getAttribute('data-copy-text') || '';
        if (!text && btn.hasAttribute('data-copy-target')) {
            const target = document.querySelector(btn.getAttribute('data-copy-target'));
            text = target ? (target.value ?? target.textContent ?? '').trim() : '';
        }

        if (!text) return;

        const ok = await copyToClipboard(text);
        if (!ok) {
            showToast('Không thể sao chép tự động, vui lòng bôi đen để copy.', 'warning');
            return;
        }

        const successMsg = btn.getAttribute('data-copy-toast') || 'Đã sao chép vào bộ nhớ tạm.';
        if (!btn.hasAttribute('data-voucher-copy')) showToast(successMsg, 'success', 2400);

        const doneDuration = btn.hasAttribute('data-voucher-copy') ? 2000 : 1800;
        btn.dataset.copied = 'true';
        clearTimeout(btn._copiedStateTimer);
        btn._copiedStateTimer = setTimeout(() => {
            delete btn.dataset.copied;
        }, doneDuration);

        const labelEl = btn.querySelector('[data-copy-label]');
        if (labelEl) {
            const original = labelEl.dataset.originalLabel || labelEl.textContent;
            labelEl.dataset.originalLabel = original;
            labelEl.textContent = btn.getAttribute('data-copy-done') || 'Đã sao chép';
            clearTimeout(btn._copyTimer);
            btn._copyTimer = setTimeout(() => {
                labelEl.textContent = original;
            }, doneDuration);
        } else if (!btn.querySelector('[data-copied-icon]')) {
            const icon = btn.querySelector('svg.ui-icon');
            if (icon) {
                if (!btn._origIconHtml) btn._origIconHtml = icon.innerHTML;
                icon.innerHTML = '<path d="M20 6 9 17l-5-5" />';
                clearTimeout(btn._copyTimer);
                btn._copyTimer = setTimeout(() => {
                    if (icon.isConnected && btn._origIconHtml) icon.innerHTML = btn._origIconHtml;
                }, doneDuration);
            }
        }
    });
}

/* ============================================================================
   5. Generic AJAX Container Loader with Shimmer Skeletons
   ============================================================================ */


const ajaxControllers = new Map();
const dealsSnapshots = new Map();
let dealsViewUrl = '';

function enhanceDeals() {
    const root = document.querySelector('[data-deals-root]');
    if (!root) return;
    root.classList.add('sp-deals-enhanced');
    const results = root.querySelector('[data-deals-results]');
    if (results) {
        results.setAttribute('role', 'region');
        results.setAttribute('aria-label', 'Danh sách sản phẩm');
    }
    for (const img of root.querySelectorAll('.sp-card-img')) {
        if (img.complete && !img.naturalWidth) {
            img.hidden = true;
            img.nextElementSibling?.removeAttribute('hidden');
        }
    }
    for (const node of root.querySelectorAll('[data-deal-preview], [data-deals-filter-open]')) { node.hidden = false; node.disabled = false; }
    root.dispatchEvent(new Event('deals:rendered'));
}

function rememberDeals() {
    const root = document.querySelector('[data-deals-root]');
    const content = root?.querySelector('[data-ajax-content]');
    if (!content || !dealsViewUrl || content.querySelector('[data-deals-pending], [data-deals-more-loading], [data-deals-loading-more]') || content.getAttribute('aria-busy') === 'true') return;
    dealsSnapshots.delete(dealsViewUrl);
    dealsSnapshots.set(dealsViewUrl, { html: content.innerHTML, scroll: window.scrollY });
    while (dealsSnapshots.size > 6) dealsSnapshots.delete(dealsSnapshots.keys().next().value);
}

function restoreDeals(url) {
    const snapshot = dealsSnapshots.get(url.href);
    const container = ajaxContainer('deals');
    const content = container?.querySelector('[data-ajax-content]');
    if (!snapshot || !content) return false;
    ajaxControllers.get('deals')?.abort();
    ajaxControllers.delete('deals');
    content.innerHTML = snapshot.html;
    content.removeAttribute('aria-busy');
    container.removeAttribute('data-deferred-deals');
    container.querySelector('[data-ajax-feedback]')?.remove();
    updateFilterTabs(container, url);
    dealsViewUrl = url.href;
    enhanceDeals();
    window.scrollTo({ top: snapshot.scroll, behavior: 'instant' });
    return true;
}

function ajaxContainer(name) {
    return Array.from(document.querySelectorAll('[data-ajax-container]')).find((element) => element.dataset.ajaxContainer === name);
}

function updateFilterTabs(container, url) {
    const name = container.dataset.ajaxContainer;
    const filter = name === 'orders' ? 'status' : 'tab';
    const fallback = name === 'orders' ? 'all' : (name === 'deals' ? 'products' : 'ledger');
    const selected = url.searchParams.get(filter) || fallback;
    for (const link of container.querySelectorAll('[data-ajax-tabs] a[data-ajax-link]')) {
        const active = (new URL(link.href).searchParams.get(filter) || fallback) === selected;
        link.dataset.active = String(active);
        if (active) link.setAttribute('aria-current', 'page');
        else link.removeAttribute('aria-current');
    }
}

function resolveAjaxSkeleton(stage, name, target) {
    const skeletons = Array.from(stage?.querySelectorAll('[data-ajax-skeleton]') || []);
    if (skeletons.length <= 1) return skeletons[0] || null;

    let desired = '';
    if (name === 'deals') {
        const tab = target.searchParams.get('tab') || 'products';
        const hasShopId = Number(target.searchParams.get('shop_id') || 0) > 0;
        if (tab === 'campaigns') desired = 'campaigns';
        else if (tab === 'shops' && !hasShopId) desired = 'shops';
        else desired = 'products';
    } else if (name === 'wallet') {
        desired = (target.searchParams.get('tab') || 'ledger') === 'withdrawals' ? 'withdrawals' : 'ledger';
    }

    return skeletons.find((el) => el.dataset.skeletonVariant === desired) || skeletons[0];
}

function expandDealSkeleton(root) {
    const grid = root.querySelector('[data-deal-skeleton-count]');
    const card = grid?.firstElementChild;
    if (!card) return;
    const count = Number(grid.dataset.dealSkeletonCount);
    grid.removeAttribute('data-deal-skeleton-count');
    for (let index = 1; index < count; index++) grid.append(card.cloneNode(true));
}

export async function loadAjaxContainer(name, url, options = {}) {
    const container = ajaxContainer(name);
    const content = container?.querySelector('[data-ajax-content]');
    if (!content) return false;
    const stage = content.closest('[data-ajax-stage]') || content.querySelector('[data-ajax-stage]');

    const target = new URL(url, window.location.href);
    if (target.origin !== window.location.origin) return false;
    target.searchParams.delete('partial');
    target.searchParams.delete('shell');
    target.searchParams.delete('eager');
    if (name === 'deals') {
        document.querySelector('[data-deals-root]')?.dispatchEvent(new Event('deals:changing'));
        rememberDeals();
        if (options.restore && restoreDeals(target)) return true;
        updateFilterTabs(container, target);
        if (!options.deferred && target.href !== dealsViewUrl) {
            const tab = target.searchParams.get('tab') || 'products';
            const kind = tab === 'shops' && !target.searchParams.get('shop_id') ? 'shops' : tab === 'campaigns' ? 'campaigns' : 'products';
            const region = content.querySelector('[data-deals-results]');
            const skeleton = container.closest('[data-deals-root]')?.querySelector('template[data-deals-more-template]')?.content.querySelector('[data-skeleton-variant="' + kind + '"]')?.cloneNode(true);
            if (region && skeleton) {
                expandDealSkeleton(skeleton);
                region.replaceChildren(skeleton);
                dealsViewUrl = '';
            }
        }
    }
    const fetchUrl = new URL(target);
    fetchUrl.searchParams.set('partial', '1');

    if (name === 'wallet') {
        container.closest('[data-wallet-root]')?.dispatchEvent(new Event('wallet:changing'));
        updateFilterTabs(container, target);
    }
    if (name === 'orders') {
        container.closest('[data-order-root]')?.dispatchEvent(new Event('orders:changing'));
        updateFilterTabs(container, target);
        revealOrderTab(container);
    }
    const allSkeletons = Array.from(stage?.querySelectorAll('[data-ajax-skeleton]') || []);
    const skeleton = resolveAjaxSkeleton(stage, name, target);

    ajaxControllers.get(name)?.abort();
    const controller = new AbortController();
    ajaxControllers.set(name, controller);
    container.querySelector('[data-ajax-feedback]')?.remove();

    const feedback = document.createElement('div');
    feedback.className = 'ajax-feedback sr-only';
    feedback.dataset.ajaxFeedback = '';
    const status = document.createElement('p');
    status.setAttribute('role', 'status');
    status.textContent = 'Đang tải…';
    feedback.append(status);
    (['orders','wallet'].includes(name) ? content : (stage ?? content)).before(feedback);
    content.setAttribute('aria-busy', 'true');
    let skeletonShownAt = null;
    if (name !== 'deals' && skeleton) {
        for (const el of allSkeletons) el.hidden = el !== skeleton;
        stage.setAttribute('data-loading', '');
        skeletonShownAt = performance.now();
    }
    NavProgress.start();

    try {
        // Render the real filter/search layout first; only the result region waits for AddLiveTag.
        if (name === 'deals' && !options.deferred) {
            const shellUrl = new URL(fetchUrl);
            shellUrl.searchParams.set('shell', '1');
            const shell = await fetch(shellUrl, {
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Deals-Shell': '1', Accept: 'text/html' },
                signal: controller.signal,
                cache: 'no-store',
            });
            if (ajaxControllers.get(name) !== controller) return false;
            if (handleExpiredSession(shell)) return false;
            if (!shell.ok) throw new Error('Shell request failed');
            const markup = await shell.text();
            if (ajaxControllers.get(name) !== controller) return false;
            dealsViewUrl = '';
            content.innerHTML = markup;
            enhanceDeals();
            updateFilterTabs(container, target);
            if (options.syncUrl && target.href !== location.href) {
                pauseAnalytics();
                history.pushState(null, '', target);
            }
            if (!content.querySelector('[data-deals-pending]')) {
                feedback.remove();
                dealsViewUrl = target.href;
                return true;
            }
        }

        const response = await fetch(fetchUrl, {
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html, application/json' },
            signal: controller.signal,
            ...(['orders','wallet'].includes(name) ? { cache: 'no-store' } : {}),
        });
        if (ajaxControllers.get(name) !== controller) return false;
        if (handleExpiredSession(response)) return false;
        if (!response.ok) throw new Error('Request failed');

        const data = (response.headers.get('content-type') || '').includes('application/json')
            ? (await response.json()).html
            : await response.text();
        if (ajaxControllers.get(name) !== controller) return false;
        if (typeof data !== 'string') throw new Error('Invalid partial response');

        await waitMinSkeleton(skeletonShownAt, controller.signal);
        if (ajaxControllers.get(name) !== controller || controller.signal.aborted) return false;

        const activeInside = content.contains(document.activeElement) ? document.activeElement : null;
        const focusSelector = activeInside?.id
            ? '#' + CSS.escape(activeInside.id)
            : activeInside?.getAttribute('name')
                ? `[name="${CSS.escape(activeInside.getAttribute('name'))}"]`
                : null;

        if (name === 'deals' && content.querySelector('[data-deals-pending]')) {
            const next = document.createElement('template');
            next.innerHTML = data;
            const incoming = next.content.querySelector('[data-deals-results]');
            const current = content.querySelector('[data-deals-results]');
            if (incoming && current) {
                current.replaceWith(incoming);
                for (const selector of ['[data-deals-pager]', '[data-deals-shop-name]']) {
                    const old = content.querySelector(selector);
                    const fresh = next.content.querySelector(selector);
                    if (old && fresh) old.replaceWith(fresh);
                }
            } else {
                content.innerHTML = data;
            }
        } else {
            content.innerHTML = data;
        }
        feedback.remove();
        if (activeInside && !options.paginated && !content.contains(document.activeElement)) {
            const restored = (focusSelector && content.querySelector(focusSelector))
                || container.querySelector('[data-ajax-tabs] [aria-current="page"]')
                || content.querySelector('h2, h3');
            if (restored) {
                if (restored.matches('h2, h3')) restored.tabIndex = -1;
                restored.focus({ preventScroll: true });
            }
        }
        if (name === 'deals') { dealsViewUrl = target.href; enhanceDeals(); }
        if (container.dataset.syncUrl === 'true') {
            updateFilterTabs(container, target);
            if (options.syncUrl && target.href !== location.href) {
                pauseAnalytics();
                if (['orders','wallet'].includes(name)) {
                    if (name === 'orders') rememberOrderScroll();
                    else rememberWalletScroll();
                    history.replaceState({ ...history.state, pageScroll: window.scrollY }, '', location.href);
                    history.pushState({ pageScroll: window.scrollY }, '', target);
                } else history.pushState(null, '', target);
            }
        }
        if (name === 'wallet') {
            walletViewUrl = target.href;
            syncWalletBalance();
            if (options.restore) window.scrollTo({top:walletScrolls.get(target.href) ?? options.scroll ?? 0,behavior:'instant'});
        }
        if (name === 'orders') {
            orderViewUrl = target.href;
            revealOrderTab(container);
            if (options.restore) window.scrollTo({ top: orderScrolls.get(target.href) ?? options.scroll ?? 0, behavior: 'instant' });
        }
        return true;
    } catch {
        if (ajaxControllers.get(name) !== controller || controller.signal.aborted) return false;
        feedback.classList.remove('sr-only');
        if (name === 'wallet') updateFilterTabs(container, new URL(walletViewUrl || location.href));
        if (name === 'orders') {
            updateFilterTabs(container, new URL(orderViewUrl || location.href));
            revealOrderTab(container);
        }
        if (name === 'deals') {
            content.querySelector('[data-deals-pending]')?.remove();
            status.textContent = 'Chưa tải được danh sách ưu đãi.';
        } else {
            status.textContent = 'Chưa tải được dữ liệu. Nội dung trước vẫn đang hiển thị.';
        }
        const retry = document.createElement('button');
        retry.type = 'button';
        retry.className = 'btn btn-secondary btn-sm';
        retry.textContent = 'Thử lại';
        retry.addEventListener('click', () => loadAjaxContainer(name, target, options));
        feedback.append(retry);
        return false;
    } finally {
        if (ajaxControllers.get(name) === controller) {
            ajaxControllers.delete(name);
            content.removeAttribute('aria-busy');
            if (name === 'deals') {
                rememberDeals();
                document.querySelector('[data-deals-root]')?.dispatchEvent(new Event('deals:rendered'));
            }
            if (allSkeletons.length > 0) {
                for (const el of allSkeletons) el.hidden = true;
                stage.removeAttribute('data-loading');
            }
        }
        NavProgress.done();
    }
}

/* Header-anchored navigation is delegated so it survives soft header replacement. */
const desktopNavigation = window.matchMedia('(min-width: 1280px)');
let siteMenuScroll = null;
let siteMenuBackground = [];

function syncSiteMenuTrigger() {
    const trigger = document.querySelector('[data-site-menu-open]');
    if (trigger) trigger.hidden = false;
}

function openSiteMenu() {
    const menu = document.getElementById('site-menu');
    const trigger = document.querySelector('[data-site-menu-open]');
    if (!menu || menu.hasAttribute('data-open') || desktopNavigation.matches) return;
    siteMenuScroll = { x: window.scrollX, y: window.scrollY };
    menu.removeAttribute('data-instant');
    menu.setAttribute('data-open', '');
    menu.removeAttribute('aria-hidden');
    menu.inert = false;
    siteMenuBackground = Array.from(document.querySelectorAll('body > main, body > footer, .skip-link'))
        .filter((element) => !element.inert);
    for (const element of siteMenuBackground) element.inert = true;
    menu.scrollTop = 0;
    trigger?.setAttribute('aria-expanded', 'true');
    trigger?.setAttribute('aria-label', 'Đóng menu');
    trigger?.focus({ preventScroll: true });
}

function closeSiteMenu({ instant = false, restoreFocus = true } = {}) {
    const menu = document.getElementById('site-menu');
    const trigger = document.querySelector('[data-site-menu-open]');
    if (!menu?.hasAttribute('data-open')) return false;
    if (instant) menu.setAttribute('data-instant', '');
    trigger?.setAttribute('aria-expanded', 'false');
    trigger?.setAttribute('aria-label', 'Mở menu');
    if (restoreFocus && !desktopNavigation.matches) trigger?.focus({ preventScroll: true });
    else if (menu.contains(document.activeElement)) document.activeElement.blur();
    menu.inert = true;
    menu.setAttribute('aria-hidden', 'true');
    menu.removeAttribute('data-open');
    for (const element of siteMenuBackground) element.inert = false;
    siteMenuBackground = [];
    if (siteMenuScroll) {
        window.scrollTo({ left: siteMenuScroll.x, top: siteMenuScroll.y, behavior: 'instant' });
        siteMenuScroll = null;
    }
    return true;
}

function closeAccountMenu() {
    const dialog = document.getElementById('header-account-dialog');
    if (!dialog?.open) return;
    dialog.close();
    document.querySelector('[data-account-open]')?.setAttribute('aria-expanded', 'false');
}
function positionAccountMenu() {
    const dialog = document.getElementById('header-account-dialog');
    const trigger = document.querySelector('[data-account-open]');
    if (!dialog || !trigger) return;
    const rect = trigger.getBoundingClientRect();
    dialog.style.setProperty('--account-right', Math.max(12, window.innerWidth - rect.right) + 'px');
    dialog.style.setProperty('--account-top', (rect.bottom + 8) + 'px');
}
function settleAvatar(img) {
    if (!img.complete) return;
    if (img.naturalWidth > 0) {
        img.dataset.loaded = '';
    } else {
        delete img.dataset.loaded;
        const fallback = img.dataset.avatarFallback;
        if (fallback) {
            delete img.dataset.avatarFallback;
            img.src = fallback;
        } else {
            img.remove();
        }
    }
}
function syncAvatars(root = document) {
    root.querySelectorAll('img[data-user-avatar]').forEach(settleAvatar);
}
function syncAccountIdentity(workspace) {
    const source = workspace.querySelector('.settings-identity');
    const avatar = source?.querySelector('.user-avatar');
    if (!avatar) return;
    const title = source.querySelector('strong')?.textContent;
    const email = source.querySelector('p')?.textContent;
    for (const target of document.querySelectorAll('.site-header .user-avatar')) {
        const copy = avatar.cloneNode(true);
        copy.classList.remove('settings-avatar');
        target.replaceWith(copy);
    }
    const person = document.querySelector('.account-popover-person');
    if (person && title) person.querySelector('strong').textContent = title;
    if (person && email) person.querySelector('span').textContent = email;
    syncAvatars();
}
function initAccountMenu() {
    let logoutTrigger = null;
    document.addEventListener('load', event => {
        if (event.target.matches?.('img[data-user-avatar]')) settleAvatar(event.target);
    }, true);
    document.addEventListener('error', event => {
        if (event.target.matches?.('img[data-user-avatar]')) settleAvatar(event.target);
    }, true);
    document.addEventListener('click', event => {
        const logout = document.getElementById('header-logout-dialog');
        const logoutOpen = event.target.closest('[data-logout-open], [data-open-logout-dialog]');
        if (logoutOpen && logout) {
            logoutTrigger = logoutOpen.matches('[data-logout-open]')
                ? document.querySelector('[data-account-open]')
                : logoutOpen;
            closeAccountMenu();
            if (!logout.open) logout.showModal();
            return;
        }
        if (logout?.open && (event.target === logout || event.target.closest('[data-logout-close]'))) {
            logout.close();
            return;
        }
        const trigger = event.target.closest('[data-account-open]');
        const dialog = document.getElementById('header-account-dialog');
        if (!dialog) return;
        if (trigger) {
            if (dialog.open) closeAccountMenu();
            else {
                closeSiteMenu({ instant: true, restoreFocus: false });
                dialog.toggleAttribute('data-scrollbar-gutter', window.innerWidth > document.documentElement.clientWidth);
                positionAccountMenu();
                dialog.showModal();
                trigger.setAttribute('aria-expanded', 'true');
            }
        } else if (dialog.open && (event.target === dialog || event.target.closest('[data-account-close], #header-account-dialog a[href]'))) {
            closeAccountMenu();
        }
    });
    document.addEventListener('close', event => {
        if (event.target.id === 'header-account-dialog') {
            document.querySelector('[data-account-open]')?.setAttribute('aria-expanded', 'false');
        }
        if (event.target.id === 'header-logout-dialog') {
            const target = logoutTrigger?.isConnected ? logoutTrigger : document.querySelector('[data-account-open]');
            logoutTrigger = null;
            target?.focus({ preventScroll: true });
        }
    }, true);
    window.addEventListener('resize', () => {
        if (document.getElementById('header-account-dialog')?.open) positionAccountMenu();
    });
    syncAvatars();
}
function initSiteMenu() {
    syncSiteMenuTrigger();
    document.addEventListener('click', (event) => {
        if (event.target.closest('[data-site-menu-open]')) {
            if (!closeSiteMenu()) openSiteMenu();
        } else if (event.target.closest('.site-header a[href]') && event.button === 0
            && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey) {
            closeSiteMenu({ instant: true });
        }
    });
    document.addEventListener('keydown', (event) => {
        const menu = document.getElementById('site-menu');
        if (!menu?.hasAttribute('data-open')) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            closeSiteMenu();
            return;
        }
        if (event.key !== 'Tab') return;
        const header = menu.closest('.site-header');
        const focusable = Array.from(header.querySelectorAll('a[href], button:not([disabled])'))
            .filter((element) => element.getClientRects().length && window.getComputedStyle(element).visibility === 'visible');
        const first = focusable[0];
        const last = focusable.at(-1);
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last?.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first?.focus();
        }
    });
    desktopNavigation.addEventListener('change', () => {
        // A queued desktop transition may arrive after the viewport has returned to mobile.
        if (desktopNavigation.matches) closeSiteMenu({ instant: true, restoreFocus: false });
    });
}

/* Page navigation: the destination shell is available before the network response. */
const pageRoutes = {
    '/': { title: 'Tạo link Hoàn Tiền', type: 'converter' },
    '/san-deal': { title: 'Săn deal hoàn tiền', type: 'deals' },
    '/ma-giam-gia': { title: 'Mã giảm giá & Voucher mua sắm', type: 'vouchers' },
    '/check-gia': { title: 'Check giá sản phẩm', type: 'check-price' },
    '/check-hoan-tien': { title: 'Check hoàn tiền mua sắm', type: 'check-cashback' },
    '/orders': { title: 'Đơn hàng', type: 'orders' },
    '/orders/detail': { title: 'Chi tiết đơn hàng', type: 'order-detail' },
    '/wallet': { title: 'Ví tiền', type: 'wallet' },
    '/wallet/withdraw': { title: 'Rút tiền về ngân hàng', type: 'wallet-withdraw' },
    '/profile': { title: 'Tài khoản', type: 'profile' },
    '/vip': { title: 'Gói thành viên VIP', type: 'vip' },
    '/moi-ban': { title: 'Mời bạn bè', type: 'referrals' },
    '/nhiem-vu': { title: 'Ưu đãi thành viên', type: 'growth' },
    '/login': { title: 'Đăng nhập', type: 'login' },
    '/register': { title: 'Tạo tài khoản', type: 'register' },
    '/forgot-password': { title: 'Quên mật khẩu?', type: 'forgot' },
    '/chinh-sach-bao-mat': { title: 'Chính sách bảo mật và dữ liệu cá nhân', type: 'legal-privacy' },
    '/dieu-khoan-su-dung': { title: 'Điều khoản sử dụng', type: 'legal-terms' },
    '/cai-dat-quyen-rieng-tu': { title: 'Trung tâm quyền riêng tư', type: 'privacy-center' },
    '/chinh-sach-hoan-tien': { title: 'Điều kiện nhận hoàn tiền mua sắm', type: 'cashback-policy' },
    '/gioi-thieu': { title: 'Giới thiệu nền tảng Mua Sắm Hoàn Tiền', type: 'about' },
    '/lien-he': { title: 'Liên hệ hỗ trợ', type: 'contact' },
    '/huong-dan': { title: 'Hướng dẫn hoàn tiền mua sắm', type: 'guides' },
    '/lich-su-gia-san-pham': { title: 'Lịch sử giá sản phẩm', type: 'price-index' },
};
let pageLifecycle = new AbortController();
let pageRequest = null;
let renderedPath = location.pathname;
let renderedSearch = location.search;

function authDocument(path) {
    return ['/login','/register','/forgot-password'].includes(path);
}

function pageRoute(path) {
    if (Object.hasOwn(pageRoutes, path)) return pageRoutes[path];
    if (/^\/phap-ly\/(privacy|terms)\/[^/]+$/.test(path)) return pageRoutes[path.startsWith('/phap-ly/privacy/') ? '/chinh-sach-bao-mat' : '/dieu-khoan-su-dung'];
    if (/^\/huong-dan\/danh-muc\/[a-z0-9-]+$/.test(path)) return { title: 'Chủ đề hướng dẫn', type: 'guide-category' };
    if (/^\/huong-dan\/[a-z0-9-]+$/.test(path)) return { title: 'Hướng dẫn mua sắm', type: 'guide-article' };
    if (/^\/lich-su-gia-san-pham\/[a-z0-9-]+-[0-9]{5,20}$/.test(path)) return { title: 'Lịch sử giá sản phẩm', type: 'price-detail' };
    if (/^\/ma-giam-gia\/[a-z0-9-]+$/.test(path)) return { title: 'Voucher mua sắm', type: 'voucher-category' };
    if (/^\/quyen-rieng-tu\/yeu-cau\/[0-9a-f-]{36}$/i.test(path)) return { title: 'Theo dõi yêu cầu dữ liệu cá nhân', type: 'privacy-request' };
    if (/^\/wallet\/withdrawals\/[0-9]+$/.test(path)) return { title: 'Chi tiết yêu cầu rút tiền', type: 'wallet-withdrawal-detail' };
    if (/^\/wallet\/transactions\/[0-9]+$/.test(path)) return { title: 'Chi tiết giao dịch', type: 'wallet-transaction-detail' };
    return null;
}

function supportedPage(url) {
    return url.origin === location.origin && Boolean(pageRoute(url.pathname)) && !url.searchParams.has('partial');
}

function updatePageNavigation(url) {
    for (const link of document.querySelectorAll('.desktop-nav a, #site-menu a[href]:not(.site-menu-balance)')) {
        const destination = new URL(link.href);
        const path = destination.pathname;
        const prefixPaths = ['/ma-giam-gia', '/huong-dan', '/lich-su-gia-san-pham', '/orders', '/wallet'];
        const active = destination.origin === url.origin && (
            path === url.pathname
            || (prefixPaths.includes(path) && url.pathname.startsWith(path + '/'))
            || (link.closest('.desktop-nav') && path === '/login' && url.pathname === '/register')
        );
        if (active) link.setAttribute('aria-current', 'page');
        else link.removeAttribute('aria-current');
    }
}

function promoteShellHeading(root) {
    const placeholder = root.querySelector('[data-shell-h1]');
    if (!placeholder) return root.querySelector('h1');
    const heading = document.createElement('h1');
    for (const attr of placeholder.attributes) {
        if (attr.name !== 'data-shell-h1') heading.setAttribute(attr.name, attr.value);
    }
    heading.append(...placeholder.childNodes);
    placeholder.replaceWith(heading);
    return heading;
}

let pageRevealAnimation = null;

function revealPageContent(main) {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches || !main.animate) {
        pageRevealAnimation?.cancel();
        return;
    }
    pageRevealAnimation?.cancel();
    pageRevealAnimation = main.animate([{ opacity: 0 }, { opacity: 1 }], {
        duration: SKELETON_FADE_MS,
        easing: 'cubic-bezier(0.22, 1, 0.36, 1)',
    });
}

function comparableHeader(header) {
    const copy = header.cloneNode(true);
    // A live document and DOMParser parse noscript differently.
    copy.querySelector('noscript')?.remove();
    copy.querySelector('[data-site-menu-open]')?.removeAttribute('hidden');
    copy.querySelector('#site-menu')?.removeAttribute('data-instant');
    const account = copy.querySelector('[data-account-open]');
    if (account) account.setAttribute('aria-expanded', 'false');
    const dialog = copy.querySelector('#header-account-dialog');
    if (dialog) for (const attr of ['open', 'style', 'data-scrollbar-gutter']) dialog.removeAttribute(attr);
    for (const image of copy.querySelectorAll('[data-user-avatar]')) image.removeAttribute('data-loaded');
    for (const link of copy.querySelectorAll('.desktop-nav a, #site-menu a')) link.removeAttribute('aria-current');
    return copy;
}

function showPageSkeleton(main, target, label = '') {
    pageRevealAnimation?.cancel();
    const { type } = pageRoute(target.pathname);
    const template = document.getElementById('page-navigation-template');
    const source = template.content.querySelector('[data-page-skeleton]');
    const shell = source.cloneNode(false);
    shell.dataset.pageSkeleton = type;
    const status = source.querySelector('[role="status"]');
    const variant = Array.from(source.querySelectorAll('[data-page-variant]')).find(node => node.dataset.pageVariant === (type === 'voucher-category' ? 'vouchers' : type));
    if (status) shell.append(status.cloneNode(true));
    if (variant) {
        const placeholder = variant.cloneNode(true);
        placeholder.querySelectorAll('a[href], button, input, select, textarea, summary, [tabindex]').forEach((el) => {
            el.setAttribute('tabindex', '-1');
        });
        shell.append(placeholder);
    }
    const shellHeading = promoteShellHeading(shell);
    if (['guide-article', 'price-detail', 'guide-category'].includes(type) && label && shellHeading) {
        shellHeading.textContent = type === 'price-detail' ? 'Lịch sử giá ' + label : label;
    }
    const voucherTopicRow = shell.querySelector('[data-shell-voucher-topic-row]');
    if (voucherTopicRow && ['vouchers', 'voucher-category'].includes(type)) voucherTopicRow.hidden = false;
    if (type === 'voucher-category') {
        const slug = target.pathname.split('/').at(-1);
        const topic = Array.from(template.content.querySelectorAll('[data-shell-voucher-topic]')).find(node => node.dataset.shellVoucherTopic === slug);
        if (topic) {
            shell.querySelector('[data-shell-voucher-title]').textContent = topic.dataset.title;
            shell.querySelector('[data-shell-voucher-guide]').textContent = topic.dataset.guide;
            const crumbParent = shell.querySelector('[data-shell-voucher-crumb-parent]');
            const crumbSep = shell.querySelector('[data-shell-voucher-crumb-sep]');
            const crumb = shell.querySelector('[data-shell-voucher-crumb]');
            if (crumbParent) crumbParent.removeAttribute('aria-current');
            if (crumbSep) crumbSep.hidden = false;
            if (crumb) {
                crumb.hidden = false;
                crumb.textContent = topic.dataset.title;
                crumb.setAttribute('aria-current', 'page');
            }
            if (!target.searchParams.has('category')) shell.querySelector('[data-shell-category="' + topic.dataset.category + '"]')?.setAttribute('data-shell-default-category', '');
        }
    }
    if (type === 'deals') {
        const tab = target.searchParams.get('tab') || 'products';
        const kind = tab === 'shops' && Number(target.searchParams.get('shop_id')) > 0 ? 'products' : tab;
        for (const panel of shell.querySelectorAll('[data-shell-deals-kind]')) {
            panel.hidden = panel.dataset.shellDealsKind !== kind;
            if (!panel.hidden) expandDealSkeleton(panel);
        }
        for (const link of shell.querySelectorAll('[data-shell-deal-tab]')) link.dataset.active = String(link.dataset.shellDealTab === tab);
        const search = shell.querySelector('[data-shell-deals-query]');
        if (search) search.value = target.searchParams.get('q') || '';
        for (const select of shell.querySelectorAll('[data-shell-deals-sort]')) select.value = target.searchParams.get('sort') || '1';
    }
    const query = target.searchParams;
    for (const [selector, key, fallback, datasetKey] of [
        ['[data-shell-category]', 'category', 'all', 'shellCategory'],
        ['[data-shell-order-status]', 'status', 'all', 'shellOrderStatus'],
        ['[data-shell-wallet-tab]', 'tab', 'ledger', 'shellWalletTab'],
    ]) {
        for (const link of shell.querySelectorAll(selector)) {
            const active = link.dataset[datasetKey] === (query.get(key) || (key === 'category' ? shell.querySelector('[data-shell-default-category]')?.dataset.shellCategory : null) || fallback);
            link.dataset.active = String(active);
            if (active) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        }
    }
    for (const list of shell.querySelectorAll('[data-shell-wallet-list]')) list.hidden = list.dataset.shellWalletList !== (query.get('tab') === 'withdrawals' ? 'withdrawals' : 'ledger');
    const search = shell.querySelector('[data-shell-query]');
    if (search) search.value = query.get('q') || '';
    const filter = shell.querySelector('[data-shell-type]');
    if (filter) filter.value = query.get('type') || 'all';
    const voucherStatus = shell.querySelector('[data-shell-voucher-status]');
    if (voucherStatus) voucherStatus.value = query.get('status') || 'all';
    if (type === 'orders') {
        const form = shell.querySelector('.order-filters');
        if (form) {
            for (const key of ['q','status','range','sort','from','to']) {
                const field = form.elements.namedItem(key);
                if (field) field.value = query.get(key) || ({status:'all',range:'all',sort:'new'}[key] || '');
            }
            form.querySelector('.order-date-fields').hidden = form.elements.range.value !== 'custom';
        }
    }
    if (type === 'profile') configureProfileSkeleton(shell,target);
    if (type === 'wallet') {
        for (const form of shell.querySelectorAll('.wallet-filter-form')) {
            for (const key of ['q','type','bucket','status','range','from','to']) {
                const field = form.elements.namedItem(key);
                if (field) field.value = query.get(key) || (['q','from','to'].includes(key) ? '' : 'all');
            }
            form.querySelector('.order-date-fields').hidden = form.elements.range.value !== 'custom';
        }
    }
    if (type === 'converter') {
        const paste = shell.querySelector('[data-shell-converter-paste]');
        if (paste) paste.hidden = !navigator.clipboard?.readText;
    }
    main.replaceChildren(shell);
    revealPageContent(main);
    if (type === 'converter') initCashbackGuide();
    main.setAttribute('aria-busy', 'true');
    main.focus({ preventScroll: true });
}

function disposePage() {
    pageLifecycle.abort();
    pageLifecycle = new AbortController();
    for (const controller of ajaxControllers.values()) controller.abort();
    ajaxControllers.clear();
    document.body.style.overflow = '';
}

const voucherSnapshots = new Map();
let voucherWorkspace = null;

function voucherNeedsRefresh(card) {
    if (!card) return true;
    const now = Date.now() / 1000;
    const boundary = Number(card.dataset.voucherRefreshAt || 0);
    const retention = Number(card.dataset.voucherRetainUntil || 0);
    return (boundary > 0 && now >= boundary) || (retention > 0 && now >= retention);
}

function initVoucherWorkspace() {
    const root = document.querySelector('[data-voucher-root]');
    if (!root) { voucherWorkspace = null; return; }
    root.setAttribute('data-voucher-enhanced', '');
    const board = root.querySelector('[data-voucher-board]');
    const termsDialog = root.querySelector('[data-voucher-terms-dialog]');
    const termsContent = termsDialog.querySelector('[data-voucher-terms-content]');
    const termsActions = termsDialog.querySelector('[data-voucher-terms-actions]');
    let activeTermsTrigger = null;
    if (typeof termsDialog.showModal === 'function') root.setAttribute('data-voucher-terms-enhanced', '');
    termsDialog.addEventListener('click', event => {
        if (event.target === termsDialog) termsDialog.close();
    });
    termsDialog.addEventListener('close', () => {
        if (activeTermsTrigger?.isConnected) activeTermsTrigger.focus({ preventScroll: true });
        activeTermsTrigger = null;
    });
    let viewUrl = location.href;
    let committedHtml = board.innerHTML;
    let request = null;
    let generation = 0;
    let refreshTimer;
    const results = () => board.querySelector('[data-voucher-results]');
    const loadingTemplate = () => root.querySelector('template[data-voucher-loading]')?.content.querySelector('[data-voucher-skeleton]')?.cloneNode(true);
    const remember = () => {
        if (!board.isConnected || results()?.getAttribute('aria-busy') === 'true' || board.querySelector('[data-voucher-skeleton], .voucher-error') || !viewUrl) return;
        const copy = board.cloneNode(true);
        for (const btn of copy.querySelectorAll('[data-copy-label]')) btn.textContent = 'Sao chép';
        voucherSnapshots.delete(viewUrl);
        voucherSnapshots.set(viewUrl, { html: copy.innerHTML, scroll: window.scrollY, at: Date.now(), title: document.title, seo: [...document.head.querySelectorAll('[data-seo]')].map(n => n.outerHTML).join('') });
        while (voucherSnapshots.size > 6) voucherSnapshots.delete(voucherSnapshots.keys().next().value);
    };
    function updateSeo(next) {
        for (const node of document.head.querySelectorAll('[data-seo]')) node.remove();
        for (const node of next.querySelectorAll('[data-seo]')) document.head.append(document.importNode(node, true));
    }
    function restore(url) {
        const snapshot = voucherSnapshots.get(url.href);
        if (!snapshot || Date.now() - snapshot.at > 30000) return false;
        const template = document.createElement('template');
        template.innerHTML = snapshot.html;
        if ([...template.content.querySelectorAll('[data-voucher-id]')].some(voucherNeedsRefresh)) return false;
        board.innerHTML = snapshot.html;
        committedHtml = snapshot.html;
        viewUrl = url.href;
        document.title = snapshot.title;
        const metadata = new DOMParser().parseFromString('<head>' + snapshot.seo + '</head>', 'text/html');
        updateSeo(metadata.head);
        activeTab();
        scheduleRefresh();
        window.scrollTo({ top: snapshot.scroll, behavior: 'instant' });
        return true;
    }
    function activeTab() {
        const selected = board.querySelector('.voucher-category-nav [aria-current="page"]');
        if (!selected) return;
        const nav = selected.parentElement;
        const start = selected.getBoundingClientRect().left - nav.getBoundingClientRect().left + nav.scrollLeft;
        if (start < nav.scrollLeft || start + selected.offsetWidth > nav.scrollLeft + nav.clientWidth) nav.scrollLeft = Math.max(0, start - 12);
    }
    function scheduleRefresh() {
        clearTimeout(refreshTimer);
        const cards = [...board.querySelectorAll('[data-voucher-id]')];
        const now = Date.now() / 1000;
        for (const card of cards) {
            if (!voucherNeedsRefresh(card)) continue;
            const retention = Number(card.dataset.voucherRetainUntil || 0);
            if (retention > 0 && now >= retention) { card.hidden = true; continue; }
            const expiry = Number(card.dataset.voucherExpiresAt || 0);
            if (expiry > 0 && now >= expiry) {
                card.dataset.status = 'expired';
                const expiredLabel = card.dataset.voucherExpiredLabel || 'Hết hạn';
                const label = card.querySelector('.voucher-state');
                if (label) label.textContent = expiredLabel;
                const button = card.querySelector('[data-voucher-copy]');
                if (button) {
                    const badge = document.createElement('span');
                    badge.className = 'voucher-disabled';
                    badge.textContent = expiredLabel;
                    button.replaceWith(badge);
                }
            } else if (card.dataset.status !== 'expired') {
                card.dataset.status = 'unknown';
                const label = card.querySelector('.voucher-state');
                if (label) label.textContent = 'Cần cập nhật';
                const button = card.querySelector('[data-voucher-copy]');
                if (button) button.disabled = true;
            }
        }
        const modalCopy = termsActions.querySelector('[data-voucher-copy]');
        if (termsDialog.open && modalCopy && voucherNeedsRefresh(termsDialog.voucherCard)) modalCopy.disabled = true;
        const future = cards.flatMap(card => [Number(card.dataset.voucherRefreshAt || 0), Number(card.dataset.voucherExpiresAt || 0), Number(card.dataset.voucherRetainUntil || 0)]).filter(v => v > now);
        if (future.length) refreshTimer = setTimeout(scheduleRefresh, Math.max(50, (Math.min(...future) - now) * 1000 + 50));
        if (cards.some(voucherNeedsRefresh) && !board.querySelector('[data-voucher-refresh]')) {
            const notice = document.createElement('div');
            notice.className = 'voucher-error';
            notice.dataset.voucherRefresh = '';
            const button = document.createElement('button');
            button.className = 'btn btn-secondary btn-sm';
            button.textContent = 'Cập nhật danh sách';
            button.addEventListener('click', () => load(new URL(viewUrl), { replace: true }));
            notice.append('Thông tin một số voucher đã thay đổi. ', button);
            results()?.prepend(notice);
        }
    }
    function cancel() {
        generation++;
        request?.abort();
        request = null;
        board.querySelectorAll('[data-voucher-more-loading]').forEach(node => node.remove());
        const more = board.querySelector('[data-voucher-more][aria-disabled="true"]');
        if (more) { more.removeAttribute('aria-disabled'); more.textContent = 'Xem thêm voucher'; }
    }
    async function load(url, { more = false, pop = false, replace = false } = {}) {
        if (more && request) return;
        if (!more) {
            if (termsDialog.open) termsDialog.close();
            const wasPending = Boolean(request);
            cancel();
            if (wasPending) { board.innerHTML = committedHtml; }
            remember();
            if (pop && restore(url)) return;
        }
        const token = ++generation;
        const controller = new AbortController();
        request = controller;
        const oldResults = results();
        oldResults.querySelectorAll('.voucher-error:not([data-voucher-refresh])').forEach(node => node.remove());
        const backup = oldResults.innerHTML;
        oldResults.setAttribute('aria-busy', 'true');
        const skeleton = loadingTemplate();
        let skeletonShownAt = null;
        if (more) {
            const grid = oldResults.querySelector('.voucher-grid');
            if (skeleton && grid) for (const item of [...skeleton.children]) { item.dataset.voucherMoreLoading = ''; grid.append(item); }
            const link = oldResults.querySelector('[data-voucher-more]');
            if (link) { link.setAttribute('aria-disabled', 'true'); link.textContent = 'Đang tải thêm…'; }
        } else {
            for (const tab of board.querySelectorAll('[data-voucher-category]')) {
                if (tab.dataset.voucherCategory === (url.searchParams.get('category') || 'all')) tab.setAttribute('aria-current', 'page');
                else tab.removeAttribute('aria-current');
            }
            const form = board.querySelector('form.voucher-search');
            for (const key of ['q', 'type', 'status', 'category']) {
                const field = form?.elements.namedItem(key);
                if (field) field.value = url.searchParams.get(key) || (key === 'q' ? '' : 'all');
            }
            activeTab();
            const meta = oldResults.querySelector('.voucher-result-meta');
            if (meta && skeleton) { oldResults.replaceChildren(meta.cloneNode(true), skeleton); oldResults.querySelector('.voucher-result-meta').innerHTML = '<span><span class="shimmer-soft page-skel-count"></span> ưu đãi phù hợp</span><span>Thông tin cập nhật</span>'; }
            else if (skeleton) oldResults.replaceChildren(skeleton);
            skeletonShownAt = performance.now();
        }
        try {
            const response = await fetch(url, { signal: controller.signal, headers: { Accept: 'text/html' }, credentials: 'same-origin', cache: 'no-store' });
            if (!response.ok || response.redirected) throw new Error('voucher');
            const next = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (generation !== token || !board.isConnected) return;
            const incoming = next.querySelector('[data-voucher-results]');
            if (!incoming) throw new Error('voucher');
            await waitMinSkeleton(skeletonShownAt, controller.signal);
            if (generation !== token || controller.signal.aborted || !board.isConnected) return;
            if (more) {
                board.querySelectorAll('[data-voucher-more-loading]').forEach(node => node.remove());
                const grid = oldResults.querySelector('.voucher-grid');
                const keys = new Set([...grid.querySelectorAll('[data-voucher-id]')].map(n => n.dataset.voucherId));
                for (const item of incoming.querySelectorAll('[data-voucher-id]')) {
                    if (keys.has(item.dataset.voucherId)) continue;
                    keys.add(item.dataset.voucherId);
                    grid.append(document.importNode(item, true));
                }
                const pager = oldResults.querySelector('.voucher-pagination');
                const nextPager = incoming.querySelector('.voucher-pagination');
                if (nextPager) pager.replaceWith(document.importNode(nextPager, true));
                else pager.remove();
            } else {
                oldResults.replaceWith(document.importNode(incoming, true));
                for (const selector of ['.voucher-category-nav', '.voucher-toolbar']) {
                    const fresh = next.querySelector(selector);
                    if (fresh) board.querySelector(selector)?.replaceWith(document.importNode(fresh, true));
                }
                if (!pop && !replace && url.href !== location.href) {
                    pauseAnalytics();
                    history.replaceState({ ...history.state, pageScroll: window.scrollY }, '', location.href);
                    history.pushState({ pageScroll: window.scrollY }, '', url);
                }
                viewUrl = url.href;
                document.title = next.title;
                updateSeo(next.head);
                syncAnalytics();
                activeTab();
            }
        } catch {
            if (generation !== token || controller.signal.aborted) return;
            if (!more) board.innerHTML = committedHtml;
            else oldResults.innerHTML = backup;
            const error = document.createElement('div');
            error.className = 'voucher-error';
            error.setAttribute('role', 'alert');
            const retry = document.createElement('button');
            retry.className = 'btn btn-secondary btn-sm';
            retry.textContent = 'Thử lại';
            retry.addEventListener('click', () => { error.remove(); load(url, { more, pop, replace }); });
            error.append('Chưa tải được voucher. ', retry);
            results()?.prepend(error);
        } finally {
            if (generation === token) {
                request = null;
                results()?.removeAttribute('aria-busy');
                if (!board.querySelector('.voucher-error, [data-voucher-skeleton]')) committedHtml = board.innerHTML;
                scheduleRefresh();
                remember();
            }
        }
    }
    function submit(form) {
        const url = new URL(form.action);
        const query = new URLSearchParams(new FormData(form));
        for (const [key, value] of [...query]) if (!value || value === 'all' && key !== 'q') query.delete(key);
        url.search = query.toString();
        if (url.pathname === location.pathname) load(url);
        else navigatePage(url);
    }
    root.addEventListener('submit', event => {
        if (!event.target.matches('form.voucher-search')) return;
        event.preventDefault();
        submit(event.target);
    });
    root.addEventListener('change', event => {
        if (event.target.matches('.voucher-search select')) submit(event.target.form);
    });
    root.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const termsTrigger = event.target.closest('[data-voucher-terms-open]');
        if (termsTrigger) {
            activeTermsTrigger = termsTrigger;
            const card = termsTrigger.closest('[data-voucher-id]');
            const content = card.querySelector('[data-voucher-terms] .voucher-terms-body');
            const copy = card.querySelector('[data-voucher-copy]')?.cloneNode(true);
            termsDialog.voucherCard = card;
            termsContent.replaceChildren(content.cloneNode(true));
            termsActions.replaceChildren();
            if (copy) {
                copy.className = 'btn btn-primary';
                const label = copy.querySelector('[data-copy-label]');
                label.textContent = 'Sao chép mã';
                label.setAttribute('aria-live', 'polite');
                delete label.dataset.originalLabel;
                termsActions.append(copy);
            } else {
                const outbound = card.querySelector('.voucher-ticket-action a[href]');
                if (outbound) {
                    const link = outbound.cloneNode(true);
                    link.className = 'btn btn-primary';
                    termsActions.append(link);
                }
            }
            termsDialog.toggleAttribute('data-scrollbar-gutter', window.innerWidth > document.documentElement.clientWidth);
            termsDialog.showModal();
            termsContent.scrollTop = 0;
            return;
        }
        const link = event.target.closest('[data-voucher-nav], [data-voucher-more]');
        if (!link) return;
        const url = new URL(link.href);
        if (url.origin !== location.origin || url.pathname !== location.pathname) return;
        event.preventDefault();
        load(url, { more: link.hasAttribute('data-voucher-more') });
    });
    voucherWorkspace = { remember, pop: url => load(url, { pop: true }), restore };
    pageLifecycle.signal.addEventListener('abort', () => { cancel(); clearTimeout(refreshTimer); voucherWorkspace = null; }, { once:true });
    activeTab();
    scheduleRefresh();
}

const orderScrolls = new Map();
let orderViewUrl = '';
function rememberOrderScroll() {
    if (!document.querySelector('[data-order-root]') || !orderViewUrl) return;
    orderScrolls.delete(orderViewUrl);
    orderScrolls.set(orderViewUrl, window.scrollY);
    while (orderScrolls.size > 12) orderScrolls.delete(orderScrolls.keys().next().value);
}
function revealOrderTab(container) {
    const tab = container.querySelector('[data-order-tab][aria-current="page"]');
    if (!tab) return;
    const nav = tab.parentElement;
    const start = tab.getBoundingClientRect().left - nav.getBoundingClientRect().left + nav.scrollLeft;
    if (start < nav.scrollLeft || start + tab.offsetWidth > nav.scrollLeft + nav.clientWidth) nav.scrollLeft = Math.max(0, start - 12);
}

function initOrderWorkspace() {
    const root = document.querySelector('[data-order-root]');
    if (!root) { orderViewUrl = ''; return; }
    orderViewUrl = location.href;
    const container = root.querySelector('[data-ajax-container="orders"]');
    const dialog = root.querySelector('[data-order-dialog]');
    const support = root.querySelector('[data-order-support-dialog]');
    const body = root.querySelector('[data-order-detail-body]');
    let request = null;
    let trigger = null;
    let supportTrigger = null;
    let autoRefreshTimer = null;
    let autoRefreshController = null;
    const autoRefreshMs = Math.max(60_000, Number(root.dataset.orderAutoRefresh) || 90_000);
    function cancelDetail() {
        request?.abort();
        request = null;
    }
    function cancelAutoRefresh() {
        clearTimeout(autoRefreshTimer);
        autoRefreshTimer = null;
        autoRefreshController?.abort();
        autoRefreshController = null;
    }
    function isOrderFilterFocused() {
        const active = document.activeElement;
        if (!active || !root.contains(active)) return false;
        if (root.querySelector('[data-order-filter-form]')?.contains(active)) return true;
        return active.matches('input, select, textarea');
    }
    function canAutoRefreshOrders() {
        if (!root.isConnected || pageLifecycle.signal.aborted || document.hidden) return false;
        if (document.querySelector('dialog[open]')) return false;
        if (ajaxControllers.has('orders') || request || pageRequest) return false;
        if (root.querySelector('[data-ajax-feedback]')) return false;
        if (isOrderFilterFocused()) return false;
        return Boolean(container?.querySelector('[data-ajax-content]'));
    }
    function scheduleAutoRefresh() {
        clearTimeout(autoRefreshTimer);
        autoRefreshTimer = null;
        if (!root.isConnected || pageLifecycle.signal.aborted || document.hidden) return;
        autoRefreshTimer = setTimeout(() => {
            autoRefreshTimer = null;
            void runSilentOrderRefresh();
        }, autoRefreshMs);
    }
    async function runSilentOrderRefresh() {
        if (!canAutoRefreshOrders()) {
            scheduleAutoRefresh();
            return;
        }
        const content = container.querySelector('[data-ajax-content]');
        const baseUrl = orderViewUrl || location.href;
        let fetchUrl;
        try {
            fetchUrl = new URL(baseUrl, window.location.origin);
            if (fetchUrl.origin !== window.location.origin) {
                scheduleAutoRefresh();
                return;
            }
            fetchUrl.searchParams.set('partial', '1');
        } catch {
            scheduleAutoRefresh();
            return;
        }
        autoRefreshController?.abort();
        const controller = new AbortController();
        autoRefreshController = controller;
        try {
            const response = await fetch(fetchUrl, {
                signal: controller.signal,
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' },
            });
            if (handleExpiredSession(response) || !response.ok) return;
            const markup = await response.text();
            if (autoRefreshController !== controller || controller.signal.aborted) return;
            if (!canAutoRefreshOrders() || (orderViewUrl || location.href) !== baseUrl) return;
            const template = document.createElement('template');
            template.innerHTML = markup;
            if (!template.content.querySelector('.order-history-content')) return;
            const awaitingWasOpen = content.querySelector('[data-order-awaiting]')?.open;
            content.innerHTML = markup;
            const nextAwaiting = content.querySelector('[data-order-awaiting]');
            if (nextAwaiting && typeof awaitingWasOpen === 'boolean') nextAwaiting.open = awaitingWasOpen;
            revealOrderTab(container);
        } catch {
            // Silent background refresh ignores transient errors until next tick.
        } finally {
            if (autoRefreshController === controller) autoRefreshController = null;
            scheduleAutoRefresh();
        }
    }
    dialog.addEventListener('click', event => {
        if (event.target === dialog) dialog.close();
    });
    support.addEventListener('click', event => {
        if (event.target === support) support.close();
    });
    dialog.addEventListener('close', () => {
        cancelDetail();
        body.replaceChildren();
        if (trigger?.isConnected) trigger.focus({ preventScroll: true });
        trigger = null;
    });
    support.addEventListener('close', () => {
        if (supportTrigger?.isConnected) supportTrigger.focus({ preventScroll: true });
        supportTrigger = null;
    });
    function closePanels() {
        cancelDetail();
        if (dialog.open) dialog.close();
        if (support.open) support.close();
    }
    root.addEventListener('orders:changing', () => {
        cancelAutoRefresh();
        closePanels();
        scheduleAutoRefresh();
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) cancelAutoRefresh();
        else scheduleAutoRefresh();
    }, { signal: pageLifecycle.signal });
    pageLifecycle.signal.addEventListener('abort', () => {
        cancelAutoRefresh();
        closePanels();
    }, { once: true });
    function submit(form) {
        const url = new URL(form.action);
        for (const [key, value] of new FormData(form)) {
            const text = String(value).trim();
            if (text && !((key === 'status' || key === 'range') && text === 'all') && !(key === 'sort' && text === 'new')) url.searchParams.set(key, text);
        }
        loadAjaxContainer('orders', url.href, { syncUrl: true });
    }
    root.addEventListener('submit', event => {
        if (!event.target.matches('[data-order-filter-form]')) return;
        event.preventDefault();
        submit(event.target);
    });
    root.addEventListener('change', event => {
        const select = event.target;
        if (!select.matches('[data-order-filter-form] select')) return;
        if (select.name === 'range') {
            const fields = select.form.querySelector('.order-date-fields');
            fields.hidden = select.value !== 'custom';
            fields.querySelectorAll('input').forEach(input => input.disabled = fields.hidden);
            if (!fields.hidden) return;
        }
        submit(select.form);
    });
    async function openDetail(link) {
        cancelDetail();
        trigger = link;
        if (!dialog.open) dialog.showModal();
        dialog.scrollTop = 0;
        body.replaceChildren();
        body.setAttribute('aria-busy', 'true');
        const loading = document.createElement('p');
        loading.className = 'sr-only';
        loading.setAttribute('role', 'status');
        loading.textContent = 'Đang tải chi tiết đơn hàng…';
        const controller = new AbortController();
        request = controller;
        const skeleton = cloneVariantDetail('order-detail', '.order-detail-content');
        if (skeleton) {
            const orderId = link.closest('[data-order-id]')?.dataset.orderId || '';
            if (orderId) {
                const idBox = skeleton.querySelector('.order-detail-id > div');
                if (idBox) {
                    const code = document.createElement('strong');
                    code.textContent = '#' + orderId;
                    idBox.querySelector('.shimmer')?.replaceWith(code);
                }
            }
            body.replaceChildren(loading, skeleton);
        } else {
            loading.className = 'field-hint';
            body.replaceChildren(loading);
        }
        const skeletonShownAt = performance.now();
        try {
            const response = await fetch(link.href, { signal:controller.signal, cache:'no-store', credentials:'same-origin', headers:{'X-Requested-With':'XMLHttpRequest', Accept:'text/html'} });
            if (handleExpiredSession(response)) return;
            if (!response.ok) throw new Error('detail');
            const template = document.createElement('template');
            template.innerHTML = await response.text();
            const detail = template.content.querySelector('.order-detail-content');
            if (!detail) throw new Error('detail');
            await waitMinSkeleton(skeletonShownAt, controller.signal);
            if (request === controller && !controller.signal.aborted && dialog.open) {
                body.replaceChildren(detail);
                reveal(detail);
            }
        } catch {
            if (request !== controller || controller.signal.aborted) return;
            loading.className = 'field-hint';
            loading.textContent = 'Chưa tải được chi tiết đơn hàng.';
            const retry = document.createElement('button');
            retry.className = 'btn btn-secondary';
            retry.textContent = 'Thử lại';
            retry.addEventListener('click', () => openDetail(link));
            body.replaceChildren(loading, retry);
        } finally {
            if (request === controller) {
                request = null;
                body.removeAttribute('aria-busy');
            }
        }
    }
    root.addEventListener('click', event => {
        if (event.target.closest('[data-order-close]')) {
            event.target.closest('dialog')?.close();
            return;
        }
        const supportBtn = event.target.closest('[data-order-support]');
        if (supportBtn) {
            autoRefreshController?.abort();
            autoRefreshController = null;
            supportTrigger = supportBtn;
            if (!support.open) support.showModal();
            return;
        }
        if (event.target.closest('[data-order-refresh]')) { loadAjaxContainer('orders', location.href, { syncUrl:false }); return; }
        const link = event.target.closest('[data-order-detail]');
        if (link && event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey) {
            event.preventDefault();
            autoRefreshController?.abort();
            autoRefreshController = null;
            openDetail(link);
        }
    });
    revealOrderTab(container);
    scheduleAutoRefresh();
}


let profileWorkspace = null;
function configureProfileSkeleton(shell, target) {
    const section = target.searchParams.get('section') || 'overview';
    const active = ['personal','security','bank','connections'].includes(section) ? section : 'overview';
    const workspace = shell.querySelector('.settings-loading');
    if (!workspace) return;
    workspace.dataset.profileSection = active;
    const selected = active === 'overview' ? 'personal' : active;
    for (const link of workspace.querySelectorAll('[data-shell-profile-nav]')) {
        if (link.dataset.shellProfileNav === selected) link.setAttribute('aria-current','page');
        else link.removeAttribute('aria-current');
    }
    for (const content of workspace.querySelectorAll('[data-shell-profile-content]')) content.hidden = content.dataset.shellProfileContent !== selected;
}
function initProfileWorkspace() {
    const root = document.querySelector('[data-profile-root]');
    profileWorkspace = null;
    if (!root) return;
    const region = root.querySelector('[data-profile-region]');
    const notice = root.querySelector('[data-profile-notice]');
    const template = root.querySelector('[data-profile-loading]');
    let current = location.href;
    let request = null;
    let bankRequest = null;
    let pickerController = null;
    let saving = false;
    let snapshots = new WeakMap();
    let unlinkTrigger = null;
    let otpCooldownTimer = null;
    let bankGooglePending = false;
    const signal = pageLifecycle.signal;
    function showNotice(message, error = false, { reload = false } = {}) {
        if (message && reload) showErrorWithReload(notice, message);
        else notice.textContent = message || '';
        notice.hidden = !message;
        notice.dataset.tone = error ? 'error' : 'success';
        if (message) {
            const rect = notice.getBoundingClientRect();
            if (rect.top < 72 || rect.bottom > window.innerHeight) {
                notice.scrollIntoView({ behavior: reducedMotion.matches ? 'instant' : 'smooth', block: 'nearest' });
            }
        }
    }
    function startOtpCooldown(button, seconds = 60) {
        if (!button) return;
        clearTimeout(otpCooldownTimer);
        const baseLabel = button.dataset.otpBaseLabel || button.textContent.trim();
        button.dataset.otpBaseLabel = baseLabel;
        const until = Date.now() + seconds * 1000;
        const tick = () => {
            if (!button.isConnected) return;
            const left = Math.max(0, Math.ceil((until - Date.now()) / 1000));
            if (left <= 0) {
                button.disabled = false;
                button.textContent = baseLabel;
                return;
            }
            button.disabled = true;
            button.textContent = `Gửi lại sau ${left}s`;
            otpCooldownTimer = setTimeout(tick, 1000);
        };
        tick();
    }
    function serialize(form) {
        return JSON.stringify([...new FormData(form)].filter(([name]) => name !== '_token'));
    }
    function syncForm(form) {
        const dirty = serialize(form) !== snapshots.get(form);
        const missingBank = [...form.querySelectorAll('[data-bank-value]')].some(input => !input.value.trim());
        for (const btn of form.querySelectorAll('button[type="submit"],button[type="reset"]')) {
            btn.disabled = !dirty || (btn.type === 'submit' && (missingBank || !form.checkValidity()));
        }
        return dirty;
    }
    function initForms() {
        for (const form of region.querySelectorAll('[data-profile-dirty]')) {
            if (!snapshots.has(form)) snapshots.set(form,serialize(form));
            syncForm(form);
        }
    }
    function dirty() { return [...region.querySelectorAll('[data-profile-dirty]')].some(form=>serialize(form)!==snapshots.get(form)); }
    function allowLeave() { return !saving && (!dirty() || window.confirm('Bạn có thay đổi chưa lưu. Rời khỏi mục cài đặt này?')); }
    function resetBank() { bankRequest?.abort(); bankRequest=null; pickerController?.abort(); pickerController=null; clearTimeout(otpCooldownTimer); otpCooldownTimer=null; bankGooglePending=false; }
    async function navigate(target, {push=true,force=false,focus=true}={}) {
        if (!force && !allowLeave()) return false;
        resetBank();
        request?.abort();
        for (const stale of region.querySelectorAll('[data-profile-pending]')) stale.remove();
        const controller = new AbortController();
        request=controller;
        const previous=region.firstElementChild;
        const skeleton=template.content.cloneNode(true);
        const wrap=document.createElement('div');
        wrap.dataset.profilePending='';
        wrap.append(skeleton);configureProfileSkeleton(wrap,target);
        if(previous) previous.hidden=true;
        region.append(wrap);
        region.setAttribute('aria-busy','true');
        const skeletonShownAt=performance.now();
        const url=new URL(target);url.searchParams.set('partial','1');
        try {
            const response=await fetch(url,{cache:'no-store',signal:controller.signal,headers:{'X-Requested-With':'XMLHttpRequest',Accept:'text/html'}});
            if(handleExpiredSession(response))return false;
            if(!response.ok)throw new Error('Không tải được cài đặt.');
            const doc=document.createElement('template');doc.innerHTML=await response.text();
            const next=doc.content.querySelector('.settings-workspace');
            if(request!==controller)return false;
            if(!next)throw new Error('Invalid partial');
            await waitMinSkeleton(skeletonShownAt,controller.signal);
            if(request!==controller||controller.signal.aborted)return false;
            region.replaceChildren(next);syncAccountIdentity(next);snapshots=new WeakMap();initForms();initAuthForms(region);
            if(push&&target.href!==location.href)history.pushState(null,'',target);
            current=target.href;
            if(focus){const heading=region.querySelector('.settings-section-heading h2');if(heading?.getClientRects().length){heading.tabIndex=-1;heading.focus({preventScroll:true});}else region.querySelector('.settings-nav a')?.focus({preventScroll:true});}
            return true;
        }catch{
            if(controller.signal.aborted)return false;
            if(previous)previous.hidden=false;
            wrap.remove();
            showNotice('Chưa tải được cài đặt. Hãy thử lại.',true);
            if(!push && location.href!==current)history.replaceState(null,'',current);
            return false;
        }finally{if(request===controller){request=null;region.removeAttribute('aria-busy');}}
    }
    // Store only URL and form baselines in this live page, never in navigation caches.
    profileWorkspace={allowLeave,currentUrl:()=>current,pop(target){if(!allowLeave()){history.pushState(null,'',current);return;}navigate(target,{push:false,force:true});}};
    window.addEventListener('beforeunload',event=>{if(dirty()||saving){event.preventDefault();event.returnValue='';}},{signal});
    document.addEventListener('visibilitychange', async () => {
        if (document.hidden || !bankGooglePending || !root.isConnected || !region.querySelector('[data-bank-google]')) return;
        try {
            const response = await fetch(root.dataset.bankUrl, {
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (response.ok && !response.redirected) {
                bankGooglePending = false;
                location.reload();
            }
        } catch { /* Wait for manual retry or next visibility return. */ }
    }, { signal });
    signal.addEventListener('abort',()=>{request?.abort();resetBank();},{once:true});
    root.addEventListener('input', event => {
        const control = event.target;
        const form = control.closest('[data-profile-form]');
        if (!form) return;
        const feedback = form.querySelector(`[data-profile-error="${CSS.escape(control.name ?? '')}"]:not([hidden])`);
        if (feedback) setFieldFeedback(feedback);
        if (form.matches('[data-profile-dirty]')) syncForm(form);
    });
    root.addEventListener('change', event => {
        const control = event.target;
        const profileForm = control.closest('[data-profile-form]');
        if (profileForm) {
            const feedback = profileForm.querySelector(`[data-profile-error="${CSS.escape(control.name ?? '')}"]:not([hidden])`);
            if (feedback) setFieldFeedback(feedback);
        }
        const form = control.closest('[data-profile-dirty]');
        if (form) syncForm(form);
        if (control.matches('[data-profile-show-password]') && form) {
            for (const input of form.querySelectorAll('[autocomplete="new-password"]')) input.type = control.checked ? 'text' : 'password';
        }
    });
    function closeBankForm() {
        resetBank();
        region.querySelector('[data-profile-bank-form]')?.replaceChildren();
        const trigger = region.querySelector('[data-profile-bank-edit]');
        if (trigger) {
            trigger.hidden = false;
            trigger.disabled = false;
        }
    }
    root.addEventListener('reset',event=>{
        const form=event.target;
        if(form.closest?.('[data-profile-bank-form]')){
            setTimeout(()=>{closeBankForm();region.querySelector('[data-profile-bank-edit]')?.focus();},0);
            return;
        }
        if(form.matches('[data-profile-dirty]'))setTimeout(()=>syncForm(form),0);
    });
    root.addEventListener('click',async event=>{
        if (event.target.matches?.('[data-profile-unlink-dialog]') && event.target.open) {
            event.target.close();
            return;
        }
        const link=event.target.closest('[data-profile-nav]');
        if(link&&event.button===0&&!event.ctrlKey&&!event.metaKey&&!event.shiftKey&&!event.altKey){event.preventDefault();showNotice('');navigate(new URL(link.href));return;}
        const unlink = event.target.closest('[data-profile-unlink-open]');
        if (unlink) {
            const dialog = unlink.parentElement.querySelector('[data-profile-unlink-dialog]');
            const error = dialog.querySelector('[data-profile-dialog-error]');
            error.hidden = true;
            error.textContent = '';
            unlinkTrigger = unlink;
            if (!dialog.dataset.closeBound) {
                dialog.dataset.closeBound = '1';
                dialog.addEventListener('close', () => {
                    if (unlinkTrigger?.isConnected) unlinkTrigger.focus({ preventScroll: true });
                    unlinkTrigger = null;
                });
            }
            if (!dialog.open) dialog.showModal();
            return;
        }
        const closeUnlink = event.target.closest('[data-profile-unlink-close]');
        if (closeUnlink) { closeUnlink.closest('dialog').close(); return; }
        const cancelBank = event.target.closest('[data-profile-bank-cancel]');
        if (cancelBank) {
            closeBankForm();
            region.querySelector('[data-profile-bank-edit]')?.focus();
            return;
        }
        const refresh=event.target.closest('[data-profile-refresh]');
        if(refresh){navigate(new URL(current),{force:true,focus:false});return;}
        const edit=event.target.closest('[data-profile-bank-edit]');
        if(!edit)return;
        const host=region.querySelector('[data-profile-bank-form]');
        resetBank();
        const controller=new AbortController();bankRequest=controller;
        edit.disabled=true;host.textContent='Đang tải thông tin…';
        try {
            const response=await fetch(root.dataset.bankUrl,{cache:'no-store',signal:controller.signal,headers:{Accept:'text/html, application/json','X-Requested-With':'XMLHttpRequest'}});
            if(handleExpiredSession(response))return;
            if(!response.ok)throw new Error('Xác minh đã hết hạn hoặc không tải được thông tin.');
            const html=await response.text();if(bankRequest!==controller)return;
            host.innerHTML=html;
            const actions=host.querySelector('.settings-actions');
            if(actions && !actions.querySelector('[data-profile-bank-cancel], a[data-profile-nav]')){
                const close=document.createElement('button');
                close.type='button';close.className='btn btn-secondary';close.dataset.profileBankCancel='';close.textContent='Đóng';
                actions.prepend(close);
            }
            pickerController=new AbortController();initBankPickers(pickerController.signal);initAccountNameInputs();initForms();edit.hidden=true;host.querySelector('[data-bank-trigger]')?.focus();
        }catch(error){if(!controller.signal.aborted){host.textContent=error.message;edit.disabled=false;}}
    });
    root.addEventListener('submit', async event => {
        const googleForm = event.target.closest('[data-bank-google]');
        if (googleForm) {
            event.preventDefault();
            bankGooglePending = true;
            const status = region.querySelector('[data-bank-google-status]');
            status.textContent = 'Hoàn tất xác minh trong tab Google.';
            try {
                await openGoogleVerification(googleForm, { scope: 'bank', provider: 'google', popup: true });
            } catch (error) {
                bankGooglePending = false;
                if (error.reload) showErrorWithReload(status, error.message);
                else status.textContent = error.message;
            }
            return;
        }
        const form=event.target.closest('[data-profile-form]');
        if(!form || event.defaultPrevented)return;
        event.preventDefault();
        if(saving||!form.checkValidity())return;
        saving=true;
        const buttons=[...form.querySelectorAll('button[type="submit"]')];
        const savedLabels = new Map();
        for (const btn of buttons) {
            savedLabels.set(btn, btn.textContent);
            btn.disabled = true;
            const spin = document.createElement('span');
            spin.className = 'auth-loading-spinner';
            spin.setAttribute('aria-hidden', 'true');
            btn.replaceChildren(spin, document.createTextNode('Đang xử lý…'));
        }
        showNotice('');
        const dialogError = form.querySelector('[data-profile-dialog-error]');
        if (dialogError) { dialogError.hidden = true; dialogError.textContent = ''; }
        for (const field of form.querySelectorAll('[data-profile-error]')) setFieldFeedback(field);
        let otpCooldownButton = null;
        try{
            const response=await fetch(form.action,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content||''},body:new FormData(form)});
            if(followAuthRedirect(response))return;
            const payload=await response.json().catch(()=>({}));
            if(!response.ok){
                let firstInvalid;
                for (const [key, errors] of Object.entries(payload.errors || {})) {
                    const field = form.querySelector(`[data-profile-error="${CSS.escape(key)}"]`);
                    if (field) {
                        const control = setFieldFeedback(field, errors[0]);
                        firstInvalid ??= control;
                        continue;
                    }
                    const name = key === 'password' && errors[0].includes('khớp') ? 'password_confirmation' : key;
                    const authField = form.querySelector(`[data-auth-field="${CSS.escape(name)}"]`);
                    if (!authField) continue;
                    authField.dataset.invalid = 'true';
                    authField.dataset.serverError = 'true';
                    const control = authField.querySelector('input');
                    control.setAttribute('aria-invalid', 'true');
                    const message = authField.querySelector('[data-auth-error]');
                    message.textContent = errors[0];
                    message.hidden = false;
                    firstInvalid ??= control;
                }
                if (firstInvalid) {
                    firstInvalid.focus();
                    return;
                }
                const status = response.status;
                const message = status === 401 || status === 419
                    ? 'Phiên đăng nhập đã hết hạn. Vui lòng tải lại trang và thử lại.'
                    : status === 429
                        ? 'Bạn thao tác quá nhanh. Vui lòng đợi một lát rồi thử lại.'
                        : status >= 500
                            ? 'Hệ thống đang bận. Vui lòng thử lại sau ít phút.'
                            : Object.values(payload.errors || {}).flat()[0] || payload.message || 'Không thể lưu thay đổi.';
                const error = new Error(message);
                error.reload = status === 401 || status === 419;
                throw error;
            }
            if(payload.csrf){document.querySelector('meta[name="csrf-token"]').content=payload.csrf;for(const token of document.querySelectorAll('input[name="_token"]'))token.value=payload.csrf;}
            for(const field of form.querySelectorAll('input[type="password"],input[autocomplete="new-password"]'))field.value='';
            snapshots.set(form,serialize(form));
            if(payload.redirect){window.location.assign(payload.redirect);return;}
            if(payload.telegram){
                const instructions = form.querySelector('[data-telegram-instructions]');
                if (instructions) instructions.hidden = false;
                showNotice(payload.message);
                return;
            }
            if(payload.telegram_url){
                const box=region.querySelector('[data-profile-telegram-link]');
                if (box) {
                    box.hidden=false;
                    const botLink=box.querySelector('[data-profile-telegram-url]');
                    botLink.href=payload.telegram_url;
                    region.querySelector('[data-profile-telegram-status]').textContent='Đang chờ xác nhận';
                    form.remove();
                    botLink.focus();
                }
                showNotice(payload.message);
                return;
            }
            const unlinkDialog = form.closest('[data-profile-unlink-dialog]');
            unlinkDialog?.close();
            showNotice(payload.message);
            const cooldownBtn = form.querySelector('[data-otp-resend-cooldown]');
            if (cooldownBtn) {
                otpCooldownButton = cooldownBtn;
                region.querySelector('#bank-verification-code')?.focus();
            }
            saving = false;
            if (!payload.stay) await navigate(new URL(payload.url),{force:true,focus:!!unlinkDialog});
        } catch (error) {
            const message = error instanceof TypeError || error instanceof SyntaxError
                ? 'Kết nối gián đoạn. Hãy làm mới mục cài đặt trước khi thử lại.'
                : error.message;
            const reload = Boolean(error?.reload);
            if (dialogError && form.closest('dialog')?.open) {
                if (reload) showErrorWithReload(dialogError, message);
                else { dialogError.textContent = message; dialogError.hidden = false; }
            } else showNotice(message, true, { reload });
        }
        finally{
            saving=false;
            if(form.isConnected){
                for (const btn of buttons) {
                    if (savedLabels.has(btn)) btn.textContent = savedLabels.get(btn);
                }
                if(form.matches('[data-profile-dirty]'))syncForm(form);
                else buttons.forEach(btn=>btn.disabled=false);
                if (otpCooldownButton) {
                    startOtpCooldown(otpCooldownButton, Number(otpCooldownButton.dataset.otpResendCooldown) || 60);
                }
            }
        }
    });
    initForms();
}


let authEmailDraft = '';
let authSubmitting = false;
function initAuthForms(root = document) {
    for (const options of root.querySelectorAll('[data-telegram-options]')) {
        if (options.dataset.telegramInitialized) continue;
        options.dataset.telegramInitialized = 'true';
        const trigger = options.querySelector('[data-telegram-trigger]');
        if (!trigger) continue;
        const isMobile = /Android|iPhone|iPad|iPod|Windows Phone/i.test(navigator.userAgent)
            || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
            || (navigator.userAgentData?.mobile === true)
            || matchMedia('(hover: none) and (pointer: coarse)').matches;
        if (isMobile) continue;

        // The legacy Telegram SDK supports custom buttons without embedding an iframe.
        // Preload only on desktop so the popup opens synchronously from the click.
        if (!window.Telegram?.Login?.auth && !document.querySelector('[data-telegram-login-sdk]')) {
            const script = document.createElement('script');
            script.src = 'https://telegram.org/js/telegram-widget.js?22';
            script.async = true;
            script.dataset.telegramLoginSdk = '';
            script.addEventListener('error', () => script.remove(), { once: true });
            document.head.append(script);
        }
        const status = options.querySelector('[data-telegram-status]');
        trigger.addEventListener('click', event => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            if (!window.Telegram?.Login?.auth) return; // Native Bot link remains the fallback.
            event.preventDefault();
            status.hidden = true;
            try {
                window.Telegram.Login.auth({ bot_id: trigger.dataset.telegramBotId, lang: 'vi' }, data => {
                    if (!trigger.isConnected) return;
                    if (!data || !data.id || !data.hash || !data.auth_date) {
                        status.textContent = 'Chưa hoàn tất đăng nhập. Bạn có thể thử lại.';
                        status.hidden = false;
                        return;
                    }
                    const callback = new URL(trigger.dataset.telegramCallback, location.href);
                    for (const key of ['id', 'first_name', 'last_name', 'username', 'photo_url', 'auth_date', 'hash']) {
                        if (data[key] !== undefined && data[key] !== null) callback.searchParams.set(key, String(data[key]));
                    }
                    location.assign(callback.href);
                });
            } catch {
                location.assign(trigger.href);
            }
        });
    }
    for (const form of root.querySelectorAll('[data-auth-form]')) {
        if (form.dataset.authInitialized) continue;
        form.dataset.authInitialized = 'true';
        const fields = [...form.querySelectorAll('[data-auth-field]')];
        const common = JSON.parse(form.dataset.passwordPolicy || '[]');
        const password = form.elements.namedItem('password');
        const confirmation = form.elements.namedItem('password_confirmation');
        const email = form.elements.namedItem('email');
        const touched = new Set();
        let submitted = false;
        let sending = false;
        const check = (v) => {
            const lower = v.toLowerCase();
            const length = Array.from(v).length >= 8;
            const bytes = new TextEncoder().encode(v).length <= 72 && !v.includes('\0');
            const known = common.includes(lower) || /^(.{1,5})\1+$/us.test(lower) || '0123456789012345678901234567890123456789'.includes(lower) || '9876543210987654321098765432109876543210'.includes(lower);
            return {length,bytes,common:!!v&&!known};
        };
        function errorFor(input) {
            if (input.type === 'checkbox') {
                if ((input.required || input.name === 'accept_terms') && !input.checked) {
                    return input.name === 'accept_terms'
                        ? 'Vui lòng đồng ý với điều khoản sử dụng để tiếp tục.'
                        : 'Vui lòng đánh dấu mục này để tiếp tục.';
                }
                return '';
            }
            const value = input.name==='password'||input.name==='password_confirmation' ? input.value : input.value.trim();
            if (!value) {
                if (!input.required) return '';
                return {email:'Vui lòng nhập địa chỉ email.',name:'Vui lòng nhập tên hiển thị.',password:'Vui lòng nhập mật khẩu.',password_confirmation:'Vui lòng nhập lại mật khẩu.'}[input.name] || 'Vui lòng nhập thông tin.';
            }
            if (input.name==='referral_code' && !/^[A-Z0-9]{4,16}$/i.test(value)) return 'Mã giới thiệu cần 4 đến 16 ký tự chữ và số.';
            if (input.name==='email' && (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value) || value.length>255 || input.validity.typeMismatch)) return 'Địa chỉ email không đúng định dạng.';
            if (input.name==='name' && (Array.from(value).length<2||Array.from(value).length>100)) return 'Tên hiển thị cần từ 2 đến 100 ký tự.';
            if (input.hasAttribute('data-new-password')) {
                const rules=check(value);
                if(!rules.length)return 'Mật khẩu cần tối thiểu 8 ký tự.';
                if(!rules.bytes)return 'Mật khẩu không được vượt quá 72 byte hoặc chứa ký tự không hợp lệ.';
                if(!rules.common)return 'Mật khẩu quá dễ đoán. Hãy chọn cụm mật khẩu khác.';
            }
            if(input.name==='password_confirmation'&&value!==password?.value)return 'Mật khẩu xác nhận không khớp.';
            return '';
        }
        function render(field,force=false) {
            const input=field.querySelector('input');
            const msg=errorFor(input);
            const reveal=force||submitted||field.hasAttribute('data-invalid')||touched.has(input)||input.name==='password_confirmation'&&!!input.value;
            const error=field.querySelector('[data-auth-error]');
            if(reveal) {
                field.toggleAttribute('data-invalid',!!msg);
                if(msg)field.dataset.invalid='true';
                input.setAttribute('aria-invalid',String(!!msg));
                error.textContent=msg;error.hidden=!msg;
            }
            const match=field.querySelector('[data-auth-match]');
            if(match)match.hidden=!input.value||!!msg;
            const meter=field.querySelector('[data-auth-strength]');
            if(meter){
                const v=input.value;const rules=check(v);
                meter.hidden=!v;
                const score=!v?0:!rules.common?1:!rules.length?2:rules.bytes?(Array.from(v).length>=20?4:3):1;
                meter.style.setProperty('--strength-color',['var(--destructive)','var(--destructive)','var(--warning)','var(--success)','var(--success)'][score]);
                [...meter.querySelectorAll('i')].forEach((bar,i)=>bar.toggleAttribute('data-active',i<score));
                meter.querySelector('[data-strength-label]').textContent=['','Yếu','Trung bình','Khá','Mạnh'][score]+' · Ước tính';
                for(const key of ['length','bytes','common'])meter.querySelector('[data-strength-'+key+']').dataset.ok=String(rules[key]);
            }
            return msg;
        }
        for(const field of fields){
            const input=field.querySelector('input');
            if(field.dataset.invalid)touched.add(input);
            input.addEventListener('blur',()=>{touched.add(input);if(!field.hasAttribute('data-server-error'))render(field);});
            input.addEventListener('input',()=>{
                field.removeAttribute('data-server-error');
                render(field);
                if(input===password&&confirmation?.value){const confirmField=confirmation.closest('[data-auth-field]');if(confirmField)render(confirmField,true);}
            });
            input.addEventListener('change',()=>{
                field.removeAttribute('data-server-error');
                touched.add(input);
                render(field);
            });
            const toggle=field.querySelector('[data-auth-toggle]');
            toggle?.addEventListener('click',()=>{
                const shown=input.type==='password';input.type=shown?'text':'password';
                toggle.setAttribute('aria-pressed',String(shown));toggle.setAttribute('aria-label',(shown?'Ẩn ':'Hiện ')+field.querySelector('label').textContent.toLowerCase());
                toggle.querySelector('[data-eye-slash]').toggleAttribute('hidden',!shown);
            });
        }
        if(email && !email.value && authEmailDraft && form.closest('.stone-auth'))email.value=authEmailDraft;
        form.noValidate=true;
        form.addEventListener('submit',async event=>{
            if(sending){event.preventDefault();event.stopPropagation();event.stopImmediatePropagation();return;}
            submitted=true;
            for(const field of fields)field.removeAttribute('data-server-error');
            if(email)email.value=email.value.trim().toLowerCase();
            const invalid=fields.filter(field=>render(field,true));
            if(invalid.length||!form.checkValidity()){
                event.preventDefault();event.stopPropagation();event.stopImmediatePropagation();
                (invalid[0]?.querySelector('input')||form.querySelector(':invalid'))?.focus();
                return;
            }
            if(form.matches('[data-profile-form]'))return;
            const asynchronous=form.hasAttribute('data-auth-async');
            if(asynchronous)event.preventDefault();
            sending=true;const btn=form.querySelector('button[type="submit"]');
            const original=btn?.textContent;
            if(btn){btn.disabled=true;const spin=document.createElement('span');spin.className='auth-loading-spinner';spin.setAttribute('aria-hidden','true');btn.replaceChildren(spin,document.createTextNode(form.dataset.loadingLabel||'Đang xử lý…'));}
            form.setAttribute('aria-busy','true');
            if(!asynchronous)return;
            authSubmitting=true;
            const notice=form.querySelector('[data-auth-submit-error]');
            notice.hidden=true;
            const data=new FormData(form);
            const controller=new AbortController();
            const timeout=setTimeout(()=>controller.abort(),30000);
            let navigating=false;
            try {
                const response=await fetch(form.action,{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'},body:data});
                if(response.redirected){
                    const destination=new URL(response.url);
                    if(destination.origin!==location.origin)throw new Error('Invalid redirect');
                    navigating=true;window.location.assign(destination.href);return;
                }
                const payload=await response.json().catch(()=>({}));
                if(response.ok&&typeof payload.url==='string'){
                    const destination=new URL(payload.url,location.origin);
                    if(destination.origin!==location.origin)throw new Error('Invalid redirect');
                    navigating=true;authEmailDraft='';window.location.assign(destination.href);return;
                }
                if(response.status===422||response.status===429){
                    if(password)password.value='';
                    if(confirmation)confirmation.value='';
                    for(const field of fields){
                        field.removeAttribute('data-invalid');field.querySelector('input').setAttribute('aria-invalid','false');field.querySelector('[data-auth-error]').hidden=true;
                        if(field.querySelector('[data-auth-strength]'))field.querySelector('[data-auth-strength]').hidden=true;
                        if(field.querySelector('[data-auth-match]'))field.querySelector('[data-auth-match]').hidden=true;
                    }
                    let first=null;
                    for(const [key,messages] of Object.entries(payload.errors||{})){
                        const msg=messages[0];
                        const fieldName=key==='password'&&msg.includes('khớp')?'password_confirmation':key;
                        const field=fields.find(node=>node.dataset.authField===fieldName);
                        if(!field)continue;
                        field.dataset.invalid='true';field.dataset.serverError='true';const input=field.querySelector('input');input.setAttribute('aria-invalid','true');
                        const error=field.querySelector('[data-auth-error]');error.textContent=msg;error.hidden=false;first||=input;
                    }
                    if(first){first.focus();return;}
                    const retry=response.headers.get('Retry-After');
                    notice.textContent=response.status===429?'Quá nhiều yêu cầu. '+(retry?'Thử lại sau '+retry+' giây.':'Vui lòng thử lại sau.'):(payload.message||'Kiểm tra lại dữ liệu đã nhập.');
                }else if(response.status===419||response.status===401){notice.textContent='Phiên đăng nhập đã hết hạn. Tải lại trang trước khi thử lại.';}
                else if(response.status>=500){notice.textContent='Hệ thống đang bận. Vui lòng thử lại sau ít phút.';}
                else {notice.textContent='Chưa xác định được kết quả. Hãy tải lại trang để kiểm tra trạng thái trước khi gửi lại.';}
                notice.hidden=false;notice.focus();
            }catch {
                notice.textContent='Kết nối bị gián đoạn. Hãy tải lại trang để kiểm tra trạng thái trước khi gửi lại.';
                notice.hidden=false;notice.focus();
            }finally{
                clearTimeout(timeout);
                if(!navigating){sending=false;authSubmitting=false;form.removeAttribute('aria-busy');if(btn){btn.disabled=false;btn.textContent=original;}}
            }
        });
        form.addEventListener('reset',()=>setTimeout(()=>{touched.clear();submitted=false;for(const field of fields){field.removeAttribute('data-invalid');field.querySelector('input').setAttribute('aria-invalid','false');field.querySelector('[data-auth-error]').hidden=true;render(field);}},0));
        window.addEventListener('pageshow',event=>{if(event.persisted&&sending){sending=false;authSubmitting=false;form.removeAttribute('aria-busy');location.reload();}},{signal:pageLifecycle.signal});
    }
}

function decodeHash(hash) {
    try { return decodeURIComponent(hash.slice(1)); } catch { return hash.slice(1); }
}

function initLegalToc() {
    const toc = document.querySelector('.legal-document .legal-toc');
    if (!toc) return;
    const toggle = toc.querySelector('[data-legal-toc-toggle]');
    const current = toc.querySelector('[data-legal-current]');
    const links = Array.from(toc.querySelectorAll('a[href^="#"]'));
    const sections = links.map(link => document.getElementById(decodeHash(link.hash)));
    if (!toggle || !links.length) return;
    const signal = pageLifecycle.signal;
    const mobile = matchMedia('(max-width: 1023px)');
    toc.setAttribute('data-toc-enhanced', '');
    function setOpen(open) {
        toc.toggleAttribute('data-toc-open', open);
        toggle.setAttribute('aria-expanded', String(open));
    }
    toggle.addEventListener('click', () => setOpen(!toc.hasAttribute('data-toc-open')), { signal });
    toc.addEventListener('keydown', event => {
        if (event.key === 'Escape' && mobile.matches && toc.hasAttribute('data-toc-open')) {
            setOpen(false);
            toggle.focus();
        }
    }, { signal });
    for (const link of links) link.addEventListener('click', () => {
        if (mobile.matches) { setOpen(false); toggle.focus({ preventScroll: true }); }
    }, { signal });
    mobile.addEventListener('change', () => setOpen(false), { signal });
    let frame = 0;
    let selected = -1;
    function update() {
        frame = 0;
        if (!toc.isConnected) return;
        const threshold = mobile.matches ? toc.getBoundingClientRect().bottom + 40 : 108;
        let index = 0;
        for (let i = 0; i < sections.length; i++) {
            if (sections[i] && sections[i].getBoundingClientRect().top <= threshold) index = i;
        }
        if (index === selected) return;
        selected = index;
        links.forEach((link, i) => {
            if (i === index) link.setAttribute('aria-current', 'location');
            else link.removeAttribute('aria-current');
        });
        current.textContent = links[index].textContent.trim();
        const list = toc.querySelector('ol');
        if (!mobile.matches && list) {
            const link = links[index].getBoundingClientRect();
            const bounds = list.getBoundingClientRect();
            if (link.bottom > bounds.bottom) list.scrollTop += link.bottom - bounds.bottom;
            else if (link.top < bounds.top) list.scrollTop -= bounds.top - link.top;
        }
    }
    const schedule = () => { if (!frame) frame = requestAnimationFrame(update); };
    window.addEventListener('scroll', schedule, { passive: true, signal });
    window.addEventListener('resize', schedule, { passive: true, signal });
    signal.addEventListener('abort', () => cancelAnimationFrame(frame), { once: true });
    update();
}

function initOfferComparison(comparison, form, onChoose) {
    const compareButton = comparison.querySelector('[data-offer-load]');
    const baselineNote = comparison.querySelector('[data-offer-baseline]');
    const retryButton = comparison.querySelector('[data-offer-retry]');
    const offers = comparison.querySelector('.offer-list');
    const comparisonStatus = comparison.querySelector('[role="status"]');
    const comparisonHint = comparisonStatus.textContent;
    let compareRequest;
    let comparePage = 1;
    let baseline = null;
    let partialTimer = 0;
    let retriedPartial = false;
    const retryDelayMs = 45000; // Partial comparisons are cached for 45 seconds.

    const seen = new Set();
    compareButton.hidden = false;
    pageLifecycle.signal.addEventListener('abort', () => {
        compareRequest?.abort();
        clearTimeout(partialTimer);
    }, { once: true });

    function resetComparison(data) {
        compareRequest?.abort();
        compareRequest = null;
        comparePage = 1;
        clearTimeout(partialTimer);
        retryButton.hidden = true;
        retriedPartial = false;
        baseline = null;
        baselineNote.hidden = true;
        baselineNote.textContent = '';
        seen.clear();
        offers.replaceChildren();
        comparison.hidden = !data?.item_id || !data.shop_id || data.country?.toLowerCase() !== 'vn';
        comparison.dataset.shop = data?.shop_id || '';
        comparison.dataset.item = data?.item_id || '';
        comparisonStatus.textContent = comparisonHint;
        compareButton.hidden = false;
        compareButton.removeAttribute('aria-disabled');
        retryButton.removeAttribute('aria-disabled');
        compareButton.textContent = 'Tìm sản phẩm hoàn cao hơn';
    }

    async function loadPage(event) {
        if (compareRequest) return;
        const trigger = event.currentTarget;
        const retrying = trigger === retryButton;
        if (retrying && (retriedPartial || retryButton.hidden)) return;
        const focusResults = event.detail === 0 && document.activeElement === trigger;
        const requestedPage = retrying ? 1 : comparePage;
        if (retrying) retriedPartial = true;
        let focusTarget;
        const controller = new AbortController();
        compareRequest = controller;
        trigger.setAttribute('aria-disabled', 'true');
        comparisonStatus.textContent = 'Đang so sánh ưu đãi trên sàn…';
        try {
            const response = await fetch(comparison.dataset.url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': form.querySelector('[name="_token"]').value,
                },
                signal: controller.signal,
                body: JSON.stringify({ shop_id: comparison.dataset.shop, item_id: comparison.dataset.item, page: requestedPage }),
            });
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (compareRequest !== controller) return;
            if (!Number.isSafeInteger(data.baseline_cashback_vnd) || data.baseline_cashback_vnd < 0 || !Array.isArray(data.items)) throw new Error();
            if (requestedPage > 1 && baseline !== data.baseline_cashback_vnd) {
                // Never mix offers calculated against two different cashback amounts.
                seen.clear();
                offers.replaceChildren();
                comparePage = 1;
                baseline = null;
                baselineNote.hidden = true;
                comparisonStatus.textContent = 'Mức hoàn của sản phẩm gốc đã thay đổi. Hãy so sánh lại để xem ưu đãi mới.';
                compareButton.textContent = 'So sánh lại';
                return;
            }
            if (retrying) {
                seen.clear();
                offers.replaceChildren();
            }
            baseline = data.baseline_cashback_vnd;
            baselineNote.textContent = 'Mốc so sánh: tiền hoàn dự kiến của sản phẩm gốc là ' + formatVnd(baseline) + '.';
            baselineNote.hidden = false;
            for (const product of data.items) {
                if (!product.url || seen.has(product.url)) continue;
                seen.add(product.url);
                const card = document.createElement('article');
                card.className = 'offer-card';
                if (product.image) {
                    const image = document.createElement('img');
                    image.alt = '';
                    image.loading = 'lazy';
                    image.width = image.height = 80;
                    image.decoding = 'async';
                    image.referrerPolicy = 'no-referrer';
                    image.src = product.image;
                    card.append(image);
                }
                const name = document.createElement('h4');
                name.textContent = product.name;
                const price = document.createElement('span');
                price.textContent = 'Giá ' + formatVnd(product.price_vnd);
                const amount = document.createElement('strong');
                amount.textContent = 'Hoàn ~' + formatVnd(product.cashback_vnd);
                const net = document.createElement('span');
                net.textContent = 'Sau hoàn ~' + formatVnd(product.price_vnd - product.cashback_vnd);
                const choose = document.createElement('button');
                choose.type = 'button';
                choose.className = 'btn btn-secondary btn-sm';
                choose.textContent = 'Tạo link';
                choose.setAttribute('aria-label', 'Tạo link cho ' + product.name);
                choose.addEventListener('click', () => onChoose(product.url));
                card.append(name, price, amount, net, choose);
                offers.append(card);
                focusTarget ??= choose;
            }
            comparisonStatus.textContent = offers.childElementCount
                ? `${offers.childElementCount} sản phẩm có tiền hoàn dự kiến cao hơn. Hãy kiểm tra giá và phân loại trước khi mua.`
                : 'Chưa tìm thấy sản phẩm có tiền hoàn cao hơn trong các ưu đãi đã kiểm tra.';
            if (data.partial) comparisonStatus.textContent += ' Một số ưu đãi chưa xác minh được, nên không xuất hiện ở đây.';
            if (data.partial && !data.has_more && !retriedPartial) {
                comparisonStatus.textContent += ' Bạn có thể kiểm tra lại sau 45 giây.';
                clearTimeout(partialTimer);
                partialTimer = setTimeout(() => { retryButton.hidden = false; }, retryDelayMs);
            }
            const restoreFocus = focusResults && document.activeElement === trigger;
            compareButton.hidden = !data.has_more;
            retryButton.hidden = true;
            compareButton.textContent = 'Xem thêm';
            comparePage = requestedPage + 1;
            if (restoreFocus) (focusTarget || comparisonStatus).focus();
        } catch {
            if (!controller.signal.aborted) {
                comparisonStatus.textContent = 'Chưa lấy được ưu đãi từ sàn. Vui lòng thử lại sau.';
                if (retrying) {
                    // Keep earlier verified results intact; do not poll the upstream service.
                    retryButton.hidden = true;
                    if (focusResults && document.activeElement === document.body) comparisonStatus.focus();
                } else {
                    compareButton.textContent = 'Thử lại';
                }
            }
        } finally {
            if (compareRequest === controller) {
                compareRequest = null;
                trigger.removeAttribute('aria-disabled');
            }
        }
    }
    compareButton.addEventListener('click', loadPage);
    retryButton.addEventListener('click', loadPage);
    return resetComparison;
}

function initLookupForms() {
    for (const form of document.querySelectorAll('[data-lookup-form]')) {
        if (form.dataset.lookupInit === '1') continue;
        form.dataset.lookupInit = '1';
        const result = form.closest('.sp-conv-card');
        const selectionForm = result?.querySelector('[data-offer-convert]');
        const comparison = result?.querySelector('#offerComparison');
        if (comparison && selectionForm) {
            const reset = initOfferComparison(comparison, selectionForm, url => {
                selectionForm.elements.namedItem('input').value = url;
                selectionForm.requestSubmit();
            });
            form.elements.namedItem('input')?.addEventListener('input', () => reset(null), { once: true });
        }

        const pasteBtn = form.querySelector('[data-paste-target]');
        if (pasteBtn) {
            const target = document.getElementById(pasteBtn.dataset.pasteTarget);
            if (target && navigator.clipboard?.readText) {
                pasteBtn.hidden = false;
                pasteBtn.addEventListener('click', async () => {
                    try {
                        const text = (await navigator.clipboard.readText()).trim();
                        if (!text) {
                            showToast('Chưa có link trong bộ nhớ tạm.', 'warning');
                            return;
                        }
                        target.value = text;
                        target.dispatchEvent(new Event('input', { bubbles: true }));
                        target.focus();
                    } catch {
                        showToast('Bạn có thể nhấn giữ ô nhập để dán link.', 'info');
                        target.focus();
                    }
                });
            }
        }

        const clearBtn = form.querySelector('[data-clear-target]');
        if (clearBtn) {
            const target = document.getElementById(clearBtn.dataset.clearTarget);
            if (target) {
                const syncClear = () => { clearBtn.hidden = !target.value; };
                syncClear();
                target.addEventListener('input', syncClear);
                clearBtn.addEventListener('click', () => {
                    target.value = '';
                    target.dispatchEvent(new Event('input', { bubbles: true }));
                    target.focus();
                });
            }
        }

        const submitBtn = form.querySelector('button[type="submit"][data-submit-pending-label]');
        if (submitBtn) {
            const origLabel = submitBtn.textContent;
            form.addEventListener('submit', () => {
                if (!form.checkValidity()) return;
                submitBtn.disabled = true;
                submitBtn.textContent = submitBtn.dataset.submitPendingLabel || 'Đang tra cứu…';
            });
            window.addEventListener('pageshow', (event) => {
                if (event.persisted) {
                    submitBtn.disabled = false;
                    submitBtn.textContent = origLabel;
                }
            }, { signal: pageLifecycle.signal });
        }
    }
}

function initCharCounters() {
    for (const field of document.querySelectorAll('[data-char-count]')) {
        if (field.dataset.charCountInit === '1') continue;
        field.dataset.charCountInit = '1';
        const output = document.getElementById(field.dataset.charCount);
        if (!output) continue;
        const max = Number(field.getAttribute('maxlength')) || 3000;
        const update = () => {
            output.textContent = `${[...field.value].length.toLocaleString('vi-VN')} / ${max.toLocaleString('vi-VN')}`;
        };
        update();
        field.addEventListener('input', update);
    }
}

function initGrowthLoadFallback(signal) {
    const growth = document.querySelector('[data-growth-page]');
    if (growth) {
        if (!growth.querySelector('[data-growth-load-error]')) {
            const notice = document.createElement('div');
            notice.className = 'settings-notice growth-load-error';
            notice.dataset.tone = 'error';
            notice.dataset.growthLoadError = '';
            notice.setAttribute('role', 'alert');
            const text = document.createElement('p');
            text.textContent = 'Không tải được tính năng ưu đãi. Kiểm tra kết nối mạng rồi thử lại.';
            const reload = document.createElement('a');
            reload.href = location.href;
            reload.className = 'btn btn-secondary btn-sm';
            reload.dataset.pageFullReload = '';
            reload.textContent = 'Tải lại trang';
            notice.append(text, reload);
            growth.prepend(notice);
        }
    } else {
        showToast('Không tải được tính năng ưu đãi. Vui lòng tải lại trang.', 'error', 5000);
    }
    for (const host of document.querySelectorAll('[data-qr-value]')) {
        const value = (host.dataset.qrValue || '').trim();
        if (!value || host.querySelector('svg')) continue;
        host.setAttribute('role', 'group');
        host.setAttribute('aria-label', 'Không tạo được mã QR');
        const label = document.createElement('p');
        label.className = 'field-hint growth-qr-fallback';
        label.textContent = 'Không tạo được mã QR.';
        const link = document.createElement('a');
        link.href = value;
        link.className = 'text-link';
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.textContent = 'Mở link mời';
        host.replaceChildren(label, link);
    }
    document.addEventListener('click', (event) => {
        const vip = event.target.closest?.('[data-vip-checkout-open]');
        if (vip) {
            event.preventDefault();
            showToast('Không tải được bảng thanh toán VIP. Vui lòng tải lại trang.', 'error', 5000);
            return;
        }
        const share = event.target.closest?.('[data-web-share]');
        if (!share) return;
        event.preventDefault();
        const url = share.dataset.shareUrl || location.href;
        const text = share.dataset.shareText || '';
        copyToClipboard(text ? `${text} ${url}` : url).then((ok) => {
            showToast(ok ? 'Đã sao chép nội dung và link chia sẻ.' : 'Không thể sao chép tự động.', ok ? 'success' : 'warning');
        });
    }, { signal });
}

function initPageContent() {
    syncAvatars();
    initLegalToc();
    initLookupForms();
    initCharCounters();
    initConverter();
    initDealsWorkspace();
    initVoucherWorkspace();
    initOrderWorkspace();
    initCashbackGuide();
    initBankPickers();
    initAccountNameInputs();
    initWalletHistory();
    initWalletDetailPage();
    initWithdrawalFlow();
    announceGoogleVerification();
    initProfileWorkspace();
    initAuthForms();
    if (document.querySelector('[data-growth-page], [data-countdown-end]')) {
        const signal = pageLifecycle.signal;
        import('./growth')
            .then(({ initGrowthFeatures }) => {
                if (!signal.aborted) initGrowthFeatures(signal);
            })
            .catch(() => {
                if (!signal.aborted) initGrowthLoadFallback(signal);
            });
    }
    if (document.querySelector('[data-public-price-chart]')) {
        import('./price-history-chart')
            .then(({ initPublicPriceCharts }) => initPublicPriceCharts())
            .catch(() => {});
    }
    const deferred = document.querySelector('[data-deferred-deals]');
    if (deferred) {
        deferred.removeAttribute('data-deferred-deals');
        loadAjaxContainer('deals', location.href, { deferred: true });
    }
}

function applySoftErrorSeo() {
    for (const node of document.head.querySelectorAll('[data-seo]')) node.remove();
    const robots = document.createElement('meta');
    robots.setAttribute('name', 'robots');
    robots.setAttribute('content', 'noindex,follow');
    robots.setAttribute('data-seo', '');
    document.head.append(robots);
}

function showPageError(main, target) {
    applySoftErrorSeo();
    main.removeAttribute('aria-busy');
    const template = document.getElementById('page-navigation-error-template');
    main.replaceChildren(template.content.cloneNode(true));
    const heading = promoteShellHeading(main);
    if (heading) heading.textContent = pageRoute(target.pathname).title;
    main.querySelector('[data-page-retry]').addEventListener('click', () => navigatePage(target, { historyMode: 'none' }));
    const fallback = main.querySelector('[data-page-full-reload]');
    fallback.href = target.href;
    main.focus({ preventScroll: true });
}

function showPageNotFound(main, target) {
    applySoftErrorSeo();
    main.removeAttribute('aria-busy');
    const template = document.getElementById('page-navigation-not-found-template');
    if (!template) {
        window.location.replace(target.href);
        return;
    }
    main.replaceChildren(template.content.cloneNode(true));
    renderedPath = target.pathname;
    renderedSearch = target.search;
    document.title = 'Không tìm thấy trang';
    main.focus({ preventScroll: true });
}

async function navigatePage(target, { historyMode = 'push', scroll = 0, skipProfileGuard = false, label = '' } = {}) {
    const main = document.getElementById('main-content');
    if (!main || !supportedPage(target) || authSubmitting) return;
    if (!skipProfileGuard && profileWorkspace && !profileWorkspace.allowLeave()) return;
    closeAccountMenu();
    // Guests entering a protected area should see the login shell immediately,
    // not a private orders/wallet placeholder. Let Laravel preserve the intended URL.
    const guestProtected = document.querySelector('.site-header')?.dataset.authenticated === 'false'
        && (/^\/(orders|wallet|profile|nhiem-vu)(\/|$)/.test(target.pathname) || target.pathname.startsWith('/quyen-rieng-tu/yeu-cau/'));
    // A full document boundary prevents previously loaded third-party analytics
    // or Telegram scripts from retaining access to credential entry fields.
    const shellTarget = guestProtected ? new URL('/login', location.origin) : target;
    if (authDocument(renderedPath) !== authDocument(target.pathname)) {
        pauseAnalytics();
        pageRequest?.abort();
        pageRequest = null;
        closeSiteMenu({ instant: true, restoreFocus: false });
        disposePage();
        updatePageNavigation(shellTarget);
        document.title = pageRoute(shellTarget.pathname).title;
        showPageSkeleton(main, shellTarget, label);
        main.inert = true;
        window.scrollTo({ top: 0, behavior: 'instant' });
        NavProgress.start();
        if (historyMode === 'none') window.location.replace(target.href);
        else window.location.assign(target.href);
        return;
    }
    if (['/login','/register','/forgot-password'].includes(location.pathname) && ['/login','/register','/forgot-password'].includes(target.pathname)) authEmailDraft=document.querySelector('.stone-auth input[name="email"]')?.value??authEmailDraft;
    else authEmailDraft='';
    pauseAnalytics();
    document.querySelector('[data-deals-root]')?.dispatchEvent(new Event('deals:changing'));
    rememberDeals();
    voucherWorkspace?.remember();
    rememberOrderScroll();
    rememberWalletScroll();
    closeSiteMenu({ instant: true, restoreFocus: false });

    pageRequest?.abort();
    pageRevealAnimation?.cancel();
    const request = new AbortController();
    pageRequest = request;
    let disposed = false;
    const ensureDisposed = () => {
        if (disposed) return;
        disposed = true;
        disposePage();
    };
    let historyCommitted = false;
    const commitHistory = (finalUrl = target.href) => {
        if (historyCommitted) return;
        historyCommitted = true;
        if (historyMode === 'push') {
            history.replaceState({ ...history.state, pageScroll: window.scrollY }, '', location.href);
            if (finalUrl !== location.href) history.pushState({ pageScroll: 0 }, '', finalUrl);
        }
    };
    commitHistory(target.href);
    ensureDisposed();
    updatePageNavigation(shellTarget);
    document.title = pageRoute(shellTarget.pathname).title;
    showPageSkeleton(main, shellTarget, label);
    const skeletonShownAt = performance.now();
    window.scrollTo({ top: 0, behavior: 'instant' });
    NavProgress.start();
    const timeout = setTimeout(() => request.abort('timeout'), 30000);

    try {
        const response = await fetch(target.href, {
            headers: { Accept: 'text/html', ...(target.pathname === '/san-deal' ? { 'X-Deals-Shell': '1' } : {}) },
            signal: request.signal,
            credentials: 'same-origin',
            cache: 'no-store',
        });
        if (pageRequest !== request) return;
        const destination = new URL(response.url || target.href);
        if (response.status === 404) {
            showPageNotFound(main, target);
            return;
        }
        if (!response.ok) throw new Error('Navigation failed');
        if (!supportedPage(destination) || authDocument(renderedPath) !== authDocument(destination.pathname)) {
            window.location.replace(destination.origin === location.origin ? destination.href : target.href);
            return;
        }
        const next = new DOMParser().parseFromString(await response.text(), 'text/html');
        if (pageRequest !== request) return;
        const nextMain = next.getElementById('main-content');
        const destRoute = pageRoute(destination.pathname);
        const walletDetailFragment = !nextMain
            && (destRoute?.type === 'wallet-withdrawal-detail' || destRoute?.type === 'wallet-transaction-detail')
            ? next.body.querySelector('.wallet-detail-content')
            : null;
        if (walletDetailFragment) {
            await waitMinSkeleton(skeletonShownAt, request.signal);
            if (pageRequest !== request || request.signal.aborted) return;
            ensureDisposed();
            if (destination.pathname === target.pathname && target.hash) destination.hash = target.hash;
            commitHistory(destination.href);
            if (destination.href !== location.href) history.replaceState(history.state, '', destination.href);
            const reopenMenu = closeSiteMenu({ instant: true, restoreFocus: false });
            updatePageNavigation(destination);
            const wrapper = document.createElement('div');
            wrapper.className = 'account-screen sp-account-page finance-wallet';
            wrapper.dataset.walletDetailPage = '';
            const headingText = walletDetailFragment.dataset.detailHeading || destRoute.title;
            const header = document.createElement('header');
            header.className = 'order-page-heading';
            const titleWrap = document.createElement('div');
            const h1 = document.createElement('h1');
            h1.className = 'page-title';
            h1.textContent = headingText;
            titleWrap.append(h1);
            const backLink = document.createElement('a');
            backLink.className = 'btn btn-secondary';
            backLink.href = destRoute.type === 'wallet-withdrawal-detail' ? '/wallet?tab=withdrawals' : '/wallet?tab=ledger';
            backLink.textContent = 'Quay lại ví tiền';
            header.append(titleWrap, backLink);
            const card = document.createElement('div');
            card.className = 'order-detail-stack';
            card.append(document.importNode(walletDetailFragment, true));
            wrapper.append(header, card);
            main.replaceChildren(wrapper);
            main.removeAttribute('aria-busy');
            document.title = headingText;
            renderedPath = destination.pathname;
            renderedSearch = destination.search;
            syncAnalytics();
            syncInternalAnalytics();
            initPageContent();
            main.focus({ preventScroll: true });
            window.scrollTo({ top: scroll, behavior: 'instant' });
            if (reopenMenu) openSiteMenu();
            revealPageContent(main);
            return;
        }
        // Never transplant a different session's private DOM into the old document.
        if (next.querySelector('.site-header')?.dataset.authenticated !== document.querySelector('.site-header')?.dataset.authenticated ||
            next.querySelector('meta[name="csrf-token"]')?.content !== document.querySelector('meta[name="csrf-token"]')?.content) {
            window.location.replace(destination.href);
            return;
        }
        // Full navigation remains the fallback for pages with executable scripts (e.g. Telegram login).
        if (!nextMain || !next.querySelector('.site-header') || Array.from(nextMain.querySelectorAll('script')).some((script) => script.type !== 'application/json')) {
            window.location.replace(destination.href);
            return;
        }

        await waitMinSkeleton(skeletonShownAt, request.signal);
        if (pageRequest !== request || request.signal.aborted) return;
        ensureDisposed();

        if (destination.pathname === target.pathname && target.hash) destination.hash = target.hash;
        commitHistory(destination.href);
        if (destination.href !== location.href) history.replaceState(history.state, '', destination.href);
        const reopenMenu = closeSiteMenu({ instant: true, restoreFocus: false });
        for (const selector of ['.site-header', '.site-footer']) {
            const current = document.querySelector(selector);
            const replacement = next.querySelector(selector);
            if (!current || !replacement) continue;
            // Keep persistent chrome (including loaded avatars) when server markup is unchanged.
            const same = selector === '.site-header'
                ? comparableHeader(current).isEqualNode(comparableHeader(replacement))
                : current.isEqualNode(replacement);
            if (!same) {
                if (selector === '.site-header') closeAccountMenu();
                current.replaceWith(document.importNode(replacement, true));
            } else if (selector === '.site-header') {
                const freshLinks = replacement.querySelectorAll('.desktop-nav a, #site-menu a');
                current.querySelectorAll('.desktop-nav a, #site-menu a').forEach((link, index) => {
                    const active = freshLinks[index]?.getAttribute('aria-current');
                    if (active) link.setAttribute('aria-current', active);
                    else link.removeAttribute('aria-current');
                });
            }
        }
        syncSiteMenuTrigger();
        // Public home guidance is already readable during navigation. Keep its open FAQ and reading position.
        const homeShell = destination.pathname === '/' && main.querySelector('[data-page-skeleton="converter"]');
        const openFaq = homeShell ? Array.from(homeShell.querySelectorAll('.faq-item'), item => item.open) : [];
        const focusedFaq = homeShell ? Array.from(homeShell.querySelectorAll('.faq-item summary')).indexOf(document.activeElement) : -1;
        const guideOpen = homeShell && homeShell.querySelector('[data-cashback-guide-dialog]')?.open;
        if (homeShell && historyMode === 'push') scroll = window.scrollY;
        main.replaceChildren(...Array.from(nextMain.childNodes, (node) => document.importNode(node, true)));
        if (homeShell) main.querySelectorAll('.faq-item').forEach((item, index) => { item.open = openFaq[index] === true; });
        const nextTemplate = next.getElementById('page-navigation-template');
        if (nextTemplate) document.getElementById('page-navigation-template')?.replaceWith(document.importNode(nextTemplate, true));
        main.removeAttribute('aria-busy');
        for (const node of document.head.querySelectorAll('[data-seo]')) node.remove();
        for (const node of next.head.querySelectorAll('[data-seo]')) document.head.append(document.importNode(node, true));
        document.title = next.title;
        for (const selector of ['meta[name="csrf-token"]']) {
            const value = next.querySelector(selector)?.getAttribute('content');
            if (value !== null && value !== undefined) document.querySelector(selector)?.setAttribute('content', value);
        }
        const toastRoot = document.getElementById('toast-root');
        if (toastRoot) toastRoot.dataset.flashToasts = next.getElementById('toast-root')?.dataset.flashToasts || '[]';
        initFlashToasts();
        renderedPath = destination.pathname;
        renderedSearch = destination.search;
        syncAnalytics();
        syncInternalAnalytics();
        if (historyMode === 'none' && destination.pathname === '/san-deal' && restoreDeals(destination)) scroll = dealsSnapshots.get(destination.href)?.scroll ?? scroll;
        initPageContent();
        if (historyMode === 'none' && destination.pathname === '/ma-giam-gia' && voucherWorkspace?.restore(destination)) scroll = voucherSnapshots.get(destination.href)?.scroll ?? scroll;
        if (guideOpen) main.querySelector('[data-cashback-guide-dialog]')?.showModal();
        else if (focusedFaq >= 0) main.querySelectorAll('.faq-item summary')[focusedFaq]?.focus({ preventScroll: true });
        else main.focus({ preventScroll: true });
        const anchor = target.hash && destination.pathname === target.pathname ? document.getElementById(decodeHash(target.hash)) : null;
        if (anchor) anchor.scrollIntoView({ block: 'start', behavior: 'instant' });
        else window.scrollTo({ top: scroll, behavior: 'instant' });
        if (reopenMenu) openSiteMenu();
        revealPageContent(main);
    } catch {
        if (pageRequest !== request) return;
        commitHistory(target.href);
        ensureDisposed();
        showPageError(main, target);
    } finally {
        clearTimeout(timeout);
        if (pageRequest === request) {
            pageRequest = null;
            if (!main.querySelector('[data-page-skeleton]')) main.removeAttribute('aria-busy');
        }
        NavProgress.done();
    }
}

function initPageNavigation() {
    if (!document.getElementById('page-navigation-template')) return;
    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('a[href]');
        if (!link || link.hasAttribute('download') || (link.target && link.target !== '_self') || link.closest('[data-ajax-pagination], [data-ajax-link], [data-no-progress], [data-cashback-guide], [data-page-full-reload], [data-order-detail]')) return;
        const target = new URL(link.href);
        if (!supportedPage(target) || (target.hash && target.pathname === renderedPath && target.search === location.search && !pageRequest)) return;
        if (target.href === location.href && !pageRequest && !document.querySelector('[data-page-retry]')) {
            event.preventDefault();
            return;
        }
        event.preventDefault();
        navigatePage(target, { label: (link.dataset.navLabel || link.textContent || '').trim() });
    });

    // The voucher search is a GET-only navigation. Mutating forms stay native.
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (event.defaultPrevented || !(form instanceof HTMLFormElement) || !form.matches('.voucher-search') || form.method.toLowerCase() !== 'get') return;
        const target = new URL(form.action);
        if (!supportedPage(target)) return;
        target.search = new URLSearchParams(new FormData(form)).toString();
        event.preventDefault();
        navigatePage(target);
    });
}

function handlePagePopstate(event) {
    const target = new URL(location.href);
    if (!pageRequest && profileWorkspace && renderedPath === target.pathname && target.pathname === '/profile') {profileWorkspace.pop(target);return true;}
    if (!pageRequest && walletViewUrl && renderedPath === target.pathname && target.pathname === '/wallet') {
        rememberWalletScroll();
        loadAjaxContainer('wallet', target.href, {restore:true,scroll:event.state?.pageScroll});
        return true;
    }
    if (!pageRequest && orderViewUrl && renderedPath === target.pathname && target.pathname === '/orders') {
        rememberOrderScroll();
        loadAjaxContainer('orders', target.href, { restore:true, scroll:event.state?.pageScroll });
        return true;
    }
    if (!pageRequest && voucherWorkspace && renderedPath === target.pathname && target.pathname.startsWith('/ma-giam-gia')) {
        voucherWorkspace.pop(target);
        return true;
    }
    if (!document.getElementById('page-navigation-template') || !supportedPage(target)) return false;
    const partial = document.querySelector('[data-ajax-container][data-sync-url="true"]');
    if (!pageRequest && renderedPath === target.pathname && partial && !document.querySelector('[data-page-retry]')) return false;
    if (!pageRequest && renderedPath === target.pathname && renderedSearch === target.search && !document.querySelector('[data-page-retry]')) { syncAnalytics(); return true; }
    if (profileWorkspace && !profileWorkspace.allowLeave()) { history.pushState(null,'',profileWorkspace.currentUrl()); return true; }
    navigatePage(target, { historyMode: 'none', scroll: event.state?.pageScroll || 0, skipProfileGuard: true });
    return true;
}

function initAjaxContainers() {
    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const retry = event.target.closest('[data-ajax-retry]');
        if (retry) {
            event.preventDefault();
            loadAjaxContainer(retry.dataset.ajaxTarget, retry.dataset.ajaxRetry);
            return;
        }

        const link = event.target.closest('a[data-ajax-link], [data-ajax-pagination] a');
        if (!link || link.target === '_blank' || new URL(link.href).origin !== location.origin) return;
        const container = link.closest('[data-ajax-container]');
        const name = link.dataset.ajaxTarget || container?.dataset.ajaxContainer;
        if (!name) return;
        event.preventDefault();
        const paginated = link.closest('[data-ajax-pagination]') !== null;
        loadAjaxContainer(name, link.href, { syncUrl: true, paginated }).then((loaded) => {
            if (!loaded || !paginated || !container) return;
            const heading = container.querySelector('h2, h3') || container.querySelector('[data-ajax-content]');
            if (heading) {
                heading.tabIndex = -1;
                heading.focus({ preventScroll: true });
            }
            container.scrollIntoView({ behavior: reducedMotion.matches ? 'instant' : 'smooth', block: 'start' });
        });
    });

    window.addEventListener('popstate', (event) => {
        pauseAnalytics();
        closeSiteMenu({ instant: true, restoreFocus: false });
        if (handlePagePopstate(event)) return;
        for (const container of document.querySelectorAll('[data-ajax-container][data-sync-url="true"]')) {
            loadAjaxContainer(container.dataset.ajaxContainer, window.location.href, { restore: true });
        }
    });
}

function shopeeInputLinks(text, hosts) {
    const links = Array.from(text.matchAll(/https?:\/\/[^\s<>"']+/gi), ([url]) => url);
    if (links.length === 0 && /^[a-z0-9.-]+\.[a-z]{2,}\//i.test(text)) {
        links.push('https://' + text.split(/\s+/, 1)[0]);
    }
    const valid = new Set();
    for (const rawLink of links) {
        try {
            const link = rawLink.replace(/[),.;!?\]…]+$/u, '');
            const host = new URL(link).hostname.toLowerCase().replace(/\.$/, '');
            if (hosts.some((domain) => host === domain || ['s.', 'm.', 'www.'].some((prefix) => host === prefix + domain))
                || /^(?:[a-z]{2}\.)?(?:shp|shope)\.ee$/.test(host)) {
                valid.add(link);
            }
        } catch {
            // Continue checking other links in the shared message.
        }
    }
    return [...valid];
}

function initConverter() {
    const form = document.getElementById('convertForm');
    if (!form) return;

    const field = (id) => document.getElementById(id);
    const input = field('shopeeInput');
    const submit = field('submitBtn');
    const paste = field('pasteBtn');
    const clear = field('clearBtn');
    const picker = field('converterLinkPicker');
    const affiliate = field('affiliateId');
    const result = field('resultBox');
    const progress = field('converterShimmer');
    const error = field('errorBox');
    const status = field('converter-status');
    const output = field('outputUrl');
    const thumbLink = field('resultThumbLink');
    let thumb = field('resultProductImage');
    const placeholder = field('resultProductFallback');
    const subInputs = Array.from(form.querySelectorAll('[name^="sub_ids"]'));
    const hosts = form.dataset.shopeeHosts?.split(',') || ['shopee.vn'];
    let pending = null;
    let pasteTimer;
    let shimmerTimer;
    let hasResult = !result.classList.contains('hidden');
    let currentLookup = null;
    const cashbackDialog = field('converterCashbackDialog');
    const resumeKey = 'converter.pending-product-link';
    let guestAction = null;
    let allowGuestAction = false;
    let dialogTrigger = null;

    function updateSteps(step) {
        form.querySelectorAll('[data-converter-step]').forEach((element) => {
            const number = Number(element.dataset.converterStep);
            element.dataset.state = number < step ? 'complete' : number === step ? 'active' : 'pending';
            if (number === step) element.setAttribute('aria-current', 'step');
            else element.removeAttribute('aria-current');
        });
    }

    if (cashbackDialog) {
        const guardGuestAction = (event) => {
            if (allowGuestAction || !hasResult || typeof cashbackDialog.showModal !== 'function') return;
            event.preventDefault();
            event.stopImmediatePropagation();
            guestAction = event.currentTarget;
            dialogTrigger = guestAction;
            field('converterDialogEstimate').textContent = field('resultEstCashback').textContent;
            field('converterContinueGuest').textContent = guestAction.id === 'copyBtn'
                ? 'Sao chép không hoàn tiền' : 'Tiếp tục không hoàn tiền';
            if (!cashbackDialog.open) cashbackDialog.showModal();
        };
        [field('openLink'), field('resultThumbLink'), field('copyBtn')].forEach((element) => {
            element.addEventListener('click', guardGuestAction);
            if (element instanceof HTMLAnchorElement) {
                element.addEventListener('auxclick', guardGuestAction);
            }
        });
        field('converterContinueGuest').addEventListener('click', () => {
            const action = guestAction;
            cashbackDialog.close();
            if (!action) return;
            allowGuestAction = true;
            try { action.click(); } finally { allowGuestAction = false; }
        });
        cashbackDialog.addEventListener('click', (event) => {
            if (event.target === cashbackDialog) cashbackDialog.close();
        });
        cashbackDialog.addEventListener('close', () => {
            if (dialogTrigger?.isConnected) dialogTrigger.focus({ preventScroll: true });
            dialogTrigger = null;
            guestAction = null;
        });
        document.querySelectorAll('.sp-converter-page [data-converter-login]').forEach((link) => {
            link.addEventListener('click', () => {
                const links = shopeeInputLinks(input.value.trim(), hosts);
                try {
                    if (links.length === 1) sessionStorage.setItem(resumeKey, links[0]);
                    else sessionStorage.removeItem(resumeKey);
                } catch { /* Storage is optional. */ }
            });
        });
    }

    if (affiliate && !affiliate.value) {
        try { affiliate.value = localStorage.getItem('shopee_aff_id') || ''; } catch { /* Storage is optional. */ }
    }

    function updateSubPreview() {
        if (!subInputs.length) return;
        const values = subInputs.map((item) => item.value.trim());
        while (values.at(-1) === '') values.pop();
        field('subPreviewVal').textContent = values.join('-') || '(mặc định hệ thống)';
    }

    function loading(busy) {
        updateSteps(hasResult ? 3 : busy ? 2 : shopeeInputLinks(input.value.trim(), hosts).length === 1 ? 2 : 1);
        submit.disabled = busy;
        submit.querySelector('[data-submit-label]').textContent = busy ? 'Đang tạo link…' : hasResult ? 'Xem kết quả' : 'Tạo link hoàn tiền';
        form.setAttribute('aria-busy', String(busy));
        clearTimeout(shimmerTimer);
        if (busy) {
            status.textContent = 'Đang tạo link hoàn tiền.';
            shimmerTimer = setTimeout(() => { progress.hidden = false; }, shimmerDelay);
        } else {
            progress.hidden = true;
        }
    }

    function clearError() {
        error.classList.add('hidden');
        input.removeAttribute('aria-invalid');
        input.removeAttribute('aria-errormessage');
    }

    function showError(message, invalid = false) {
        field('errorText').textContent = message;
        error.classList.remove('hidden');
        status.textContent = '';
        if (invalid) {
            input.setAttribute('aria-invalid', 'true');
            input.setAttribute('aria-errormessage', 'errorText');
        }
    }

    function cancel() {
        clearTimeout(pasteTimer);
        currentLookup?.abort();
        currentLookup = null;
        if (pending) {
            pending.abort();
            pending = null;
            loading(false);
        }
    }

    function changed() {
        cancel();
        resetComparison();
        hasResult = false;
        clear.hidden = !input.value;
        picker.hidden = true;
        picker.replaceChildren();
        historyController?.abort();
        historyController = null;
        loading(false);
        status.textContent = '';
        result.classList.add('hidden');
        clearError();
    }

    const text = (id, value, show = true) => {
        const element = field(id);
        if (!element) return;
        element.textContent = value;
        element.classList.toggle('hidden', !show);
    };

    const toggleEl = (id, show) => {
        const element = field(id);
        if (element) element.classList.toggle('hidden', !show);
    };

    const resetComparison = initOfferComparison(field('offerComparison'), form, url => {
        input.value = url;
        changed();
        input.focus();
        convert();
    });

    // Price & Commission History panel state (lazy loaded per item_id)
    const historyWrap = field('resultHistoryWrap');
    const historyToggle = field('historyToggleBtn');
    const historyPanel = field('resultHistoryPanel');
    const historyLoading = field('historyLoading');
    const historyFeedback = field('historyFeedback');
    const historyFeedbackText = field('historyFeedbackText');
    const historyRetry = field('historyRetry');
    const historyContent = field('historyContent');
    const historyKpis = field('historyKpis');
    const historyReadout = field('historyReadout');
    const historyChartHost = field('historyChartHost');
    const historyFootnote = field('historyFootnote');
    const historyCache = new Map();
    let historyDays = 90;
    let historyMetric = 'price';
    let historyController = null;

    function showHistoryFeedback(message, retry = false) {
        historyLoading.hidden = true;
        historyContent.hidden = true;
        historyFeedback.hidden = false;
        historyFeedbackText.textContent = message;
        historyRetry.hidden = !retry;
    }

    function resetHistoryPanel(itemId, autoOpen = false) {
        if (!historyWrap || !historyToggle || !historyPanel) return;
        historyController?.abort();
        historyController = null;
        result.dataset.itemId = itemId ? String(itemId) : '';
        const enabled = result.dataset.historyEnabled === '1' && Boolean(itemId);
        historyWrap.classList.toggle('hidden', !enabled);
        const shouldOpen = enabled && autoOpen;
        historyPanel.hidden = !shouldOpen;
        historyToggle.setAttribute('aria-expanded', String(shouldOpen));
        if (shouldOpen) {
            loadHistory();
        }
    }

    async function loadHistory() {
        const itemId = result.dataset.itemId;
        const tpl = result.dataset.historyUrlTemplate;
        if (!itemId || !tpl || !historyPanel) return;

        const canComm = result.dataset.canViewCommission === '1';
        const reqType = canComm && historyMetric === 'commission' ? 'both' : 'price';
        const cacheKey = `${itemId}:${historyDays}:${reqType}`;

        const controller = new AbortController();
        historyController?.abort();
        historyController = controller;
        historyFeedback.hidden = true;
        historyContent.hidden = true;
        historyLoading.hidden = false;
        const labels = historyMetric === 'commission' ? ['HH thấp nhất', 'HH hiện tại', 'HH cao nhất'] : ['Giá thấp nhất', 'Giá gần nhất', 'Giá cao nhất'];
        historyLoading.querySelectorAll('[data-history-loading-label]').forEach((label, index) => { label.textContent = labels[index]; });

        try {
            let data = historyCache.get(cacheKey);
            const url = new URL(tpl.replace('__ITEM__', encodeURIComponent(itemId)), window.location.origin);
            url.searchParams.set('days', String(historyDays));
            if (reqType === 'both') url.searchParams.set('type', 'both');
            const [{ renderHistoryView }, response] = await Promise.all([
                import('./price-history-chart'),
                data ? null : fetch(url, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    signal: controller.signal,
                }),
            ]);
            if (historyController !== controller) return;
            if (response) {
                data = await response.json();
                if (historyController !== controller) return;
                if (!response.ok || !data.ok) {
                    showHistoryFeedback(data.error || 'Chưa tải được dữ liệu lịch sử.', true);
                    return;
                }
                historyCache.set(cacheKey, data);
                if (historyCache.size > 24) historyCache.delete(historyCache.keys().next().value);
            }

            const rendered = renderHistoryView(
                {
                    kpisEl: historyKpis,
                    readoutEl: historyReadout,
                    chartHostEl: historyChartHost,
                    footnoteEl: historyFootnote,
                },
                data,
                historyMetric,
            );
            if (!rendered) {
                showHistoryFeedback(historyMetric === 'commission'
                    ? 'Chưa có dữ liệu lịch sử hoa hồng trong khoảng thời gian này.'
                    : 'Chưa có dữ liệu lịch sử giá trong khoảng thời gian này.');
                return;
            }
            historyLoading.hidden = true;
            historyContent.hidden = false;
        } catch {
            if (historyController === controller) showHistoryFeedback('Không thể tải dữ liệu lịch sử lúc này.', true);
        } finally {
            controller.abort();
            if (historyController === controller) historyController = null;
        }
    }

    historyRetry?.addEventListener('click', () => {
        historyToggle.focus({ preventScroll: true });
        loadHistory();
    });
    historyToggle?.addEventListener('click', () => {
        const opening = historyPanel.hidden;
        historyPanel.hidden = !opening;
        historyToggle.setAttribute('aria-expanded', String(opening));
        if (opening) loadHistory();
        else {
            historyController?.abort();
            historyController = null;
        }
    });

    historyPanel?.querySelectorAll('[data-history-days]').forEach((btn) => {
        btn.addEventListener('click', () => {
            historyDays = Number(btn.dataset.historyDays || 90);
            historyPanel.querySelectorAll('[data-history-days]').forEach((el) => {
                el.setAttribute('aria-pressed', String(el === btn));
            });
            loadHistory();
        });
    });

    historyPanel?.querySelectorAll('[data-history-metric]').forEach((btn) => {
        btn.addEventListener('click', () => {
            historyMetric = btn.dataset.historyMetric === 'commission' ? 'commission' : 'price';
            historyPanel.querySelectorAll('[data-history-metric]').forEach((el) => {
                el.setAttribute('aria-pressed', String(el === btn));
            });
            loadHistory();
        });
    });

    function bindThumbError(img) {
        img.addEventListener('error', () => {
            showThumbnail(false);
            showMetadataNotice(field('resultProductPrice').textContent !== 'Chưa có dữ liệu', false);
        });
    }

    function ensureThumb() {
        if (thumb && thumb.isConnected) return thumb;
        thumb = document.createElement('img');
        thumb.id = 'resultProductImage';
        thumb.width = 104;
        thumb.height = 104;
        thumb.decoding = 'async';
        bindThumbError(thumb);
        thumbLink?.prepend(thumb);
        return thumb;
    }

    function showThumbnail(show) {
        if (thumb) thumb.classList.toggle('hidden', !show);
        placeholder.classList.toggle('hidden', show);
        placeholder.classList.toggle('flex', !show);
    }

    function showMetadataNotice(hasPrice, hasImage) {
        const missing = [hasPrice ? '' : 'giá', hasImage ? '' : 'ảnh'].filter(Boolean);
        text('resultMetadataNotice', missing.length ? 'Chưa có ' + missing.join(' và ') + ' của sản phẩm.' : '', Boolean(missing.length));
    }

    function formatPctShort(value) {
        const num = Number(value);
        if (!Number.isFinite(num) || num <= 0) return '';
        return `${num.toLocaleString('vi-VN', { maximumFractionDigits: 2 })}%`;
    }

    const accountEstimate = data => ['portal_cookie', 'lg_worker'].includes(data?.metadata_source)
        && data.estimated_cashback_vnd != null;
    function mergeVerifiedOffer(final, preview) {
        if (!accountEstimate(preview) || accountEstimate(final) || !preview.shop_id || !preview.item_id
            || String(preview.item_id) !== String(final.item_id) || String(preview.shop_id) !== String(final.shop_id)
            || preview.country !== final.country || preview.affiliate_id !== final.affiliate_id) return final;
        // Preview is never the source for destination, link ID, sub IDs or customer identity.
        const merged = { ...final, data_warning: preview.data_warning ?? null };
        for (const key of ['product_name', 'product_price_vnd', 'product_image', 'shop_name', 'product_rating',
            'product_sales', 'category_name', 'is_xtra', 'metadata_source', 'estimated_cashback_vnd',
            'estimated_commission_rate', 'estimated_commission_vnd', 'estimated_retained_vnd', 'shopee_rate_percent',
            'seller_rate_percent', 'shopee_com_vnd', 'seller_com_vnd', 'is_capped']) {
            if (preview[key] != null) merged[key] = preview[key];
        }
        return merged;
    }

    function render(data, { preview = false, refreshOffer = false } = {}) {
        const isAdmin = result.dataset.canViewCommission === '1';
        const title = data.product_name || (data.item_id ? 'Sản phẩm #' + data.item_id : 'Sản phẩm');
        const rate = data.cashback_rate_percent ?? form.dataset.cashbackRate;
        const displayLink = preview ? '' : (data.share_link || data.short_link || data.affiliate_link || '');
        const openLink = field('openLink');
        const thumbLink = field('resultThumbLink');
        const actions = result.querySelector('.result-actions');
        output.value = displayLink;
        output.closest('.result-url').hidden = preview || !displayLink;
        actions?.classList.toggle('hidden', preview);
        if (displayLink) {
            openLink.href = displayLink;
            thumbLink.href = displayLink;
        } else {
            openLink.removeAttribute('href');
            thumbLink.removeAttribute('href');
        }
        openLink.dataset.analyticsLinkId = String(data.converted_link_id || '');
        thumbLink.dataset.analyticsLinkId = String(data.converted_link_id || '');
        text('resultCashbackRate', isAdmin && rate ? `Admin · Hoàn ${rate}% hoa hồng` : cashbackDialog ? 'Đăng nhập để nhận hoàn tiền' : 'Hoàn tiền cho đơn đủ điều kiện');
        text('resultCountryBadge', String(data.country || 'VN').toUpperCase());
        text('resultShopName', data.shop_name || '', Boolean(data.shop_name));
        text('resultProductName', title);
        toggleEl('resultLinkPending', preview);
        const headingLabel = result.querySelector('[data-result-heading-label]');
        if (headingLabel) headingLabel.textContent = preview ? 'Thông tin sản phẩm & hoàn tiền' : 'Link hoàn tiền đã sẵn sàng';

        const isXtra = Boolean(data.is_xtra);
        const hasCat = Boolean(data.category_name);
        const isCapped = isAdmin && Boolean(data.is_capped);
        const isShort = !preview && Boolean(data.is_short_affiliate_link);
        toggleEl('resultXtraBadge', isXtra);
        text('resultCategoryBadge', data.category_name || '', hasCat);
        toggleEl('resultCappedBadge', isCapped);
        toggleEl('resultShortLinkBadge', isShort);
        toggleEl('resultBadges', isXtra || (isAdmin && (hasCat || isCapped || isShort)));

        const hasPrice = data.product_price_vnd > 0;
        const hasEst = data.estimated_cashback_vnd != null && Number.isFinite(Number(data.estimated_cashback_vnd));
        toggleEl('resultPriceWrap', true);
        field('resultPriceRow')?.classList.remove('hidden');
        field('resultPriceRow')?.classList.add('flex');
        text('resultProductPrice', hasPrice ? formatVnd(data.product_price_vnd) : 'Chưa có dữ liệu');
        toggleEl('resultCashbackBlock', true);
        text('resultEstCashback', hasEst ? formatVnd(data.estimated_cashback_vnd) : 'Chưa xác định');
        if (!refreshOffer) resetComparison(preview ? null : data);
        const accountOffer = ['portal_cookie', 'lg_worker'].includes(data.metadata_source);
        text('resultEstimateNote', (accountOffer ? 'Theo ưu đãi của tài khoản liên kết.' : 'Ước tính tham khảo, chưa xác minh được ưu đãi từ tài khoản liên kết.')
            + ' Tiền hoàn thực tế phụ thuộc kết quả đối soát của sàn.', hasEst);

        if (isAdmin) {
            const breakdownParts = [];
            if (data.seller_rate_percent > 0) {
                const p = `Shop ${formatPctShort(data.seller_rate_percent)}`;
                breakdownParts.push(data.seller_com_vnd > 0 ? `${p} (${formatVnd(data.seller_com_vnd)})` : p);
            }
            if (data.shopee_rate_percent > 0) {
                const p = `Sàn ${formatPctShort(data.shopee_rate_percent)}`;
                breakdownParts.push(data.shopee_com_vnd > 0 ? `${p} (${formatVnd(data.shopee_com_vnd)})` : p);
            }
            const breakdownText = (data.estimated_commission_rate > 0 && breakdownParts.length > 0)
                ? `Hoa hồng ${formatPctShort(data.estimated_commission_rate)} · ${breakdownParts.join(' + ')}`
                : '';
            text('resultCommissionBreakdown', breakdownText, Boolean(breakdownText));
            const provider = { portal_cookie: 'Portal Cookie', lg_worker: 'LG Worker', data_api: 'AddLiveTag', open_api: 'Open API' }[data.metadata_source];
            text('resultRetained', [provider, 'Tổng dự kiến ' + formatVnd(data.estimated_commission_vnd),
                'Còn lại trước chi phí ' + formatVnd(data.estimated_retained_vnd)].filter(Boolean).join(' · '), data.estimated_retained_vnd != null);
            text('metaInfo', data.sub_id ? 'Sub ID · ' + data.sub_id : '', Boolean(data.sub_id));
        } else {
            text('resultCommissionBreakdown', '', false);
            text('metaInfo', '', false);
        }

        text('resultDataWarning', data.data_warning || '', Boolean(data.data_warning));

        const metrics = [
            data.product_rating > 0 ? '★ ' + Number(data.product_rating).toFixed(1) : '',
            data.product_sales > 0 ? 'Đã bán ' + numberFormat.format(data.product_sales) : '',
        ].filter(Boolean);
        text('resultRatingSales', metrics.join(' · '), metrics.length > 0);
        if (data.product_image) {
            const img = ensureThumb();
            img.alt = title;
            img.src = data.product_image;
            showThumbnail(true);
        } else {
            if (thumb) {
                thumb.remove();
                thumb = null;
            }
            showThumbnail(false);
        }
        showMetadataNotice(hasPrice, Boolean(data.product_image));

        const firstShow = result.classList.contains('hidden');
        result.classList.remove('hidden');
        if (!refreshOffer) resetHistoryPanel(data.item_id || '', true);
        if (firstShow) reveal(result);
        status.textContent = preview ? 'Đang tạo link rút gọn...' : 'Link hoàn tiền đã sẵn sàng.';
        // Keep the viewport where the user left it while the asynchronous result loads.
    }

    async function convert() {
        clearTimeout(pasteTimer);
        if (pending) return;
        if (hasResult) {
            result.focus({ preventScroll: true });
            const heading = field('result-heading');
            const top = document.querySelector('.site-header')?.getBoundingClientRect().bottom ?? 0;
            const actions = result.querySelector('.result-actions');
            if (heading.getBoundingClientRect().top < top + 8 || actions.getBoundingClientRect().bottom > window.innerHeight - 8) {
                result.scrollIntoView({ behavior: reducedMotion.matches ? 'instant' : 'smooth', block: 'start' });
            }
            return;
        }
        if (!form.reportValidity()) return;
        const links = shopeeInputLinks(input.value.trim(), hosts);
        if (!links.length) {
            showError('Vui lòng nhập đường dẫn sản phẩm hợp lệ.', true);
            return;
        }
        if (links.length > 1) {
            picker.replaceChildren();
            const label = document.createElement('p');
            label.textContent = 'Chọn link mua sắm cần chuyển đổi:';
            picker.append(label);
            for (const link of links) {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-secondary';
                button.textContent = link;
                button.addEventListener('click', () => {
                    input.value = link;
                    changed();
                    input.focus({ preventScroll: true });
                    convert();
                });
                picker.append(button);
            }
            picker.hidden = false;
            return;
        }
        picker.hidden = true;
        input.value = links[0];
        clear.hidden = false;
        clearError();
        const controller = new AbortController();
        pending = currentLookup = controller;
        const payload = { input: input.value.trim() };
        if (subInputs.length) payload.sub_ids = subInputs.map((item) => item.value.trim());
        if (affiliate) {
            payload.affiliate_id = affiliate.value.trim();
            try { localStorage.setItem('shopee_aff_id', payload.affiliate_id); } catch { /* Storage is optional. */ }
        }
        loading(true);
        NavProgress.start();
        let previewShown = false;
        let previewOffer = null;
        let finalOffer = null;

        try {
            const requestBase = {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': form.querySelector('[name="_token"]').value,
                    'X-Requested-With': 'XMLHttpRequest',
                },
            };
            // Start final /convert immediately alongside /preview so fast providers never wait up to 1.8s on preview.
            const convertPromise = fetch(form.action, {
                ...requestBase,
                body: JSON.stringify(payload),
                signal: controller.signal,
            });

            let previewController = null;
            let previewTimeout = null;
            let parentAbort = null;
            let convertDone = false;

            if (form.dataset.previewUrl) {
                previewController = new AbortController();
                // Optional enrichment may finish after creation, but never blocks access to the link.
                previewTimeout = setTimeout(() => previewController.abort(), 12000);
                parentAbort = () => previewController.abort();
                controller.signal.addEventListener('abort', parentAbort, { once: true });

                fetch(form.dataset.previewUrl, {
                    ...requestBase,
                    body: JSON.stringify(payload),
                    signal: previewController.signal,
                })
                    .then(async (previewResponse) => {
                        const previewData = await previewResponse.json().catch(() => ({}));
                        if (currentLookup !== controller || controller.signal.aborted || !form.isConnected
                            || !previewResponse.ok || !previewData.ok || !(previewData.product_name || previewData.item_id)) return;
                        previewOffer = previewData;
                        if (finalOffer) {
                            const improved = mergeVerifiedOffer(finalOffer, previewData);
                            if (improved !== finalOffer) render(improved, { refreshOffer: true });
                        } else if (!convertDone) {
                            previewShown = true;
                            render(previewData, { preview: true });
                            clearTimeout(shimmerTimer);
                            progress.hidden = true;
                        }
                    })
                    .catch(() => {
                        // Preview is optional; the final conversion response still renders everything.
                    })
                    .finally(() => {
                        clearTimeout(previewTimeout);
                        controller.signal.removeEventListener('abort', parentAbort);
                    });
            }

            const response = await convertPromise;
            convertDone = true;
            const data = await response.json().catch(() => ({}));
            if (pending !== controller) return;
            if (!response.ok || !data.ok || !data.affiliate_link) {
                previewController?.abort();
                if (previewShown) toggleEl('resultLinkPending', false);
                const message = data.error || Object.values(data.errors || {})[0]?.[0];
                const fallback = {
                    419: 'Phiên đã hết hạn. Hãy tải lại trang rồi thử lại.',
                    429: 'Bạn đã tạo link nhiều lần. Đợi một lát rồi thử lại.',
                };
                showError(message || fallback[response.status] || 'Chưa tạo được link. Vui lòng thử lại.', response.status === 422);
                return;
            }
            hasResult = true;
            finalOffer = data;
            if (accountEstimate(data)) previewController?.abort();
            render(mergeVerifiedOffer(data, previewOffer));
            if (form.dataset.recentLinksUrl) loadAjaxContainer('recent-links', form.dataset.recentLinksUrl);
        } catch {
            if (pending === controller) {
                controller.abort();
                if (previewShown) toggleEl('resultLinkPending', false);
                showError('Kết nối bị gián đoạn. Link bạn nhập vẫn được giữ để thử lại.');
            }
        } finally {
            if (pending === controller) {
                pending = null;
                loading(false);
            }
            NavProgress.done();
        }
    }

    subInputs.forEach((item) => item.addEventListener('input', () => {
        changed();
        updateSubPreview();
    }));
    updateSubPreview();
    affiliate?.addEventListener('input', changed);

    if (thumb) {
        bindThumbError(thumb);
        if (thumb.hasAttribute('src') && thumb.complete && !thumb.naturalWidth) showThumbnail(false);
    }
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        convert();
    });
    input.addEventListener('input', changed);
    input.addEventListener('paste', () => {
        setTimeout(() => {
            if (!form.isConnected) return;
            clearTimeout(pasteTimer);
            if (shopeeInputLinks(input.value, hosts).length) pasteTimer = setTimeout(convert, 100);
        }, 0);
    });
    clear.addEventListener('click', () => {
        input.value = '';
        changed();
        input.focus();
    });

    clear.hidden = !input.value;
    loading(false);
    paste.hidden = !navigator.clipboard?.readText;
    paste.addEventListener('click', async () => {
        try {
            const original = input.value;
            const value = (await navigator.clipboard.readText()).trim();
            if (!form.isConnected || input.value !== original) return;
            if (!value) {
                showToast('Chưa có link trong bộ nhớ tạm.', 'warning');
                return;
            }
            input.value = value;
            changed();
            if (shopeeInputLinks(value, hosts).length) convert();
            else input.focus();
        } catch {
            showToast('Bạn có thể nhấn giữ ô nhập để dán link.', 'info');
            input.focus();
        }
    });

    pageLifecycle.signal.addEventListener('abort', () => {
        cancel();
        historyController?.abort();
        historyController = null;
    }, { once: true });

    if (!cashbackDialog) {
        try {
            const resume = sessionStorage.getItem(resumeKey);
            sessionStorage.removeItem(resumeKey);
            if (!hasResult && !input.value && resume && shopeeInputLinks(resume, hosts).length === 1) {
                input.value = resume;
                changed();
                // Generate a new user-attributed link, never reuse a guest affiliate URL.
                convert();
            }
        } catch { /* Storage is optional. */ }
    }

    if (hasResult && result.dataset.historyEnabled === '1' && result.dataset.itemId && historyPanel && !historyPanel.hidden) {
        loadHistory();
    }
}

function initCashbackGuide() {
    const link = document.querySelector('[data-cashback-guide]');
    const dialog = document.querySelector('[data-cashback-guide-dialog]');
    if (!link || typeof dialog?.showModal !== 'function') return;
    link.setAttribute('aria-haspopup', 'dialog');
    link.addEventListener('click', (event) => {
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (!dialog.open) {
            dialog.showModal();
            reveal(dialog);
        }
    });
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close();
    });
    dialog.addEventListener('close', () => {
        if (link.isConnected) link.focus({ preventScroll: true });
    });
}

function initBankPickers(signal = pageLifecycle.signal) {
    document.querySelectorAll('[data-bank-picker]').forEach((picker) => {
        if (picker.dataset.initialized === '1') return;
        picker.dataset.initialized = '1';

        const hiddenInput = picker.querySelector('[data-bank-value]');
        const triggerBtn = picker.querySelector('[data-bank-trigger]');
        const triggerLogo = picker.querySelector('[data-bank-trigger-logo]');
        const triggerText = picker.querySelector('[data-bank-trigger-label]');
        const triggerBin = picker.querySelector('[data-bank-trigger-bin]');
        const panel = picker.querySelector('[data-bank-panel]');
        const searchInput = picker.querySelector('[data-bank-search]');
        const listEl = picker.querySelector('[data-bank-list]');
        const emptyEl = picker.querySelector('[data-bank-empty]');
        const dataScript = picker.querySelector('script[data-banks-json]');

        if (!hiddenInput || !triggerBtn || !panel || !listEl || !dataScript) return;

        let banks = [];
        try {
            banks = JSON.parse(dataScript.textContent || '[]');
        } catch {
            banks = [];
        }

        const initialValue = hiddenInput.value;
        let isOpen = false;
        let filtered = banks;
        let activeIndex = -1;

        function buildBankLogoNode(bank, sizeClass = '') {
            const box = document.createElement('span');
            box.className = sizeClass ? `bank-logo-box ${sizeClass}` : 'bank-logo-box';
            box.style.setProperty('--bank-brand', bank.color || '#ee4d2d');
            box.setAttribute('aria-hidden', 'true');

            const fallback = document.createElement('span');
            fallback.className = 'bank-logo-fallback';
            fallback.textContent = String(bank.code || '').slice(0, 4);

            if (bank.logo) {
                const img = document.createElement('img');
                img.src = bank.logo;
                img.alt = '';
                img.width = 28;
                img.height = 28;
                img.className = 'bank-logo-img';
                img.loading = 'lazy';
                img.decoding = 'async';
                fallback.hidden = true;
                img.addEventListener('error', () => {
                    img.hidden = true;
                    fallback.hidden = false;
                });
                box.append(img, fallback);
            } else {
                box.append(fallback);
            }

            return box;
        }

        function findByCode(code) {
            return banks.find((b) => String(b.code).toUpperCase() === String(code || '').toUpperCase()) || null;
        }

        function syncTrigger(bank) {
            if (!bank) {
                if (triggerLogo) {
                    triggerLogo.classList.add('hidden');
                    triggerLogo.replaceChildren();
                }
                if (triggerText) {
                    triggerText.textContent = picker.dataset.placeholder || 'Chọn ngân hàng nhận tiền...';
                    triggerText.classList.add('text-muted-foreground');
                    triggerText.classList.remove('text-foreground', 'font-medium');
                }
                if (triggerBin) triggerBin.classList.add('hidden');
                return;
            }

            if (triggerLogo) {
                const logoNode = buildBankLogoNode(bank, 'bank-logo-box--sm');
                triggerLogo.style.setProperty('--bank-brand', bank.color || '#ee4d2d');
                triggerLogo.replaceChildren(...logoNode.childNodes);
                triggerLogo.classList.remove('hidden');
            }
            if (triggerText) {
                triggerText.textContent = `${bank.shortName} · ${bank.name}`;
                triggerText.classList.remove('text-muted-foreground');
                triggerText.classList.add('text-foreground', 'font-medium');
            }
            if (triggerBin) {
                triggerBin.textContent = `BIN ${bank.bin}`;
                triggerBin.classList.remove('hidden');
            }
        }

        function highlight() {
            const option = listEl.children[activeIndex];
            listEl.querySelector('[data-active]')?.removeAttribute('data-active');
            if (option && searchInput) {
                option.dataset.active = 'true';
                searchInput.setAttribute('aria-activedescendant', option.id);
            } else {
                searchInput?.removeAttribute('aria-activedescendant');
            }
        }

        function renderOptions() {
            const fragment = document.createDocumentFragment();
            const currentVal = (hiddenInput.value || '').toUpperCase();
            emptyEl?.classList.toggle('hidden', filtered.length > 0);

            filtered.forEach((bank, idx) => {
                const isSelected = String(bank.code).toUpperCase() === currentVal;
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.id = listEl.id + '-option-' + idx;
                btn.tabIndex = -1;
                btn.setAttribute('role', 'option');
                btn.setAttribute('aria-selected', isSelected ? 'true' : 'false');
                btn.dataset.code = bank.code;
                btn.className = [
                    'w-full text-left px-2.5 py-2 rounded-md flex items-center justify-between gap-2.5 transition-colors min-h-[46px]',
                    isSelected ? 'bg-accent text-accent-foreground' : 'text-foreground hover:bg-muted',
                ].join(' ');

                const lead = document.createElement('div');
                lead.className = 'flex items-center gap-2.5 min-w-0';

                const logo = buildBankLogoNode(bank);

                const left = document.createElement('div');
                left.className = 'min-w-0';

                const top = document.createElement('div');
                top.className = 'text-sm font-semibold truncate';
                top.textContent = `${bank.shortName} (${bank.code})`;

                const sub = document.createElement('div');
                sub.className = 'text-xs text-muted-foreground truncate';
                sub.textContent = bank.name;

                left.append(top, sub);
                lead.append(logo, left);

                const binTag = document.createElement('span');
                binTag.className = 'shrink-0 font-mono text-[11px] font-medium px-2 py-0.5 rounded bg-muted text-muted-foreground';
                binTag.textContent = bank.bin;

                btn.append(lead, binTag);
                btn.addEventListener('click', () => selectBank(bank));
                fragment.appendChild(btn);
            });
            listEl.replaceChildren(fragment);
            highlight();
        }

        function selectBank(bank) {
            hiddenInput.value = bank.code;
            hiddenInput.dataset.bankLabel = `${bank.shortName} (${bank.code})`;
            hiddenInput.dataset.bankBin = bank.bin;
            syncTrigger(bank);
            closePanel();
            triggerBtn.focus();
            hiddenInput.dispatchEvent(new Event('change', { bubbles: true }));
        }

        function openPanel() {
            isOpen = true;
            const rect = triggerBtn.getBoundingClientRect();
            const spaceBelow = window.innerHeight - rect.bottom;
            const flipUp = spaceBelow < 320 && rect.top > spaceBelow;
            panel.dataset.placement = flipUp ? 'top' : 'bottom';
            panel.classList.remove('hidden');
            triggerBtn.setAttribute('aria-expanded', 'true');
            searchInput?.setAttribute('aria-expanded', 'true');
            filtered = banks;
            activeIndex = -1;
            if (searchInput) searchInput.value = '';
            renderOptions();
            if (window.innerWidth < 768) {
                picker.scrollIntoView({ behavior: reducedMotion.matches ? 'instant' : 'smooth', block: 'start' });
            }
            requestAnimationFrame(() => searchInput?.focus());
        }

        function closePanel() {
            if (!isOpen) return;
            isOpen = false;
            panel.classList.add('hidden');
            triggerBtn.setAttribute('aria-expanded', 'false');
            searchInput?.setAttribute('aria-expanded', 'false');
            searchInput?.removeAttribute('aria-activedescendant');
        }

        triggerBtn.addEventListener('click', () => {
            if (triggerBtn.disabled) return;
            if (isOpen) closePanel();
            else openPanel();
        });

        searchInput?.addEventListener('input', () => {
            const q = stripVietnameseDiacritics(searchInput.value).toLowerCase().trim();
            if (!q) {
                filtered = banks;
            } else {
                filtered = banks.filter((b) => {
                    const haystack = stripVietnameseDiacritics(`${b.shortName} ${b.name} ${b.code} ${b.bin}`).toLowerCase();
                    return haystack.includes(q);
                });
            }
            activeIndex = filtered.length > 0 ? 0 : -1;
            renderOptions();
        });

        searchInput?.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                if (filtered.length > 0) {
                    activeIndex = (activeIndex + 1) % filtered.length;
                    highlight();
                    listEl.children[activeIndex]?.scrollIntoView({ block: 'nearest' });
                }
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                if (filtered.length > 0) {
                    activeIndex = activeIndex < 0 ? filtered.length - 1 : (activeIndex - 1 + filtered.length) % filtered.length;
                    highlight();
                    listEl.children[activeIndex]?.scrollIntoView({ block: 'nearest' });
                }
            } else if (event.key === 'Enter') {
                event.preventDefault();
                if (activeIndex >= 0 && filtered[activeIndex]) {
                    selectBank(filtered[activeIndex]);
                } else if (filtered.length === 1) {
                    selectBank(filtered[0]);
                }
            } else if (event.key === 'Escape') {
                event.preventDefault();
                closePanel();
                triggerBtn.focus();
            }
        });

        document.addEventListener('click', (event) => {
            if (isOpen && !picker.contains(event.target)) {
                closePanel();
            }
        }, { signal });
        picker.addEventListener('focusout', (event) => {
            if (event.relatedTarget && !picker.contains(event.relatedTarget)) closePanel();
        });
        picker.closest('form')?.addEventListener('reset', () => {
            hiddenInput.value = initialValue;
            const bank = findByCode(initialValue);
            if (bank) {
                hiddenInput.dataset.bankLabel = `${bank.shortName} (${bank.code})`;
                hiddenInput.dataset.bankBin = bank.bin;
            } else {
                delete hiddenInput.dataset.bankLabel;
                delete hiddenInput.dataset.bankBin;
            }
            syncTrigger(bank);
            closePanel();
        }, { signal });

        // Initial trigger state
        const initial = findByCode(hiddenInput.value);
        if (initial) {
            hiddenInput.dataset.bankLabel = `${initial.shortName} (${initial.code})`;
            hiddenInput.dataset.bankBin = initial.bin;
            syncTrigger(initial);
        }
    });
}

/* ============================================================================
   8. IME-Safe ASCII Uppercase Bank Account Name Normalizer
   ============================================================================ */

function initAccountNameInputs() {
    document.querySelectorAll('[data-ascii-uppercase]').forEach((input) => {
        if (input.dataset.asciiInit === '1') return;
        input.dataset.asciiInit = '1';

        let composing = false;

        input.addEventListener('compositionstart', () => {
            composing = true;
        });

        input.addEventListener('compositionend', () => {
            composing = false;
            const pos = input.selectionStart;
            const normalized = stripVietnameseDiacritics(input.value).toUpperCase().replace(/[^A-Z\s]/g, '');
            if (input.value !== normalized) {
                input.value = normalized;
                if (typeof pos === 'number') {
                    input.setSelectionRange(Math.min(pos, normalized.length), Math.min(pos, normalized.length));
                }
            }
        });

        input.addEventListener('input', () => {
            if (composing) return;
            const pos = input.selectionStart;
            const raw = input.value;
            const upper = stripVietnameseDiacritics(raw).toUpperCase().replace(/[^A-Z\s]/g, '');
            if (raw !== upper) {
                input.value = upper;
                if (typeof pos === 'number') {
                    input.setSelectionRange(Math.min(pos, upper.length), Math.min(pos, upper.length));
                }
            }
        });

        input.addEventListener('blur', () => {
            input.value = normalizeBankAccountName(input.value);
        });
    });
}

/* ============================================================================
   9. Withdrawal Form + Live Summary + Confirmation Modal
   ============================================================================ */

const walletScrolls = new Map();
let walletViewUrl = '';
function rememberWalletScroll() {
    if (!document.querySelector('[data-wallet-root]') || !walletViewUrl) return;
    walletScrolls.delete(walletViewUrl);
    walletScrolls.set(walletViewUrl, window.scrollY);
    while (walletScrolls.size > 12) walletScrolls.delete(walletScrolls.keys().next().value);
}
function syncWalletBalance() {
    const data = document.querySelector('[data-wallet-content]');
    if (!data) return;
    const amount = Number(data.dataset.walletBalance);
    if (!Number.isSafeInteger(amount)) return;
    for (const link of document.querySelectorAll('.header-balance,.site-menu-balance')) {
        const span = link.querySelector('span');
        if (span) span.textContent = formatVnd(amount);
        link.setAttribute('aria-label','Số dư khả dụng '+amount.toLocaleString('vi-VN')+' đồng');
    }
    for (const balance of document.querySelectorAll('[data-account-balance]')) balance.textContent = formatVnd(amount);
}
const withdrawalMoney = new Intl.NumberFormat('vi-VN');
const withdrawalCurrency = value => withdrawalMoney.format(value) + 'đ';
const googleVerification = typeof BroadcastChannel === 'function' ? new BroadcastChannel('customer-google-verification') : null;

function announceGoogleVerification() {
    const result = document.querySelector('[data-google-verification]');
    if (!result) return;
    googleVerification?.postMessage({ scope: result.dataset.googleVerification, verified: result.dataset.verified === 'true' });
    result.querySelector('[data-close-verification]').addEventListener('click', () => window.close());
}

googleVerification?.addEventListener('message', ({ data }) => {
    if (data?.scope === 'withdrawal') {
        document.querySelector('[data-withdrawal]')?.dispatchEvent(new CustomEvent('withdrawal:google', { detail: data.verified }));
    }
    if (data?.scope === 'bank' && document.querySelector('[data-bank-google]')) {
        if (data.verified) location.reload();
        else document.querySelector('[data-bank-google-status]').textContent = 'Chưa xác minh được Google. Bạn có thể thử lại.';
    }
});
document.addEventListener('visibilitychange', () => {
    if (!document.hidden) document.querySelector('[data-withdrawal]')?.dispatchEvent(new Event('withdrawal:visible'));
});

async function openGoogleVerification(form, data) {
    const popup = window.open('about:blank', '_blank');
    if (!popup) throw new Error('Cho phép mở tab mới để xác minh Google.');
    popup.opener = null;
    popup.document.title = 'Xác minh Google';
    popup.document.body.textContent = 'Đang mở Google…';
    const button = form.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
        const result = await postWallet(form.action, data);
        const redirect = new URL(result.redirect);
        if (redirect.origin !== location.origin || popup.closed) throw new Error('Chưa mở được trang xác minh Google.');
        popup.location.replace(redirect.href);
    } catch (error) {
        popup.close();
        throw error;
    } finally {
        button.disabled = false;
    }
}

async function postWallet(url, data) {
    const response = await fetch(url, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(30000),
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
        body: JSON.stringify(data),
    });
    const payload = await response.json().catch(() => ({}));
    if (payload && typeof payload === 'object') payload._serverNowMs = responseServerNowMs(response);
    if (!response.ok) {
        const status = response.status;
        const message = status === 401 || status === 419
            ? 'Phiên đăng nhập đã hết hạn. Vui lòng tải lại trang và thử lại.'
            : status === 429
                ? 'Bạn thao tác quá nhanh. Vui lòng đợi một lát rồi thử lại.'
                : status >= 500
                    ? 'Hệ thống đang bận. Vui lòng thử lại sau ít phút.'
                    : Object.values(payload.errors || {}).flat()[0] || payload.message || 'Không xử lý được yêu cầu.';
        const error = new Error(message);
        error.status = status;
        error.reload = status === 401 || status === 419;
        throw error;
    }

    return payload;
}

function initWithdrawalRecovery(root, { onChange = () => {}, onMissing = () => false } = {}) {
    const storageKey = 'wallet-request:' + root.dataset.userId;
    const notice = root.querySelector('[data-wallet-recovery]');
    const message = root.querySelector('[data-wallet-recovery-text]');
    const checkButton = root.querySelector('[data-wallet-check]');
    let pending = null;
    try {
        const saved = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
        if (typeof saved?.key === 'string' && Number.isFinite(saved.expires)) pending = saved;
    } catch { /* Continue in memory when storage is unavailable. */ }
    notice.hidden = !pending;

    function remember(value) {
        pending = value;
        try {
            if (value) sessionStorage.setItem(storageKey, JSON.stringify(value));
            else sessionStorage.removeItem(storageKey);
        } catch { /* Continue in memory when storage is unavailable. */ }
        notice.hidden = !pending;
        onChange();
    }

    async function check() {
        if (!pending || checkButton.disabled) return;
        checkButton.disabled = true;
        try {
            const result = await postWallet(root.dataset.statusUrl, { key: pending.key });
            if (result.found) {
                remember(null);
                if (location.href !== result.url) location.assign(result.url);
            } else if (Date.now() >= (pending.expires + 60) * 1000) {
                remember(null);
                message.textContent = 'Lệnh trước đã hết hạn. Bạn có thể tạo lệnh mới.';
                notice.hidden = false;
                checkButton.hidden = true;
            } else if (onMissing(pending)) {
                message.textContent = 'Chưa tìm thấy lệnh. Bạn có thể gửi lại đúng lệnh đang xem.';
            } else {
                message.textContent = 'Chưa thấy lệnh trong lịch sử. Hãy kiểm tra lại sau khi thời hạn xác nhận kết thúc.';
            }
        } catch (error) {
            if (error?.reload) showErrorWithReload(message, error.message);
            else message.textContent = 'Chưa kiểm tra được trạng thái. Vui lòng thử lại.';
        } finally {
            checkButton.disabled = false;
        }
    }

    checkButton.addEventListener('click', check);
    if (pending) void check();

    return {
        remember,
        get pending() { return pending; },
        show() {
            notice.hidden = false;
            checkButton.hidden = false;
            message.textContent = 'Chưa xác định được kết quả. Kiểm tra trạng thái trước khi tạo lệnh mới.';
        },
    };
}

function initWalletHistory() {
    const root = document.querySelector('[data-wallet-root]');
    if (!root) { walletViewUrl = ''; return; }
    walletViewUrl = location.href;
    const detail = root.querySelector('[data-wallet-detail-dialog]');
    const detailBody = root.querySelector('[data-wallet-detail-body]');
    const detailTitle = detail?.querySelector('[data-wallet-detail-title], #wallet-detail-title');
    let detailRequest;
    let detailTrigger;
    syncWalletBalance();
    function closeDetail() {
        detailRequest?.abort();
        detailRequest = null;
        if (detail?.open) detail.close();
    }
    root.addEventListener('wallet:changing', closeDetail);
    pageLifecycle.signal.addEventListener('abort', closeDetail, { once: true });
    detail?.addEventListener('click', (event) => {
        if (event.target === detail) detail.close();
    });
    function filter(form){
        const url=new URL(form.action);
        for(const [key,value] of new FormData(form)){const str=String(value).trim();if(str && !(str==='all'&&key!=='q'))url.searchParams.set(key,str);}
        loadAjaxContainer('wallet',url.href,{syncUrl:true});
    }
    root.addEventListener('submit',event=>{if(event.target.matches('[data-wallet-filter]')){event.preventDefault();filter(event.target);}});
    root.addEventListener('change',event=>{
        if(!event.target.matches('[data-wallet-filter] select'))return;
        const form=event.target.form;
        if(event.target.name==='range'){
            const dates=form.querySelector('.order-date-fields');dates.hidden=event.target.value!=='custom';dates.querySelectorAll('input').forEach(n=>n.disabled=dates.hidden);if(!dates.hidden)return;
        }
        filter(form);
    });
    async function openDetail(trigger){
        detailTrigger=trigger;detailRequest?.abort();
        const detailUrl = trigger.dataset.walletDetail;
        const variantType = detailUrl.includes('/withdrawals/') ? 'wallet-withdrawal-detail' : 'wallet-transaction-detail';
        if (detailTitle) detailTitle.textContent = variantType === 'wallet-withdrawal-detail' ? 'Chi tiết yêu cầu rút tiền' : 'Chi tiết giao dịch';
        if(!detail.open)detail.showModal();
        detailBody.replaceChildren();
        detailBody.setAttribute('aria-busy','true');
        const status = document.createElement('p');
        status.className = 'sr-only';
        status.setAttribute('role', 'status');
        status.textContent = 'Đang tải chi tiết…';
        const controller=new AbortController();detailRequest=controller;
        const skeleton = cloneVariantDetail(variantType, '.wallet-detail-content');
        if (skeleton) detailBody.replaceChildren(status, skeleton);
        else { status.className = 'field-hint'; detailBody.replaceChildren(status); }
        const skeletonShownAt = performance.now();
        try{
            const response=await fetch(detailUrl,{cache:'no-store',signal:controller.signal,headers:{Accept:'text/html','X-Requested-With':'XMLHttpRequest'}});
            if(handleExpiredSession(response))return;
            if(!response.ok)throw new Error('detail');
            const template=document.createElement('template');template.innerHTML=await response.text();
            const content=template.content.querySelector('.wallet-detail-content');
            if(!content)throw new Error('detail');
            await waitMinSkeleton(skeletonShownAt, controller.signal);
            if(detailRequest===controller&&!controller.signal.aborted&&detail.open){
                const heading = content.dataset.detailHeading || content.querySelector('[data-detail-heading]')?.dataset.detailHeading;
                if (detailTitle && heading) detailTitle.textContent = heading;
                detailBody.replaceChildren(content);
                reveal(content);
            }
        }catch{
            if(controller.signal.aborted)return;
            detailBody.textContent='Chưa tải được chi tiết. ';
            const retry=document.createElement('button');retry.className='btn btn-secondary';retry.textContent='Thử lại';retry.addEventListener('click',()=>openDetail(trigger));detailBody.append(retry);
        }finally{
            if(detailRequest===controller){detailRequest=null;detailBody.removeAttribute('aria-busy');}
        }
    }
    root.addEventListener('click',event=>{
        if(event.target.closest('[data-wallet-detail-close]')){detail.close();return;}
        if(event.target.closest('[data-wallet-refresh]')){loadAjaxContainer('wallet',location.href,{syncUrl:false});return;}
        const trigger=event.target.closest('[data-wallet-detail]');if(trigger){openDetail(trigger);return;}
        const reveal=event.target.closest('[data-wallet-reveal]');if(reveal){const shown=reveal.getAttribute('aria-expanded')==='true';reveal.setAttribute('aria-expanded',String(!shown));reveal.textContent=shown?'Hiện':'Ẩn';reveal.setAttribute('aria-label',shown?'Hiện số tài khoản':'Ẩn số tài khoản');reveal.parentElement.querySelector('[data-wallet-masked]').hidden=!shown;reveal.parentElement.querySelector('[data-wallet-unmasked]').hidden=shown;}
    });
    initWithdrawalRecovery(root);
    detail.addEventListener('close', () => {
        detailRequest?.abort();
        detailRequest = null;
        if (detailTrigger?.isConnected) detailTrigger.focus({ preventScroll: true });
        detailTrigger = null;
    });
}

function initWalletDetailPage() {
    const root = document.querySelector('[data-wallet-detail-page]');
    if (!root) return;
    root.addEventListener('click', (event) => {
        const revealBtn = event.target.closest('[data-wallet-reveal]');
        if (!revealBtn) return;
        const shown = revealBtn.getAttribute('aria-expanded') === 'true';
        revealBtn.setAttribute('aria-expanded', String(!shown));
        revealBtn.textContent = shown ? 'Hiện' : 'Ẩn';
        revealBtn.setAttribute('aria-label', shown ? 'Hiện số tài khoản' : 'Ẩn số tài khoản');
        revealBtn.parentElement.querySelector('[data-wallet-masked]').hidden = !shown;
        revealBtn.parentElement.querySelector('[data-wallet-unmasked]').hidden = shown;
    });
}


function initWithdrawalFlow() {
    const root = document.querySelector('[data-withdrawal]');
    if (!root) return;
    const form = root.querySelector('#withdrawForm');
    if (!form) { initWithdrawalRecovery(root); return; }

    const review = root.querySelector('[data-withdrawal-review]');
    const googleForm = root.querySelector('[data-withdrawal-google]');
    const otpForm = root.querySelector('[data-withdrawal-otp]');
    const otpInput = root.querySelector('#withdrawOtp');
    const otpStatus = root.querySelector('[data-otp-status]');
    const googleStatus = root.querySelector('[data-google-status]');
    const sendCode = root.querySelector('[data-send-otp]');
    const confirm = root.querySelector('#confirmWithdrawSubmitBtn');
    const preview = root.querySelector('#openWithdrawConfirmBtn');
    const edit = root.querySelector('[data-edit-withdrawal]');
    const amount = root.querySelector('#withdrawAmount');
    const amountError = root.querySelector('[data-amount-error]');
    const previewError = root.querySelector('[data-preview-error]');
    const confirmError = root.querySelector('[data-confirm-error]');
    const countdownEl = root.querySelector('[data-withdraw-countdown]');
    const methods = [...root.querySelectorAll('[data-method-option]')];
    const minimum = Number(form.dataset.minVnd);
    const available = Number(form.dataset.availableVnd);
    const fee = Number(form.dataset.feeVnd);
    let draft;
    let draftDeadline = null;
    let otpDeadline = null;
    let method;
    let verified = false;
    let checkingGoogle = false;
    let googleStarted = false;
    let otpSentFor;
    let busy = false;
    let codeBusy = false;
    let resendAt = 0;
    let resendTimer;
    let expiryTimer;
    let retrySameRequest = false;
    pageLifecycle.signal.addEventListener('abort', () => {
        clearTimeout(resendTimer);
        clearTimeout(expiryTimer);
    }, { once: true });
    const recovery = initWithdrawalRecovery(root, {
        onChange() {
            if (!recovery.pending) retrySameRequest = false;
            syncControls();
        },
        onMissing(pending) {
            retrySameRequest = draft?.key === pending.key && draftDeadline !== null && Date.now() < draftDeadline;
            syncControls();

            return retrySameRequest;
        },
    });

    function message(element, value = '') {
        element.textContent = value;
        element.hidden = !value;
    }

    function moneySummary(net, balance, currentFee = fee) {
        root.querySelector('[data-summary="net"]').textContent = net === null ? '—' : withdrawalCurrency(net);
        root.querySelector('[data-summary="balance_after"]').textContent = balance === null ? '—' : withdrawalCurrency(balance);
        root.querySelector('[data-summary="fee"]').textContent = withdrawalCurrency(currentFee);
    }

    function valueOfAmount() {
        return Number(amount.value.replaceAll('.', ''));
    }

    function validAmount(value) {
        return Number.isSafeInteger(value) && value >= minimum && value <= available;
    }

    function syncAmount() {
        const value = valueOfAmount();
        const valid = validAmount(value);
        moneySummary(valid ? value - fee : null, valid ? available - value : null);
    }

    function activeDeadline() {
        if (!draft) return null;
        if (method !== 'google' && otpDeadline !== null) {
            return draftDeadline === null ? otpDeadline : Math.min(draftDeadline, otpDeadline);
        }
        return draftDeadline;
    }

    function confirmationExpired() {
        return Boolean(draft)
            && (draftDeadline === null || !Number.isFinite(draftDeadline) || Date.now() >= draftDeadline);
    }

    function otpExpired() {
        return method !== 'google' && otpDeadline !== null
            && (!Number.isFinite(otpDeadline) || Date.now() >= otpDeadline);
    }

    function expiredMessage() {
        return otpExpired() && !confirmationExpired()
            ? 'Mã xác thực đã hết hạn. Gửi lại mã để tiếp tục.'
            : 'Phiên xác nhận đã hết hạn. Chọn Chỉnh sửa để kiểm tra lại lệnh.';
    }

    function syncControls() {
        const locked = busy || Boolean(recovery.pending);
        const confirmationLocked = confirmationExpired();
        const codeExpired = otpExpired();
        preview.disabled = locked;
        edit.disabled = locked;
        googleForm.querySelector('button').disabled = locked || verified || confirmationLocked;
        otpInput.disabled = locked || confirmationLocked || codeExpired;
        sendCode.disabled = locked || codeBusy || confirmationLocked || Date.now() < resendAt;
        for (const option of methods) option.querySelector('input').disabled = locked || confirmationLocked;
        confirm.disabled = busy || (Boolean(recovery.pending) && !retrySameRequest) || !draft || confirmationLocked || codeExpired
            || (method === 'google' ? !verified : !(otpSentFor === method && /^[0-9]{6}$/.test(otpInput.value)));
        confirm.textContent = busy ? 'Đang gửi…' : retrySameRequest ? 'Gửi lại lệnh này' : 'Xác nhận rút';
    }

    function showMethod(value) {
        method = value;
        googleForm.hidden = value !== 'google';
        otpForm.hidden = !value || value === 'google';
        otpInput.value = '';
        otpStatus.textContent = otpSentFor === value ? 'Nhập mã đã gửi.' : '';
        message(confirmError);
        tickExpiry();
        syncControls();
    }

    function tickResend() {
        clearTimeout(resendTimer);
        if (!root.isConnected || !draft) return;
        const seconds = Math.max(0, Math.ceil((resendAt - Date.now()) / 1000));
        sendCode.disabled = codeBusy || Boolean(recovery.pending) || confirmationExpired() || seconds > 0;
        sendCode.textContent = seconds ? 'Gửi lại sau ' + seconds + ' giây' : 'Gửi mã';
        if (seconds) resendTimer = setTimeout(tickResend, 1000);
    }

    function tickExpiry() {
        clearTimeout(expiryTimer);
        if (!countdownEl) return;
        const deadline = activeDeadline();
        if (!root.isConnected || !draft || deadline === null || !Number.isFinite(deadline)) {
            countdownEl.hidden = true;
            countdownEl.textContent = '';
            delete countdownEl.dataset.expired;
            return;
        }
        const left = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
        countdownEl.hidden = false;
        if (left <= 0) {
            countdownEl.textContent = expiredMessage();
            countdownEl.dataset.expired = 'true';
            syncControls();
            if (!confirmationExpired() && draftDeadline !== null && Number.isFinite(draftDeadline)) {
                expiryTimer = setTimeout(tickExpiry, Math.max(0, draftDeadline - Date.now()) + 50);
            }
            return;
        }
        delete countdownEl.dataset.expired;
        const mins = Math.floor(left / 60);
        const secs = String(left % 60).padStart(2, '0');
        countdownEl.textContent = `Phiên xác nhận còn hiệu lực ${mins}:${secs}`;
        expiryTimer = setTimeout(tickExpiry, 1000);
    }

    amount.addEventListener('input', () => {
        const cursor = amount.selectionStart ?? amount.value.length;
        const leftDigits = amount.value.slice(0, cursor).replace(/[^0-9]/g, '').length;
        const digits = amount.value.replace(/[^0-9]/g, '').replace(/^0+(?=[0-9])/, '');
        amount.value = digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        let position = 0;
        let count = 0;
        while (position < amount.value.length && count < leftDigits) {
            if (amount.value[position++] !== '.') count++;
        }
        amount.setSelectionRange(position, position);
        amount.removeAttribute('aria-invalid');
        message(amountError);
        message(previewError);
        syncAmount();
    });
    amount.addEventListener('paste', event => {
        const pasted = event.clipboardData?.getData('text').trim();
        if (pasted && !/^(?:\d+|\d{1,3}(?:[.,\s]\d{3})+)(?:\s*(?:₫|đ|VNĐ))?$/iu.test(pasted)) {
            event.preventDefault();
            amount.setAttribute('aria-invalid', 'true');
            message(amountError, 'Nhập số tiền nguyên theo đơn vị đồng.');
        }
    });
    root.querySelectorAll('[data-fill-amount]').forEach(button => button.addEventListener('click', () => {
        amount.value = withdrawalMoney.format(Number(button.dataset.fillAmount));
        message(amountError);
        message(previewError);
        amount.removeAttribute('aria-invalid');
        syncAmount();
        amount.focus();
    }));

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || recovery.pending) return;
        const value = valueOfAmount();
        if (!validAmount(value)) {
            const detailMsg = !Number.isSafeInteger(value) || value <= 0
                ? 'Vui lòng nhập số tiền cần rút.'
                : value < minimum
                    ? `Số tiền rút tối thiểu là ${withdrawalCurrency(minimum)}.`
                    : `Số tiền vượt quá số dư khả dụng (${withdrawalCurrency(available)}).`;
            message(amountError, detailMsg);
            amount.setAttribute('aria-invalid', 'true');
            amount.focus();
            return;
        }
        busy = true;
        syncControls();
        message(previewError);
        try {
            draft = await postWallet(root.dataset.previewUrl, { amount_vnd: value });
            draftDeadline = resolveServerDeadlineMs(draft, 'expires');
            otpDeadline = null;
            for (const field of root.querySelectorAll('[data-review]')) {
                const key = field.dataset.review;
                field.textContent = key === 'amount' ? withdrawalCurrency(draft.amount) : draft[key];
            }
            moneySummary(draft.net, draft.balance_after, draft.fee);
            googleForm.elements.confirmation.value = draft.token;
            const preferred = draft.methods[0];
            for (const option of methods) {
                option.hidden = !draft.methods.includes(option.dataset.methodOption);
                option.querySelector('input').checked = preferred === option.dataset.methodOption;
            }
            form.hidden = true;
            review.hidden = false;
            googleStatus.textContent = '';
            showMethod(preferred);
            tickResend();
            tickExpiry();
            review.querySelector('[data-review-heading]').focus();
        } catch (error) {
            if (error.reload) showErrorWithReload(previewError, error.message);
            else message(previewError, error.message || 'Không kiểm tra được lệnh rút.');
        } finally {
            busy = false;
            syncControls();
        }
    });

    edit.addEventListener('click', () => {
        draft = null;
        draftDeadline = null;
        otpDeadline = null;
        verified = false;
        googleStarted = false;
        otpSentFor = null;
        clearTimeout(resendTimer);
        clearTimeout(expiryTimer);
        tickExpiry();
        review.hidden = true;
        form.hidden = false;
        syncAmount();
        amount.focus();
    });

    for (const option of methods) {
        const input = option.querySelector('input');
        input.addEventListener('change', () => showMethod(input.value));
    }

    function draftIsCurrent() {
        if (draft && !confirmationExpired()) return true;
        message(confirmError, draft ? expiredMessage() : 'Xác nhận đã hết hạn. Chọn Chỉnh sửa để kiểm tra lại lệnh.');
        return false;
    }

    googleForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (!draftIsCurrent() || busy || recovery.pending) return;
        const key = draft.key;
        googleStarted = true;
        googleStatus.textContent = 'Hoàn tất xác minh trong tab Google rồi quay lại đây.';
        try {
            await openGoogleVerification(googleForm, { confirmation: draft.token });
        } catch (error) {
            if (key !== draft?.key) return;
            googleStarted = false;
            if (error.reload) showErrorWithReload(googleStatus, error.message);
            else googleStatus.textContent = error.message;
        }
    });

    async function readGoogleStatus() {
        if (!googleStarted || !draft || checkingGoogle || verified) return;
        const key = draft.key;
        checkingGoogle = true;
        try {
            const response = await fetch(root.dataset.googleStatusUrl.replace('KEY', key), {
                credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' },
            });
            if (!response.ok || key !== draft?.key) return;
            const status = await response.json();
            if (key !== draft?.key) return;
            if (status.csrf) {
                const meta = document.querySelector('meta[name="csrf-token"]');
                if (meta) meta.content = status.csrf;
                for (const token of document.querySelectorAll('input[name="_token"]')) token.value = status.csrf;
            }
            verified = status.verified;
            if (verified) googleStatus.textContent = 'Đã xác minh Google. Bạn có thể xác nhận lệnh rút.';
            syncControls();
        } catch {
            googleStatus.textContent = 'Chưa nhận được kết quả. Quay lại tab này sau khi xác minh.';
        } finally {
            checkingGoogle = false;
        }
    }

    root.addEventListener('withdrawal:visible', readGoogleStatus);
    root.addEventListener('withdrawal:google', ({ detail }) => {
        if (!detail && googleStarted && !verified) googleStatus.textContent = 'Chưa xác minh được Google. Hãy chọn đúng tài khoản đã liên kết và thử lại.';
        void readGoogleStatus();
    });

    sendCode.addEventListener('click', async () => {
        if (!draftIsCurrent() || codeBusy || recovery.pending || Date.now() < resendAt) return;
        const selected = method;
        const key = draft.key;
        codeBusy = true;
        tickResend();
        message(confirmError);
        try {
            const result = await postWallet(root.dataset.otpUrl, { confirmation: draft.token, method: selected });
            resendAt = Date.now() + result.resend_after * 1000;
            if (key !== draft?.key) return;
            otpSentFor = selected;
            otpDeadline = resolveServerDeadlineMs(result, 'expires_at');
            tickExpiry();
            if (method === selected) {
                otpStatus.textContent = 'Mã đã gửi đến ' + result.masked_destination + '.';
                otpInput.focus();
            }
        } catch (error) {
            if (key === draft?.key) {
                if (error.reload) showErrorWithReload(confirmError, error.message);
                else message(confirmError, error.message || 'Chưa gửi được mã.');
            }
        } finally {
            codeBusy = false;
            tickResend();
            syncControls();
        }
    });

    otpInput.addEventListener('input', () => {
        otpInput.value = otpInput.value.replace(/[^0-9]/g, '');
        syncControls();
    });
    otpForm.addEventListener('submit', event => {
        event.preventDefault();
        confirm.click();
    });
    confirm.addEventListener('click', async () => {
        if (busy || (recovery.pending && !retrySameRequest) || !draftIsCurrent()) return;
        if (method !== 'google' && (otpExpired() || otpSentFor !== method)) {
            syncControls();
            return;
        }
        retrySameRequest = false;
        busy = true;
        recovery.remember({ key: draft.key, expires: draftDeadline !== null ? Math.ceil(draftDeadline / 1000) : draft.expires });
        syncControls();
        message(confirmError);
        try {
            const result = await postWallet(root.dataset.submitUrl, { confirmation: draft.token, method, otp: method === 'google' ? null : otpInput.value });
            recovery.remember(null);
            location.assign(result.url);
        } catch (error) {
            if (error.status && error.status < 500) {
                recovery.remember(null);
                if (error.reload) showErrorWithReload(confirmError, error.message);
                else message(confirmError, error.message);
            } else {
                recovery.show();
            }
        } finally {
            busy = false;
            syncControls();
        }
    });

    syncControls();
}

/* ============================================================================
   10. Bootstrap
   ============================================================================ */

window.AppUI = {
    progress: NavProgress,
    toast: showToast,
    copy: copyToClipboard,
    loadAjax: loadAjaxContainer,
    formatVnd,
};

function initDealsWorkspace() {
    const container = document.querySelector('[data-deals-root]');
    if (!container) return;
    dealsViewUrl = location.href;
    enhanceDeals();
    container.addEventListener('error', (event) => {
        if (!event.target.matches?.('.sp-card-img')) return;
        event.target.hidden = true;
        event.target.nextElementSibling?.removeAttribute('hidden');
    }, true);
    const filterDialog = container.querySelector('[data-deals-filter-dialog]');
    const preview = container.querySelector('[data-deals-preview-dialog]');
    let filterHome = null;
    let filterForm = null;
    let historyRequest = null;
    let moreRequest = null;
    const supportsAutoPagination = typeof IntersectionObserver === 'function';
    let autoPagination = null;
    if (supportsAutoPagination) container.setAttribute('data-auto-pagination', '');
    function observeMore() {
        autoPagination?.disconnect();
        autoPagination = null;
        const link = container.querySelector('[data-deals-auto]:not([data-deals-retry])');
        const pager = link?.closest('[data-ajax-pagination]');
        if (!supportsAutoPagination || !pager || moreRequest || ajaxControllers.has('deals')) return;
        const observer = new IntersectionObserver(entries => {
            if (autoPagination !== observer || moreRequest || ajaxControllers.has('deals')) return;
            if (entries.some(entry => entry.isIntersecting) && link.isConnected) {
                observer.disconnect();
                loadMore(link);
            }
        }, { root: null, rootMargin: '0px 0px 400px 0px' });
        autoPagination = observer;
        observer.observe(pager);
    }
    container.addEventListener('deals:rendered', observeMore);
    let activePreview = null;
    let previewDays = 90;
    let filterTrigger = null;
    let previewTrigger = null;
    let emptyAutoLoads = 0;
    const historyCache = new Map();
    const panel = (name) => preview?.querySelector('[data-preview-' + name + ']');
    const restoreFilterForm = () => {
        if (filterForm && filterHome?.isConnected) filterHome.append(filterForm);
        filterForm = null;
        filterHome = null;
    };
    const closeFilter = () => {
        restoreFilterForm();
        if (filterDialog?.open) filterDialog.close();
    };
    const closePreview = () => {
        historyRequest?.abort();
        historyRequest = null;
        activePreview = null;
        if (preview?.open) preview.close();
    };
    filterDialog?.addEventListener('click', (event) => {
        if (event.target === filterDialog) closeFilter();
    });
    preview?.addEventListener('click', (event) => {
        if (event.target === preview) closePreview();
    });
    filterDialog?.addEventListener('close', () => {
        restoreFilterForm();
        const target = filterTrigger;
        filterTrigger = null;
        if (target?.isConnected) target.focus({ preventScroll: true });
    });
    preview?.addEventListener('close', () => {
        historyRequest?.abort();
        historyRequest = null;
        activePreview = null;
        panel('image')?.remove();
        const placeholderEl = panel('placeholder');
        if (placeholderEl) placeholderEl.hidden = false;
        const copyStatus = panel('copy-status');
        if (copyStatus) { copyStatus.hidden = true; copyStatus.textContent = ''; }
        const target = previewTrigger;
        previewTrigger = null;
        if (target?.isConnected) target.focus({ preventScroll: true });
    });
    const desktop = window.matchMedia('(min-width: 1280px)');
    const onResize = () => {
        if (desktop.matches) closeFilter();
        const disclosure = container.querySelector('.sp-filter-disclosure');
        if (desktop.matches && disclosure) disclosure.open = true;
    };
    desktop.addEventListener('change', onResize);
    function cancelMore() {
        autoPagination?.disconnect();
        autoPagination = null;
        moreRequest?.abort();
        container.querySelector('[data-deals-results][data-deals-loading-more]')?.removeAttribute('data-deals-loading-more');
        moreRequest = null;
        container.querySelectorAll('[data-deals-more-loading]').forEach((element) => element.remove());
        const link = container.querySelector('[data-deals-more][aria-disabled="true"]');
        if (link) {
            link.removeAttribute('aria-disabled');
            link.textContent = link.dataset.moreLabel || 'Xem thêm';
        }
    }
    container.addEventListener('deals:changing', () => {
        emptyAutoLoads = 0;
        closeFilter();
        closePreview();
        cancelMore();
    });
    pageLifecycle.signal.addEventListener('abort', () => {
        closeFilter();
        closePreview();
        cancelMore();
        desktop.removeEventListener('change', onResize);
        container.removeEventListener('deals:rendered', observeMore);
    }, { once: true });
    observeMore();

    container.addEventListener('submit', (event) => {
        const form = event.target.closest('.sp-search-bar, .sp-price-form');
        if (!form) return;
        event.preventDefault();
        const url = new URL(form.action, window.location.origin);
        const fd = new FormData(form);
        for (const [k, v] of fd.entries()) {
            const val = String(v).trim();
            if (val !== '' && !(k === 'sort' && val === '1')) url.searchParams.set(k, val);
        }
        closeFilter();
        loadAjaxContainer('deals', url.toString(), { syncUrl: true });
    });

    container.addEventListener('change', (event) => {
        const select = event.target.closest('[data-deals-sort-select]');
        if (select?.value) loadAjaxContainer('deals', select.value, { syncUrl: true });
    });

    async function loadPreviewHistory() {
        historyRequest?.abort();
        historyRequest = null;
        const item = activePreview?.itemId;
        const loading = panel('loading');
        const feedback = panel('feedback');
        const content = panel('history');
        if (!item || !preview?.open) {
            loading.hidden = true;
            content.hidden = true;
            feedback.hidden = false;
            feedback.textContent = 'Chưa có mã sản phẩm để tải lịch sử giá.';
            return;
        }
        const key = item + ':' + previewDays;
        loading.hidden = false;
        content.hidden = true;
        feedback.hidden = true;
        const request = new AbortController();
        historyRequest = request;
        try {
            let data = historyCache.get(key);
            const url = new URL(preview.dataset.historyUrl.replace('__ITEM__', encodeURIComponent(item)), location.origin);
            url.searchParams.set('days', String(previewDays));
            const [{ renderHistoryView }, response] = await Promise.all([
                import('./price-history-chart'),
                data ? null : fetch(url, { signal: request.signal, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }),
            ]);
            if (historyRequest !== request) return;
            if (response) {
                if (!response.ok) throw new Error('history');
                data = await response.json();
                if (historyRequest !== request) return;
                if (!data.ok) throw new Error('history');
                historyCache.set(key, data);
                if (historyCache.size > 24) historyCache.delete(historyCache.keys().next().value);
            }
            const rendered = renderHistoryView({ kpisEl: panel('kpis'), readoutEl: panel('readout'), chartHostEl: panel('chart'), footnoteEl: panel('footnote') }, data, 'price');
            loading.hidden = true;
            content.hidden = !rendered;
            feedback.hidden = rendered;
            feedback.textContent = rendered ? '' : 'Chưa có dữ liệu lịch sử giá trong khoảng thời gian này.';
        } catch {
            if (historyRequest !== request || request.signal.aborted) return;
            loading.hidden = true;
            feedback.hidden = false;
            feedback.textContent = 'Không thể tải lịch sử giá. Hãy chọn lại khoảng thời gian để thử lại.';
        } finally {
            request.abort();
            if (historyRequest === request) historyRequest = null;
        }
    }

    function openPreview(button) {
        if (!preview || preview.open) return;
        previewTrigger = button;
        activePreview = button.dataset;
        previewDays = 90;
        const copyStatus = panel('copy-status');
        if (copyStatus) { copyStatus.hidden = true; copyStatus.textContent = ''; }
        for (const range of preview.querySelectorAll('[data-preview-days]')) range.setAttribute('aria-pressed', String(range.dataset.previewDays === '90'));
        panel('name').textContent = activePreview.name;
        panel('shop').textContent = activePreview.shop || 'Sàn';
        panel('price').textContent = Number(activePreview.price) > 0 ? formatVnd(activePreview.price) : 'Chưa có thông tin giá';
        panel('cashback').textContent = activePreview.cashback != null && activePreview.cashback !== '' ? 'Hoàn ~' + formatVnd(activePreview.cashback) : 'Hoàn tiền chưa xác định';
        if (activePreview.cashbackRate != null && activePreview.cashbackRate !== '') panel('cashback').textContent += ' (' + Number(activePreview.cashbackRate).toLocaleString('vi-VN', { maximumFractionDigits: 2 }) + '%)';
        panel('metrics').textContent = [Number(activePreview.rating) > 0 ? '★ ' + activePreview.rating : '', activePreview.sales ? 'Đã bán ' + activePreview.sales : ''].filter(Boolean).join(' · ');
        panel('commission').hidden = !activePreview.commission;
        panel('commission').textContent = activePreview.commission ? 'Hoa hồng gốc: ' + activePreview.commission : '';
        const media = panel('media');
        let image = panel('image');
        if (activePreview.image && media) {
            if (!image) {
                image = document.createElement('img');
                image.setAttribute('data-preview-image', '');
                image.width = 136;
                image.height = 136;
                image.decoding = 'async';
                image.addEventListener('error', () => {
                    image.remove();
                    panel('placeholder').hidden = false;
                });
                media.prepend(image);
            }
            image.alt = activePreview.name || 'Ảnh sản phẩm';
            image.src = activePreview.image;
            image.hidden = false;
            panel('placeholder').hidden = true;
        } else {
            image?.remove();
            panel('placeholder').hidden = false;
        }
        const publicPrice = panel('public-price');
        if (publicPrice) {
            publicPrice.hidden = !activePreview.publicPrice;
            if (activePreview.publicPrice) publicPrice.href = activePreview.publicPrice;
            else publicPrice.removeAttribute('href');
        }
        const actions = panel('actions');
        actions.hidden = !activePreview.go;
        actions.querySelector('[data-deal-go]').href = activePreview.go || '#';
        actions.querySelector('[data-deal-copy-go]').dataset.dealCopyGo = activePreview.go || '';
        preview.showModal();
        preview.scrollTop = 0;
        loadPreviewHistory();
    }

    async function loadMore(link) {
        if (moreRequest || link.getAttribute('aria-disabled') === 'true') return;
        const region = link.closest('[data-deals-results]');
        const pager = link.closest('[data-ajax-pagination]');
        if (!region || !pager) return;
        const request = new AbortController();
        moreRequest = request;
        const target = new URL(link.href);
        target.searchParams.set('partial', '1');
        const tab = target.searchParams.get('tab') || 'products';
        const kind = tab === 'shops' && !target.searchParams.get('shop_id') ? 'shops' : tab === 'campaigns' ? 'campaigns' : 'products';
        const gridSelector = { products: '.sp-grid', campaigns: '.sp-campaign-grid', shops: '.sp-shop-grid' }[kind];
        const loading = container.querySelector('template[data-deals-more-template]')?.content.querySelector('[data-skeleton-variant="' + kind + '"]')?.cloneNode(true);
        const loadingItems = [];
        if (loading) {
            expandDealSkeleton(loading);
            const grid = region.querySelector(gridSelector);
            const loadingGrid = loading.querySelector(gridSelector);
            if (grid && loadingGrid) {
                for (const item of [...loadingGrid.children]) { item.setAttribute('data-deals-more-loading', ''); item.setAttribute('aria-hidden', 'true'); grid.append(item); loadingItems.push(item); }
            } else {
                loading.removeAttribute('data-deals-pending');
                loading.setAttribute('data-deals-more-loading', '');
                pager.before(loading);
                loadingItems.push(loading);
            }
        }
        const automatic = link.hasAttribute('data-deals-auto') && supportsAutoPagination;
        link.dataset.moreLabel = link.textContent.trim();
        link.removeAttribute('data-deals-retry');
        link.textContent = 'Đang tải thêm…';
        link.setAttribute('aria-disabled', 'true');
        region.setAttribute('data-deals-loading-more', '');
        region.querySelector('.sp-deals-more-status')?.remove();
        try {
            const response = await fetch(target, { signal: request.signal, headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' } });
            if (handleExpiredSession(response)) return;
            if (!response.ok) throw new Error('load more');
            const markup = await response.text();
            if (moreRequest !== request || !region.isConnected) return;
            const template = document.createElement('template');
            template.innerHTML = markup;
            const incoming = template.content.querySelector('[data-deals-results]');
            if (!incoming || incoming.querySelector('[role="alert"]')) throw new Error('feed');
            for (const item of loadingItems) item.remove();
            let grid = region.querySelector(gridSelector);
            const nextGrid = incoming.querySelector(gridSelector);
            let addedCount = 0;
            if (nextGrid) {
                if (!grid) {
                    grid = document.createElement('div');
                    grid.className = nextGrid.className;
                    for (const node of [...region.children]) if (node !== pager && node !== loading) node.remove();
                    region.prepend(grid);
                }
                const keys = new Set([...grid.querySelectorAll('[data-deal-key]')].map((item) => item.dataset.dealKey));
                for (const item of [...nextGrid.children]) {
                    const key = item.dataset.dealKey;
                    if (key && keys.has(key)) continue;
                    if (key) keys.add(key);
                    grid.append(item);
                    addedCount++;
                }
            }
            if (addedCount > 0) emptyAutoLoads = 0;
            else if (automatic) emptyAutoLoads++;
            const nextPager = incoming.querySelector('[data-ajax-pagination]');
            const nextLink = nextPager?.querySelector('[data-deals-more]');
            const nextPage = nextLink ? Number(new URL(nextLink.getAttribute('href'), location.href).searchParams.get('page')) : 0;
            const currentPage = Number(target.searchParams.get('page'));
            if (nextPager && (!nextLink || (nextPage > currentPage && nextPage <= 50))) {
                if (automatic && emptyAutoLoads >= 2 && nextLink) {
                    nextLink.setAttribute('data-deals-retry', '');
                    nextLink.textContent = 'Xem thêm';
                    const pauseNotice = document.createElement('p');
                    pauseNotice.className = 'sp-deals-more-status';
                    pauseNotice.setAttribute('role', 'status');
                    pauseNotice.textContent = 'Chưa có thêm sản phẩm mới. Nhấn Xem thêm để tiếp tục tải.';
                    pager.before(pauseNotice);
                }
                pager.replaceWith(nextPager);
            } else {
                const done = document.createElement('p');
                done.className = 'sp-deals-more-status';
                done.textContent = 'Đã đến cuối danh sách';
                pager.replaceWith(done);
            }
            enhanceDeals();
        } catch {
            if (moreRequest !== request || request.signal.aborted) return;
            const error = document.createElement('p');
            error.className = 'sp-deals-more-status';
            error.setAttribute('role', 'status');
            error.textContent = automatic ? 'Chưa tải được dữ liệu tiếp theo. Nhấn Thử lại.' : 'Chưa tải được dữ liệu tiếp theo. Nhấn Xem thêm để thử lại.';
            if (automatic) link.setAttribute('data-deals-retry', '');
            pager.before(error);
        } finally {
            if (moreRequest === request) {
                moreRequest = null;
                for (const item of loadingItems) item.remove();
                link.removeAttribute('aria-disabled');
                region.removeAttribute('data-deals-loading-more');
                link.textContent = link.hasAttribute('data-deals-retry') ? 'Thử lại' : link.dataset.moreLabel;
                rememberDeals();
                observeMore();
            }
        }
    }

    container.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-deals-filter-open]');
        if (trigger && filterDialog && !filterDialog.open) {
            filterHome = container.querySelector('[data-deals-filter-home]');
            filterForm = filterHome?.querySelector('form');
            if (filterForm) {
                filterTrigger = trigger;
                filterDialog.querySelector('[data-deals-filter-host]').append(filterForm);
                filterDialog.showModal();
            }
            return;
        }
        if (event.target.closest('[data-deals-dialog-close]')) {
            if (filterDialog?.open) closeFilter();
            if (preview?.open) closePreview();
            return;
        }
        const reset = event.target.closest('.sp-filter-actions a');
        if (reset && filterDialog?.open) { event.preventDefault(); closeFilter(); loadAjaxContainer('deals', reset.href, { syncUrl: true }); return; }
        const card = event.target.closest('[data-deal-preview]');
        if (card) { openPreview(card); return; }
        const days = event.target.closest('[data-preview-days]');
        if (days && preview?.open) {
            previewDays = Number(days.dataset.previewDays);
            for (const range of preview.querySelectorAll('[data-preview-days]')) range.setAttribute('aria-pressed', String(range === days));
            loadPreviewHistory();
            return;
        }
        const more = event.target.closest('[data-deals-more]');
        if (more && event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
            event.preventDefault();
            emptyAutoLoads = 0;
            loadMore(more);
        }
    });
    // Direct "Mở Shopee": let native target="_blank" open /deals/go without popup-blocker issues,
    // while giving instant tactile feedback that cashback conversion runs seamlessly in the background.
    container.addEventListener('click', (event) => {
        const goLink = event.target.closest('[data-deal-go]');
        if (!goLink) return;

        const card = goLink.closest('[data-deal-card]');
        const label = card?.querySelector('[data-deal-go-label]');
        if (card) {
            card.classList.add('is-opening');
            clearTimeout(card._openTimer);
            if (label) {
                const orig = label.dataset.origLabel || label.textContent || 'Mở Shopee';
                label.dataset.origLabel = orig;
                label.textContent = 'Đang mở…';
            }
            card._openTimer = setTimeout(() => {
                card.classList.remove('is-opening');
                if (label && label.dataset.origLabel) {
                    label.textContent = label.dataset.origLabel;
                }
            }, 950);
        }
        showToast('Đang tạo link hoàn tiền và mở Shopee…', 'info', 2200);
    });

    // Quick 1-tap copy of the generated affiliate link directly from any product card.
    container.addEventListener('click', async (event) => {
        const copyBtn = event.target.closest('[data-deal-copy-go]');
        if (!copyBtn || copyBtn.disabled) return;
        const goUrl = copyBtn.dataset.dealCopyGo;
        if (!goUrl) return;

        copyBtn.disabled = true;
        NavProgress.start();
        try {
            const response = await fetch(goUrl, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            const data = await response.json().catch(() => ({}));
            const shareUrl = data.share_link || data.short_link || data.affiliate_link;
            if (!response.ok || !data.ok || !shareUrl) {
                showToast(data.error || 'Chưa tạo được link hoàn tiền cho sản phẩm này.', 'error');
                return;
            }

            const copied = await copyToClipboard(shareUrl);
            if (!copied) {
                showToast('Không thể sao chép tự động, vui lòng thử mở Shopee trực tiếp.', 'warning');
                return;
            }

            copyBtn.dataset.copied = 'true';
            clearTimeout(copyBtn._copiedTimer);
            const copyLabel = copyBtn.querySelector('[data-copy-label]');
            if (copyLabel) {
                const orig = copyLabel.dataset.originalLabel || copyLabel.textContent;
                copyLabel.dataset.originalLabel = orig;
                copyLabel.textContent = 'Đã sao chép';
            }
            const copyStatus = copyBtn.closest('[data-deals-preview-dialog]') ? panel('copy-status') : null;
            if (copyStatus) {
                copyStatus.textContent = 'Đã sao chép link hoàn tiền mua sắm!';
                copyStatus.hidden = false;
            }
            copyBtn._copiedTimer = setTimeout(() => {
                delete copyBtn.dataset.copied;
                if (copyLabel?.isConnected && copyLabel.dataset.originalLabel) {
                    copyLabel.textContent = copyLabel.dataset.originalLabel;
                }
                if (copyStatus?.isConnected) {
                    copyStatus.hidden = true;
                    copyStatus.textContent = '';
                }
            }, 2000);
            showToast('Đã sao chép link hoàn tiền mua sắm!', 'success', 2400);
        } catch {
            showToast('Kết nối bị gián đoạn, vui lòng thử lại.', 'error');
        } finally {
            copyBtn.disabled = false;
            NavProgress.done();
        }
    });
}

function boot() {
    window.addEventListener('pageshow', event => {
        if (event.persisted && (document.querySelector('[data-page-skeleton]') || authDocument(location.pathname) || /^\/(?:auth|profile|orders|wallet|moi-ban|nhiem-vu|vip)(?:\/|$)/.test(location.pathname) || document.querySelector('.header-balance'))) {
            window.location.reload();
        }
    });
    initImageFallbacks();
    initAnalytics();
    initInternalAnalytics();
    initSiteMenu();
    initHomeScreenInstall(closeSiteMenu, showToast);
    initAccountMenu();
    initPageNavigation();
    NavProgress.init();
    initFlashToasts();
    initCopyButtons();
    initAjaxContainers();
    initPageContent();
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
} else {
    boot();
}

