import { animate } from 'motion/mini';

const numberFormat = new Intl.NumberFormat('vi-VN');
const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
const shimmerDelay = 140;

function reveal(element) {
    if (!reducedMotion.matches) {
        animate(element, { opacity: [0, 1], transform: ['translateY(6px)', 'translateY(0)'] }, { duration: .16, ease: 'easeOut' });
    }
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
        .replace(/[^A-Z0-9\s]/g, ' ')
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
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.style.position = 'fixed';
    textarea.style.opacity = '0';
    textarea.style.pointerEvents = 'none';
    document.body.appendChild(textarea);
    textarea.select();

    try {
        return document.execCommand('copy');
    } catch {
        return false;
    } finally {
        textarea.remove();
        previousFocus?.focus({ preventScroll: true });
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
            if (form.hasAttribute('data-no-progress') || form.hasAttribute('data-ajax-form')) return;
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
    success: `<svg class="w-5 h-5 text-[#059669] shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>`,
    error: `<svg class="w-5 h-5 text-[#dc2626] shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/></svg>`,
    warning: `<svg class="w-5 h-5 text-[#d97706] shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/></svg>`,
    info: `<svg class="w-5 h-5 text-[#0284c7] shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z"/></svg>`,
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
    textWrap.className = 'text-sm font-medium text-slate-900 leading-snug flex-1';
    textWrap.textContent = message;

    const closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'toast-dismiss';
    closeBtn.setAttribute('aria-label', 'Đóng thông báo');
    closeBtn.innerHTML = `<svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>`;

    let dismissed = false;
    const dismiss = () => {
        if (dismissed) return;
        dismissed = true;
        if (reducedMotion.matches) { item.remove(); return; }
        animate(item, { opacity: [1, 0] }, { duration: .13 }).then(() => item.remove());
    };

    closeBtn.addEventListener('click', dismiss);

    item.append(iconWrap, textWrap, closeBtn);
    root.appendChild(item);
    reveal(item);

    if (duration > 0) {
        setTimeout(dismiss, duration);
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
        showToast(successMsg, 'success', 2400);

        const labelEl = btn.querySelector('[data-copy-label]');
        if (labelEl) {
            const original = labelEl.dataset.originalLabel || labelEl.textContent;
            labelEl.dataset.originalLabel = original;
            labelEl.textContent = btn.getAttribute('data-copy-done') || 'Đã sao chép';
            clearTimeout(btn._copyTimer);
            btn._copyTimer = setTimeout(() => {
                labelEl.textContent = original;
            }, 1600);
        }
    });
}

/* ============================================================================
   5. Generic AJAX Container Loader with Shimmer Skeletons
   ============================================================================ */


const ajaxControllers = new Map();

function ajaxContainer(name) {
    return Array.from(document.querySelectorAll('[data-ajax-container]')).find((element) => element.dataset.ajaxContainer === name);
}

function updateFilterTabs(container, url) {
    const filter = container.dataset.ajaxContainer === 'orders' ? 'status' : 'tab';
    const fallback = filter === 'status' ? 'all' : 'ledger';
    const selected = url.searchParams.get(filter) || fallback;
    for (const link of container.querySelectorAll('a[data-ajax-link]')) {
        const active = (new URL(link.href).searchParams.get(filter) || fallback) === selected;
        link.dataset.active = String(active);
        if (active) link.setAttribute('aria-current', 'page');
        else link.removeAttribute('aria-current');
    }
}

export async function loadAjaxContainer(name, url, options = {}) {
    const container = ajaxContainer(name);
    const content = container?.querySelector('[data-ajax-content]');
    if (!content) return false;
    const stage = content.closest('[data-ajax-stage]');
    const skeleton = stage?.querySelector('[data-ajax-skeleton]');

    const target = new URL(url, window.location.href);
    if (target.origin !== window.location.origin) return false;
    target.searchParams.delete('partial');
    const fetchUrl = new URL(target);
    fetchUrl.searchParams.set('partial', '1');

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
    (stage ?? content).before(feedback);
    content.setAttribute('aria-busy', 'true');
    const shimmerTimer = skeleton && setTimeout(() => {
        if (ajaxControllers.get(name) === controller) {
            skeleton.hidden = false;
            stage.setAttribute('data-loading', '');
        }
    }, shimmerDelay);
    NavProgress.start();

    try {
        const response = await fetch(fetchUrl, {
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html, application/json' },
            signal: controller.signal,
        });
        if (!response.ok) throw new Error('Request failed');
        if (ajaxControllers.get(name) !== controller) return false;
        if (response.redirected) {
            const redirect = new URL(response.url);
            if (redirect.origin === window.location.origin) window.location.assign(redirect);
            return false;
        }

        const data = (response.headers.get('content-type') || '').includes('application/json')
            ? (await response.json()).html
            : await response.text();
        if (ajaxControllers.get(name) !== controller) return false;
        if (typeof data !== 'string') throw new Error('Invalid partial response');

        content.innerHTML = data;
        feedback.remove();
        if (container.dataset.syncUrl === 'true') {
            updateFilterTabs(container, target);
            if (options.syncUrl && target.href !== location.href) history.pushState(null, '', target);
        }
        return true;
    } catch {
        if (ajaxControllers.get(name) !== controller || controller.signal.aborted) return false;
        feedback.classList.remove('sr-only');
        status.textContent = 'Chưa tải được dữ liệu. Nội dung trước vẫn đang hiển thị.';
        const retry = document.createElement('button');
        retry.type = 'button';
        retry.className = 'btn btn-secondary btn-sm';
        retry.textContent = 'Thử lại';
        retry.addEventListener('click', () => loadAjaxContainer(name, target, options));
        feedback.append(retry);
        return false;
    } finally {
        clearTimeout(shimmerTimer);
        if (ajaxControllers.get(name) === controller) {
            ajaxControllers.delete(name);
            content.removeAttribute('aria-busy');
            if (skeleton) {
                skeleton.hidden = true;
                stage.removeAttribute('data-loading');
            }
        }
        NavProgress.done();
    }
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
        loadAjaxContainer(name, link.href, { syncUrl: true }).then((loaded) => {
            if (!loaded || !paginated || !container) return;
            const heading = container.querySelector('h2, h3');
            if (heading) {
                heading.tabIndex = -1;
                heading.focus({ preventScroll: true });
            }
            container.scrollIntoView({ behavior: reducedMotion.matches ? 'instant' : 'smooth', block: 'start' });
        });
    });

    window.addEventListener('popstate', () => {
        for (const container of document.querySelectorAll('[data-ajax-container][data-sync-url="true"]')) {
            loadAjaxContainer(container.dataset.ajaxContainer, window.location.href);
        }
    });
}

function looksLikeShopeeInput(text, hosts) {
    const links = Array.from(text.matchAll(/https?:\/\/[^\s<>"']+/gi), ([url]) => url);
    if (links.length === 0 && /^[a-z0-9.-]+\.[a-z]{2,}\//i.test(text)) {
        links.push('https://' + text.split(/\s+/, 1)[0]);
    }
    for (const link of links) {
        try {
            const host = new URL(link).hostname.toLowerCase().replace(/\.$/, '');
            if (hosts.some((domain) => host === domain || ['s.', 'm.', 'www.'].some((prefix) => host === prefix + domain))
                || /^(?:[a-z]{2}\.)?(?:shp|shope)\.ee$/.test(host)) {
                return true;
            }
        } catch {
            // Continue checking other links in the shared message.
        }
    }
    return false;
}

function initConverter() {
    const form = document.getElementById('convertForm');
    if (!form) return;

    const field = (id) => document.getElementById(id);
    const input = field('shopeeInput');
    const submit = field('submitBtn');
    const paste = field('pasteBtn');
    const clear = field('clearBtn');
    const affiliate = field('affiliateId');
    const result = field('resultBox');
    const progress = field('converterShimmer');
    const error = field('errorBox');
    const status = field('converter-status');
    const output = field('outputUrl');
    const thumb = field('resultProductImage');
    const placeholder = field('resultProductFallback');
    const subInputs = Array.from(form.querySelectorAll('[name^="sub_ids"]'));
    const hosts = form.dataset.shopeeHosts?.split(',') || ['shopee.vn'];
    let pending = null;
    let pasteTimer;
    let shimmerTimer;
    let hasResult = !result.classList.contains('hidden');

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
        submit.disabled = busy;
        submit.querySelector('[data-submit-label]').textContent = busy ? 'Đang tạo link…' : 'Tạo link hoàn tiền';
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
        if (pending) {
            pending.abort();
            pending = null;
            loading(false);
        }
    }

    function changed() {
        cancel();
        hasResult = false;
        status.textContent = '';
        result.classList.add('hidden');
        clearError();
    }

    const text = (id, value, show = true) => {
        const element = field(id);
        element.textContent = value;
        element.classList.toggle('hidden', !show);
    };

    function showThumbnail(show) {
        thumb.classList.toggle('hidden', !show);
        placeholder.classList.toggle('hidden', show);
        placeholder.classList.toggle('flex', !show);
    }

    function render(data) {
        const title = data.product_name || (data.item_id ? 'Sản phẩm Shopee #' + data.item_id : 'Sản phẩm Shopee');
        const rate = data.cashback_rate_percent ?? form.dataset.cashbackRate;
        output.value = data.affiliate_link;
        output.closest('details').hidden = false;
        field('openLink').href = data.affiliate_link;
        field('resultThumbLink').href = data.affiliate_link;
        text('resultCashbackRate', 'Hoàn ' + rate + '% hoa hồng');
        text('resultCountryBadge', String(data.country || 'VN').toUpperCase());
        text('resultShopName', data.shop_name || '', Boolean(data.shop_name));
        text('resultProductName', title);
        field('resultPriceRow').classList.toggle('hidden', !(data.product_price_vnd > 0));
        text('resultProductPrice', formatVnd(data.product_price_vnd));
        text('resultEstCashback', 'Hoàn dự kiến ' + formatVnd(data.estimated_cashback_vnd), data.estimated_cashback_vnd > 0);
        const metrics = [
            data.product_rating > 0 ? '★ ' + Number(data.product_rating).toFixed(1) : '',
            data.product_sales > 0 ? 'Đã bán ' + numberFormat.format(data.product_sales) : '',
        ].filter(Boolean);
        text('resultRatingSales', metrics.join(' · '), metrics.length > 0);
        text('metaInfo', data.sub_id ? 'Sub ID · ' + data.sub_id : '', Boolean(data.sub_id));
        showThumbnail(Boolean(data.product_image));
        if (data.product_image) thumb.src = data.product_image;
        else thumb.removeAttribute('src');

        result.classList.remove('hidden');
        reveal(result);
        status.textContent = 'Link hoàn tiền đã sẵn sàng.';
        result.scrollIntoView({ behavior: reducedMotion.matches ? 'instant' : 'smooth', block: 'nearest' });
    }

    async function convert() {
        clearTimeout(pasteTimer);
        if (pending) return;
        if (hasResult) {
            result.focus();
            return;
        }
        if (!form.reportValidity()) return;
        clearError();
        const controller = new AbortController();
        pending = controller;
        const payload = { input: input.value.trim() };
        if (subInputs.length) payload.sub_ids = subInputs.map((item) => item.value.trim());
        if (affiliate) {
            payload.affiliate_id = affiliate.value.trim();
            try { localStorage.setItem('shopee_aff_id', payload.affiliate_id); } catch { /* Storage is optional. */ }
        }
        loading(true);
        NavProgress.start();

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': form.querySelector('[name="_token"]').value,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(payload),
                signal: controller.signal,
            });
            const data = await response.json().catch(() => ({}));
            if (pending !== controller) return;
            if (!response.ok || !data.ok || !data.affiliate_link) {
                const message = data.error || Object.values(data.errors || {})[0]?.[0];
                const fallback = {
                    419: 'Phiên đã hết hạn. Hãy tải lại trang rồi thử lại.',
                    429: 'Bạn đã tạo link nhiều lần. Đợi một lát rồi thử lại.',
                };
                showError(message || fallback[response.status] || 'Chưa tạo được link. Vui lòng thử lại.', response.status === 422);
                return;
            }
            hasResult = true;
            render(data);
            if (form.dataset.recentLinksUrl) loadAjaxContainer('recent-links', form.dataset.recentLinksUrl);
        } catch {
            if (pending === controller) showError('Kết nối bị gián đoạn. Link bạn nhập vẫn được giữ để thử lại.');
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

    thumb.addEventListener('error', () => showThumbnail(false));
    if (thumb.hasAttribute('src') && thumb.complete && !thumb.naturalWidth) showThumbnail(false);
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        convert();
    });
    input.addEventListener('input', changed);
    input.addEventListener('paste', () => {
        setTimeout(() => {
            clearTimeout(pasteTimer);
            if (looksLikeShopeeInput(input.value, hosts)) pasteTimer = setTimeout(convert, 100);
        }, 0);
    });
    clear.addEventListener('click', () => {
        input.value = '';
        changed();
        input.focus();
    });

    paste.hidden = !navigator.clipboard?.readText;
    paste.addEventListener('click', async () => {
        try {
            const original = input.value;
            const value = (await navigator.clipboard.readText()).trim();
            if (input.value !== original) return;
            if (!value) {
                showToast('Chưa có link trong bộ nhớ tạm.', 'warning');
                return;
            }
            input.value = value;
            changed();
            if (looksLikeShopeeInput(value, hosts)) convert();
            else input.focus();
        } catch {
            showToast('Bạn có thể nhấn giữ ô nhập để dán link.', 'info');
            input.focus();
        }
    });
}

function initCashbackGuide() {
    for (const link of document.querySelectorAll('[data-cashback-guide]')) {
        link.addEventListener('click', async (event) => {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            if (link.dataset.loading === 'true') return;
            link.dataset.loading = 'true';
            try {
                const { openCashbackGuide } = await import('./cashback-guide');
                openCashbackGuide(link);
            } catch {
                window.location.hash = link.hash;
            } finally {
                delete link.dataset.loading;
            }
        });
    }
}

function initBankPickers() {
    document.querySelectorAll('[data-bank-picker]').forEach((picker) => {
        if (picker.dataset.initialized === '1') return;
        picker.dataset.initialized = '1';

        const hiddenInput = picker.querySelector('[data-bank-value]');
        const triggerBtn = picker.querySelector('[data-bank-trigger]');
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

        let isOpen = false;
        let filtered = banks;
        let activeIndex = -1;

        function findByCode(code) {
            return banks.find((b) => String(b.code).toUpperCase() === String(code || '').toUpperCase()) || null;
        }

        function syncTrigger(bank) {
            if (!bank) {
                if (triggerText) {
                    triggerText.textContent = picker.dataset.placeholder || 'Chọn ngân hàng nhận tiền...';
                    triggerText.classList.add('text-slate-400');
                    triggerText.classList.remove('text-slate-900', 'font-medium');
                }
                if (triggerBin) triggerBin.classList.add('hidden');
                return;
            }

            if (triggerText) {
                triggerText.textContent = `${bank.shortName} — ${bank.name}`;
                triggerText.classList.remove('text-slate-400');
                triggerText.classList.add('text-slate-900', 'font-medium');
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
                    'w-full text-left px-3 py-2.5 rounded-lg flex items-center justify-between gap-3 transition-colors min-h-[44px]',
                    isSelected ? 'bg-accent text-accent-foreground' : 'text-foreground hover:bg-muted',
                ].join(' ');

                const left = document.createElement('div');
                left.className = 'min-w-0';

                const top = document.createElement('div');
                top.className = 'text-sm font-semibold truncate';
                top.textContent = `${bank.shortName} (${bank.code})`;

                const sub = document.createElement('div');
                sub.className = 'text-xs text-slate-500 truncate';
                sub.textContent = bank.name;

                left.append(top, sub);

                const binTag = document.createElement('span');
                binTag.className = 'shrink-0 font-mono text-[11px] font-medium px-2 py-0.5 rounded bg-slate-100 text-slate-600';
                binTag.textContent = bank.bin;

                btn.append(left, binTag);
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
            panel.classList.remove('hidden');
            triggerBtn.setAttribute('aria-expanded', 'true');
            searchInput?.setAttribute('aria-expanded', 'true');
            filtered = banks;
            activeIndex = -1;
            if (searchInput) searchInput.value = '';
            renderOptions();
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
        });
        picker.addEventListener('focusout', (event) => {
            if (event.relatedTarget && !picker.contains(event.relatedTarget)) closePanel();
        });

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
            const normalized = stripVietnameseDiacritics(input.value).toUpperCase().replace(/[^A-Z0-9\s]/g, '');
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
            const upper = stripVietnameseDiacritics(raw).toUpperCase().replace(/[^A-Z0-9\s]/g, '');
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

function initWithdrawalFlow() {
    const form = document.getElementById('withdrawForm');
    const modal = document.getElementById('withdrawConfirmModal');
    if (!form) return;

    const amountInput = document.getElementById('withdrawAmount');
    const amountPreview = document.getElementById('withdrawAmountPreview');
    const fillMaxBtn = form.querySelector('[data-fill-max]');
    const reviewBtn = document.getElementById('openWithdrawConfirmBtn');
    const confirmSubmitBtn = document.getElementById('confirmWithdrawSubmitBtn');

    const minVnd = Number(form.dataset.minVnd || 50000);
    const availableVnd = Number(form.dataset.availableVnd || 0);
    const feeVnd = Number(form.dataset.feeVnd || 0);

    function parseAmount() {
        const value = amountInput?.value.trim() || '';
        const amount = /^\d+$/.test(value) ? Number(value) : 0;
        return Number.isSafeInteger(amount) ? amount : 0;
    }

    function updatePreview() {
        if (!amountPreview) return;
        const val = parseAmount();
        if (val <= 0) {
            amountPreview.textContent = `Tối thiểu ${formatVnd(minVnd)} · Phí rút ${formatVnd(feeVnd)}`;
            return;
        }
        const net = Math.max(0, val - feeVnd);
        amountPreview.textContent = `Số tiền rút: ${formatVnd(val)} · Thực nhận: ${formatVnd(net)}`;
    }

    amountInput?.addEventListener('input', updatePreview);
    updatePreview();

    fillMaxBtn?.addEventListener('click', () => {
        if (!amountInput) return;
        amountInput.value = String(Math.max(0, availableVnd));
        updatePreview();
        amountInput.focus();
    });

    if (!modal || !reviewBtn) return;

    const nativeDialog = modal instanceof HTMLDialogElement;
    const closeModal = nativeDialog
        ? () => modal.close()
        : () => {
            modal.classList.add('hidden');
            document.body.style.overflow = '';
            reviewBtn.focus();
        };

    const openModal = () => {
        const amount = parseAmount();
        const bankInput = form.querySelector('[name="bank_code"]');
        const accountNumber = (form.querySelector('[name="bank_account_number"]')?.value || '').trim();
        const accountNameEl = form.querySelector('[name="bank_account_name"]');
        const accountName = normalizeBankAccountName(accountNameEl?.value || '');
        if (accountNameEl) accountNameEl.value = accountName;

        if (!bankInput?.value) {
            showToast('Vui lòng chọn ngân hàng nhận tiền.', 'warning');
            form.querySelector('[data-bank-trigger]')?.focus();
            return;
        }
        if (!accountNumber || accountNumber.length < 4) {
            showToast('Vui lòng nhập số tài khoản ngân hàng hợp lệ.', 'warning');
            form.querySelector('[name="bank_account_number"]')?.focus();
            return;
        }
        if (!accountName || accountName.length < 2) {
            showToast('Vui lòng nhập tên chủ tài khoản IN HOA không dấu.', 'warning');
            accountNameEl?.focus();
            return;
        }
        if (amount < minVnd) {
            showToast(`Số tiền rút tối thiểu hiện tại là ${formatVnd(minVnd)}.`, 'warning');
            amountInput?.focus();
            return;
        }
        if (amount > availableVnd) {
            showToast(`Số dư khả dụng chỉ còn ${formatVnd(availableVnd)}.`, 'warning');
            amountInput?.focus();
            return;
        }

        const net = Math.max(0, amount - feeVnd);
        const setField = (id, text) => {
            const el = document.getElementById(id);
            if (el) el.textContent = text;
        };

        setField('modalBankName', bankInput.dataset.bankLabel || bankInput.value);
        setField('modalAccountNumber', accountNumber);
        setField('modalAccountName', accountName);
        setField('modalAmount', formatVnd(amount));
        setField('modalFee', formatVnd(feeVnd));
        setField('modalNetAmount', formatVnd(net));

        if (nativeDialog) {
            if (modal.open) return;
            modal.showModal();
            modal.querySelector('button[data-modal-close]')?.focus({ preventScroll: true });
        } else {
            modal.classList.remove('hidden');
            document.body.style.overflow = 'hidden';
            modal.querySelector('button[data-modal-close]')?.focus({ preventScroll: true });
        }
        reveal(modal.querySelector('.account-withdraw-dialog-panel') || modal);
    };

    reviewBtn.addEventListener('click', (event) => {
        event.preventDefault();
        openModal();
    });

    modal.querySelectorAll('[data-modal-close]').forEach((btn) => {
        btn.addEventListener('click', closeModal);
    });

    if (nativeDialog) {
        modal.addEventListener('close', () => reviewBtn.focus({ preventScroll: true }));
    } else {
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !modal.classList.contains('hidden')) closeModal();
        });
    }

    let confirmedSubmitting = false;
    form.addEventListener('submit', (event) => {
        if (confirmedSubmitting) return;
        event.preventDefault();
        openModal();
    });
    confirmSubmitBtn?.addEventListener('click', () => {
        if (confirmedSubmitting) return;
        if (!form.checkValidity()) {
            closeModal();
            form.reportValidity();
            return;
        }
        confirmedSubmitting = true;
        confirmSubmitBtn.disabled = true;
        confirmSubmitBtn.textContent = 'Đang gửi lệnh rút...';
        form.requestSubmit();
    });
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

function boot() {
    NavProgress.init();
    initFlashToasts();
    initCopyButtons();
    initAjaxContainers();
    initConverter();
    initCashbackGuide();
    initBankPickers();
    initAccountNameInputs();
    initWithdrawalFlow();
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
} else {
    boot();
}

