import { devices, expect, test } from '@playwright/test';
import { Buffer } from 'node:buffer';
import { createV2AuthState, ORIGIN, trackErrors, waitRuntime } from './admin-v2-helpers.mjs';

const origin = new URL(ORIGIN);
const allowedDays = new Set(['7', '14', '30', '90']);
let auth;
test.beforeAll(async ({ browser }) => { auth = await createV2AuthState(browser); });
test.afterAll(() => auth?.cleanup());

function gate(method, argument = null, abort = false) {
    let observed, release, terminal;
    const started = new Promise(resolve => { observed = resolve; });
    const held = new Promise(resolve => { release = resolve; });
    const completed = new Promise(resolve => { terminal = resolve; });
    return { method, argument, abort, started, held, completed, observed, release, terminal };
}

async function bounds(locator) {
    return locator.evaluateAll(nodes => nodes.flatMap(node => {
        const r = node.getBoundingClientRect();
        return r.width || r.height ? [[r.x + window.scrollX, r.y + window.scrollY, r.width, r.height]] : [];
    }));
}
function sameBoxes(before, after, label, tolerance = 2) {
    expect(after.length, label).toBe(before.length);
    for (const [i, rect] of before.entries())
        for (const [j, n] of rect.entries())
            expect(Math.abs(n - after[i][j]), label + ' box ' + i + ' axis ' + j).toBeLessThanOrEqual(tolerance);
}

async function snapshotTrace(page, report) {
    await report.evaluate(el => {
        const trace = { busyAt: null, maskAt: null, settledAt: null, collapsed: false };
        const sample = () => {
            const now = window.performance.now();
            const busy = el.getAttribute('aria-busy') === 'true';
            if (busy && trace.busyAt === null) trace.busyAt = now;
            if (!busy && trace.busyAt !== null && trace.settledAt === null) trace.settledAt = now;
            const r = el.getBoundingClientRect();
            if (busy && (!r.width || !r.height)) trace.collapsed = true;
            if (busy && trace.maskAt === null && Array.from(el.querySelectorAll('.admin-shimmer')).some(mask => {
                const box = mask.getBoundingClientRect();
                const style = window.getComputedStyle(mask);
                return box.width > 0 && box.height > 0 && style.visibility === 'visible' && style.display !== 'none';
            })) trace.maskAt = now;
        };
        const observer = new window.MutationObserver(sample);
        observer.observe(el, { subtree: true, childList: true, attributes: true });
        const timer = window.setInterval(sample, 20);
        window.__dashboardPendingTrace = { trace, observer, timer, sample };
    });
    return async () => page.evaluate(() => {
        const state = window.__dashboardPendingTrace;
        state.sample();
        state.observer.disconnect();
        window.clearInterval(state.timer);
        delete window.__dashboardPendingTrace;
        return state.trace;
    });
}

test('Dashboard: actual range, refresh, and interrupted navigation reuse native loading slots', async ({ browser }, info) => {
    test.skip(info.project.name === 'tablet', 'Desktop and phone acceptance');
    const mobile = info.project.name === 'mobile';
    const context = await browser.newContext({
        storageState: auth.statePath,
        viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 },
        userAgent: mobile && browser.browserType().name() === 'webkit' ? devices['iPhone 13'].userAgent : undefined,
        isMobile: mobile, hasTouch: mobile, deviceScaleFactor: 1,
        locale: 'vi-VN', reducedMotion: 'reduce', colorScheme: mobile ? 'dark' : 'light',
    });
    context.setDefaultTimeout(15_000);
    const page = await context.newPage();
    const errors = trackErrors(page);
    let currentGate = null;
    let capture = false, cached = null, replay = false;
    const counts = new Map();
    const blockedUnsafe = [];
    const arm = (method, argument = null, abort = false) => {
        if (currentGate) throw Error('Another dashboard gate is open.');
        return currentGate = gate(method, argument, abort);
    };
    const serial = async (label, fn) => {
        await fn();
        await expect(page.locator('.admin-loading-overlay:visible, .admin-native-loading-overlay:visible')).toHaveCount(0);
        await page.screenshot({ path: info.outputPath('dashboard-' + label + '-' + info.project.name + '.png'), fullPage: true });
    };
    await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (! ['localhost','127.0.0.1'].includes(url.hostname) || url.port !== origin.port)
            return route.abort('blockedbyclient');
        if (request.method() === 'POST') {
            if (! url.pathname.includes('/livewire')) {
                blockedUnsafe.push(url.pathname);
                return route.abort('blockedbyclient');
            }
            const components = request.postDataJSON()?.components ?? [];
            let match = null;
            for (const part of components) {
                const componentName = JSON.parse(part.snapshot).memo.name;
                const dashboard = /(?:OperationsDashboard|operations-dashboard)$/i.test(componentName);
                for (const call of part.calls ?? []) {
                    const args = call.params ?? [];
                    if (dashboard && call.method === 'setDays' && args.length === 1 && allowedDays.has(args[0])) {
                        match = { method: call.method, argument: args[0] };
                    } else if (dashboard && call.method === '$refresh' && args.length === 0) {
                        match = { method: call.method, argument: null };
                    } else if (dashboard && call.method === '$commit' && args.length === 0) {
                        // Native Back/Forward URL synchronization only; no data-changing action.
                    } else if (dashboard && call.method === '$set' && args.length === 0
                        && Object.keys(part.updates ?? {}).every(key => key === 'days')
                        && allowedDays.has(String(part.updates?.days))) {
                        // Native Back/Forward URL synchronization writes only the allowlisted range.
                    } else if (componentName === 'Filament\\Livewire\\DatabaseNotifications' && call.method === '__lazyLoad') {
                        // Normal authorized fixture notification initialization; not a dashboard/provider action.
                    } else if (componentName === 'Filament\\Livewire\\Notifications' && call.method === 'pullNotifications') {
                        // Native read-only notification polling; not a dashboard/provider action.
                    } else {
                        blockedUnsafe.push(componentName + ':' + call.method);
                        return route.abort('blockedbyclient');
                    }
                }
            }
            if (match) {
                counts.set(match.method, (counts.get(match.method) ?? 0) + 1);
                const current = currentGate;
                if (current && current.method === match.method && current.argument === match.argument) {
                    current.observed();
                    await current.held;
                    currentGate = null;
                    if (current.abort) {
                        try { await route.abort('failed'); } finally { current.terminal('aborted'); }
                        return;
                    }
                    try {
                        if (capture && match.method === 'setDays') {
                            capture = false;
                            const response = await route.fetch({ maxRedirects: 0 });
                            expect(response.ok()).toBe(true);
                            cached = { status: response.status(), contentType: 'application/json', body: await response.text() };
                            await route.fulfill(cached);
                        } else {
                            const response = await route.fetch({ maxRedirects: 0 });
                            expect(response.ok()).toBe(true);
                            await route.fulfill({ response });
                        }
                    } catch (error) {
                        // Only the intentionally departed page may cancel the real old request.
                        if (current.allowCancelled && /abort|cancel|closed|already handled|route.*not intercepted/i.test(String(error))) {
                            current.terminal('cancelled');
                            return;
                        }
                        current.terminal('failed');
                        throw error;
                    }
                    current.terminal('released');
                    return;
                }
                if (replay && match.method === 'setDays' && match.argument === '7') {
                    replay = false;
                    if (!cached) throw Error('No genuine authorized fixture response was captured.');
                    return route.fulfill(cached);
                }
            }
        }
        return route.continue();
    });
    try {
        await page.goto(new URL('/admin', origin).href);
        await page.waitForFunction(() => window.Livewire?.all().some(component =>
            component.snapshot.memo.name === 'Filament\\Livewire\\DatabaseNotifications'
            && component.snapshot.memo.lazyLoaded !== false));
        await page.evaluate(() => document.fonts.ready);
        const dashboard = page.locator('[data-admin-page="overview"]');
        const report = dashboard.locator('section#admin-report');
        const work = dashboard.locator('section.admin-work-section');
        const rail = dashboard.locator('aside.admin-rail');
        const body = report.locator('.admin-report__body');
        const rangeRail = report.getByRole('group', { name: 'Khoảng thời gian' });
        const range = days => rangeRail.getByRole('button', { name: days + ' ngày', exact: true });
        const plot = report.locator('#admin-plot-credited');
        const linkPlot = report.locator('#admin-plot-links');
        const metrics = report.locator('.admin-plotbox__metric .admin-metric, .admin-profitbox .admin-metric');
        const readySubjects = work.locator('.admin-task__subject');
        const quickNav = rail.getByRole('link', { name: 'Thành viên', exact: true });
        const quickHref = await quickNav.getAttribute('href');
        const quickUrl = new URL(quickHref, origin).href;
        const masks = dashboard.locator('.admin-shimmer:visible');
        const nativeBoxes = () => bounds(dashboard.locator([
            '.admin-ov-head', '.admin-work-section', '.admin-reportbar', '.admin-period-segment',
            '.admin-report__dates', '.admin-report__body', '.admin-plotbox', '.admin-plotbox__metric',
            '.admin-plot', '.admin-profitbox', '.admin-rail-stat', '.admin-task', '.admin-task__subject',
        ].join(',')));
        const originalUrl = page.url();
        await expect(range('30')).toHaveAttribute('aria-pressed', 'true');
        await expect(metrics).toHaveCount(3);
        await expect(plot).toHaveAttribute('aria-valuemax', '30');
        await expect(linkPlot).toHaveAttribute('aria-valuemax', '30');
        const creditedBefore = await plot.evaluate(el => JSON.parse(el.dataset.series));
        const linkBefore = await linkPlot.evaluate(el => JSON.parse(el.dataset.series));
        expect(creditedBefore.length).toBe(30);
        expect(linkBefore.length).toBe(30);
        expect(await readySubjects.count()).toBeGreaterThan(0);
        const originalSubjectText = await readySubjects.allTextContents();
        const originalBoxes = await nativeBoxes();
        const bodyNode = await body.elementHandle();
        const plotNode = await plot.elementHandle();
        const originalDate = await report.locator('.admin-report__dates span').first().textContent();
        const oldWarning = dashboard.locator('.admin-notice[role="alert"]');
        await expect(oldWarning).toContainText('Phiên Shopee cần đăng nhập lại');
        const priorServiceDot = rail.locator('.admin-rail-stat .admin-dot--attn').first();
        await expect(priorServiceDot).toBeVisible();
        const priorPriority = work.locator('.admin-task--priority').first();
        await expect(priorPriority).toBeVisible();
        expect(await priorPriority.evaluate(el => window.getComputedStyle(el).boxShadow)).not.toBe('none');
        const priorSubject = priorPriority.locator('.admin-task__subject');
        const neutralSubject = work.locator('.admin-task:not(.admin-task--priority) .admin-task__subject').first();
        const neutralWeight = await neutralSubject.evaluate(el => window.getComputedStyle(el).fontWeight);
        expect(await priorSubject.evaluate(el => window.getComputedStyle(el).fontWeight)).not.toBe(neutralWeight);
        const nonemptyStatus = () => dashboard.locator('[role="status"]').evaluateAll(nodes =>
            nodes.filter(el => !el.hidden && window.getComputedStyle(el).visibility !== 'hidden'
                && el.textContent.trim()).map(el => el.textContent.trim()));
        await serial('before', async () => {
            await expect(masks).toHaveCount(0);
            await expect(quickNav).toBeVisible();
        });

        const finishTrace = await snapshotTrace(page, report);
        capture = true;
        const held = arm('setDays', '7');
        await range('7').focus();
        await range('7').press('Enter');
        await held.started;
        await expect(report).toHaveAttribute('aria-busy', 'true');
        // Genuine old selection, URL and range only commit on authoritative Livewire merge.
        await expect(range('30')).toHaveAttribute('aria-pressed', 'true');
        await expect(range('7')).toHaveAttribute('aria-pressed', 'false');
        await expect(page).toHaveURL(originalUrl);
        await expect(range('7')).toBeFocused();
        await expect(quickNav).toHaveAttribute('href', quickHref);
        await expect(quickNav).toBeVisible();
        await expect(oldWarning).toBeVisible();
        await expect(oldWarning).toContainText('Phiên Shopee cần đăng nhập lại');
        await expect(dashboard.locator('.admin-ov-meta')).toContainText(/Cập nhật lúc/);
        await expect(oldWarning).toHaveAttribute('aria-describedby', 'admin-overview-last-snapshot');
        await expect(masks.first()).toBeVisible();
        await expect.poll(nonemptyStatus).toHaveLength(1);
        await expect(priorServiceDot).toHaveCSS('visibility', 'hidden');
        expect(await priorPriority.evaluate(el => window.getComputedStyle(el).boxShadow)).toBe('none');
        await expect(priorSubject).toHaveCSS('font-weight', neutralWeight);
        await expect(body).not.toHaveClass(/admin-loading-dim/);
        await expect(metrics.locator('[data-admin-pending-value] > .admin-shimmer:visible')).toHaveCount(3);
        await expect(plot.locator('.admin-plot__svg')).toHaveCSS('visibility', 'hidden');
        await expect(linkPlot.locator('.admin-plot__svg')).toHaveCSS('visibility', 'hidden');
        await expect.poll(() => plot.evaluate(el => el.inert)).toBe(true);
        await expect.poll(() => linkPlot.evaluate(el => el.inert)).toBe(true);
        await expect(plot.locator('.admin-shimmer:visible')).toHaveCount(1);
        await expect(linkPlot.locator('.admin-shimmer:visible')).toHaveCount(1);
        await expect(work.locator('.admin-task__quantity [data-admin-pending-value] > .admin-shimmer:visible').first()).toBeVisible();
        await expect(rail.locator('.admin-rail-stat [data-admin-pending-value] > .admin-shimmer:visible').first()).toBeVisible();
        const oldWorkLinks = work.locator('a.admin-task, a.admin-task__overlay-link, a.admin-task__sublink, a.admin-taskdetail');
        expect(await oldWorkLinks.count()).toBeGreaterThan(0);
        await expect.poll(() => oldWorkLinks.evaluateAll(links => links.every(el => el.inert || !!el.closest('[inert]')))).toBe(true);
        await expect(work.getByRole('link', { name: /Lệnh rút chờ duyệt/ })).toHaveCount(0);
        await expect(work.locator('.admin-task__subject')).toHaveText(originalSubjectText);
        await expect(report.locator('h2')).toHaveText('Hoạt động');
        expect(await masks.first().evaluate(el => window.getComputedStyle(el, '::after').animationName)).toBe('none');
        sameBoxes(originalBoxes, await nativeBoxes(), 'pending native dashboard landmarks');
        expect(await body.evaluate((node, old) => node === old, bodyNode)).toBe(true);
        expect(await plot.evaluate((node, old) => node === old, plotNode)).toBe(true);
        await range('7').evaluate(el => el.click()); // duplicate intent must not enqueue work.
        expect(counts.get('setDays')).toBe(1);
        await serial('held', async () => {});
        await page.emulateMedia({ reducedMotion: 'no-preference' });
        await expect.poll(() => masks.first().evaluate(el => window.getComputedStyle(el, '::after').animationName)).not.toBe('none');
        await expect.poll(async () => await dashboard.locator('[data-admin-query-long="true"]').count() + Number(await dashboard.evaluate(el => !!el.closest('[data-admin-query-long="true"]'))), { timeout: 16_000 }).toBeGreaterThan(0);
        await expect.poll(() => masks.first().evaluate(el => window.getComputedStyle(el, '::after').animationName)).toBe('none');
        sameBoxes(originalBoxes, await nativeBoxes(), 'long loading holds existing geometry');
        await serial('held-15s', async () => {});
        await page.emulateMedia({ reducedMotion: 'reduce' });
        held.release();
        expect(await held.completed).toBe('released');
        await expect(range('7')).toHaveAttribute('aria-pressed', 'true');
        await expect(page).toHaveURL(/days=7/);
        await expect(plot).toHaveAttribute('aria-valuemax', '7');
        const creditedAfter = await plot.evaluate(el => JSON.parse(el.dataset.series));
        const linkAfter = await linkPlot.evaluate(el => JSON.parse(el.dataset.series));
        expect(creditedAfter).toEqual(creditedBefore.slice(-7));
        expect(linkAfter).toEqual(linkBefore.slice(-7));
        expect(await report.locator('.admin-report__dates span').first().textContent()).not.toBe(originalDate);
        await expect(masks).toHaveCount(0);
        await expect(report).not.toHaveAttribute('aria-busy', 'true');
        await expect(range('7')).toBeFocused();
        await expect.poll(() => plot.evaluate(el => el.inert)).toBe(false);
        await expect.poll(nonemptyStatus).toHaveLength(0);
        const trace = await finishTrace();
        expect(trace.busyAt).not.toBeNull();
        expect(trace.maskAt).not.toBeNull();
        expect(trace.maskAt - trace.busyAt).toBeGreaterThanOrEqual(140);
        expect(trace.collapsed).toBe(false);
        console.log('Dashboard held trace', JSON.stringify(trace));
        await serial('ready', async () => {});
        // Only the static allowed primary values and exact argument-free alternate may dispatch work.
        const countsBeforeInvalid = Object.fromEntries(counts);
        await dashboard.evaluate(async element => {
            const query = window.Alpine.$data(element);
            await query.submitQuery('setDays', '365');
            await query.submitQuery('setDays', 7);
            await query.submitQuery('setDays', '7', '14');
            await query.submitQuery('$refresh', '7');
            await query.submitQuery('notAnAuthorizedDashboardRead');
        });
        expect(Object.fromEntries(counts)).toEqual(countsBeforeInvalid);
        await expect(range('7')).toHaveAttribute('aria-pressed', 'true');

        // Use a same-query response captured from the actual authorized fixture; no fabricated HTML/snapshot.
        const finishFast = await snapshotTrace(page, report);
        replay = true;
        await range('7').click();
        await expect.poll(() => replay).toBe(false);
        await expect(report).not.toHaveAttribute('aria-busy', 'true');
        const fast = await finishFast();
        expect(fast.busyAt).not.toBeNull();
        expect(fast.settledAt - fast.busyAt).toBeLessThan(150);
        expect(fast.maskAt).toBeNull();
        expect(fast.collapsed).toBe(false);

        const priorTimestamp = (await dashboard.locator('#admin-overview-last-snapshot').textContent()).trim();
        const aborted = arm('setDays', '14', true);
        await range('14').focus();
        await range('14').press('Enter');
        await aborted.started;
        await expect(masks.first()).toBeVisible();
        aborted.release();
        expect(await aborted.completed).toBe('aborted');
        await expect(report).not.toHaveAttribute('aria-busy', 'true');
        await expect(range('7')).toHaveAttribute('aria-pressed', 'true');
        await expect(range('14')).toHaveAttribute('aria-pressed', 'false');
        await expect(page).toHaveURL(/days=7/);
        await expect(masks).toHaveCount(0);
        await expect(plot).toHaveAttribute('aria-valuemax', '7');
        await expect(dashboard.locator('#admin-overview-last-snapshot')).toContainText('Không cập nhật được');
        // Old committed time/selection remain truthful, not a fake successful update.
        const committedTime = priorTimestamp.match(/\d{2}:\d{2}\s*·\s*\d{2}\/\d{2}\/\d{4}/)?.[0];
        expect(committedTime).toBeTruthy();
        await expect(dashboard.locator('#admin-overview-last-snapshot')).toContainText(committedTime);
        await expect(range('14')).toBeFocused();
        const toast = page.locator('#admin-livewire-error-toast');
        await expect(toast).toBeVisible();
        await toast.getByRole('button', { name: 'Đóng thông báo lỗi', exact: true }).click();
        await expect(toast).toBeHidden();

        const refreshButton = dashboard.getByRole('button', { name: 'Cập nhật dữ liệu', exact: true });
        const refresh = arm('$refresh');
        await refreshButton.focus();
        await refreshButton.press('Enter');
        await refresh.started;
        await expect(masks.first()).toBeVisible();
        await expect(refreshButton).toBeDisabled();
        await expect(refreshButton).toBeFocused();
        await expect(range('7')).toHaveAttribute('aria-pressed', 'true');
        refresh.release();
        expect(await refresh.completed).toBe('released');
        await expect(refreshButton).toBeEnabled();
        await expect(masks).toHaveCount(0);
        await expect(refreshButton).toBeFocused();
        await expect(dashboard.locator('#admin-overview-last-snapshot')).not.toContainText('Không cập nhật được');

        // Native URL/history synchronization remains authoritative after the mounted read.
        await page.goBack();
        await expect(range('30')).toHaveAttribute('aria-pressed', 'true');
        await expect(plot).toHaveAttribute('aria-valuemax', '30');
        await page.goForward();
        await expect(range('7')).toHaveAttribute('aria-pressed', 'true');
        await expect(plot).toHaveAttribute('aria-valuemax', '7');

        const late = arm('setDays', '90');
        late.allowCancelled = true;
        await range('90').click();
        await late.started;
        await expect(masks.first()).toBeVisible();
        await expect(quickNav).toBeVisible();
        await quickNav.click(); // actual authorized existing anchor, not fabricated navigation.
        await expect(page).toHaveURL(quickUrl);
        await expect(dashboard).toHaveCount(0);
        const destinationHeading = page.getByRole('heading', { level: 1 });
        await expect(destinationHeading).toBeVisible();
        const destinationText = await destinationHeading.textContent();
        late.release();
        expect(['released', 'cancelled']).toContain(await late.completed);
        await expect(page).toHaveURL(quickUrl);
        await expect(destinationHeading).toHaveText(destinationText);
        await expect(dashboard).toHaveCount(0);
        expect(blockedUnsafe).toEqual([]);
        expect(errors.filter(error => error.startsWith('pageerror:'))).toEqual([]);
    } finally {
        currentGate?.release();
        await context.close();
    }
});

test('Dashboard direct authorized wallet link uses the same native table projection', async ({ browser }, info) => {
    test.skip(info.project.name === 'tablet', 'Desktop and phone acceptance');
    const mobile = info.project.name === 'mobile';
    const context = await browser.newContext({
        storageState: auth.statePath,
        viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 },
        userAgent: mobile && browser.browserType().name() === 'webkit' ? devices['iPhone 13'].userAgent : undefined,
        isMobile: mobile, hasTouch: mobile, deviceScaleFactor: 1,
        locale: 'vi-VN', reducedMotion: 'reduce', colorScheme: mobile ? 'dark' : 'light',
    });
    const page = await context.newPage();
    const errors = trackErrors(page);
    context.setDefaultTimeout(15_000);
    const walletPath = '/admin/wallet-transactions';
    const target = url => url.origin === origin.origin && url.pathname === walletPath;
    let release, finished;
    const held = new Promise(resolve => { release = resolve; });
    const terminal = new Promise(resolve => { finished = resolve; });
    const state = { requests: 0, status: null };
    const blockExternal = async route => {
        const url = new URL(route.request().url());
        if (! ['localhost', '127.0.0.1'].includes(url.hostname) || url.port !== origin.port) return route.abort('blockedbyclient');
        if (route.request().method() === 'POST' && !url.pathname.includes('/livewire')) return route.abort('blockedbyclient');
        return route.continue();
    };
    const holdWallet = async route => {
        const request = route.request();
        if (request.method() !== 'GET' || request.headers()['x-livewire-navigate'] !== '1') return route.fallback();
        state.requests++;
        if (state.requests > 1) return route.fallback();
        try {
            const response = await route.fetch({ maxRedirects: 0, timeout: 15_000 });
            state.status = response.status();
            await held;
            await route.fulfill({ response });
        } finally {
            finished();
        }
    };
    try {
        await page.route('**/*', blockExternal);
        await page.route(target, holdWallet);
        await page.goto(new URL('/admin', origin).href);
        await waitRuntime(page);
        const link = page.locator('[data-admin-page="overview"] aside.admin-rail').getByRole('link', { name: 'Mở sổ cái ví', exact: true });
        await expect(link).toBeVisible();
        await expect(link).toHaveAttribute('href', /\/admin\/wallet-transactions$/);
        const raw = await link.getAttribute('data-admin-loading-region');
        expect(raw, 'The actual direct anchor owns its static native Wallet descriptor').toBeTruthy();
        const metadata = JSON.parse(Buffer.from(raw, 'base64').toString('utf8'));
        const sidebar = page.locator('.fi-main-sidebar a.fi-sidebar-item-btn[href$="/admin/wallet-transactions"]').first();
        const sidebarRaw = await sidebar.evaluate(element => element.closest('[data-admin-loading-region]')?.getAttribute('data-admin-loading-region') ?? null);
        expect(sidebarRaw).toBe(raw);
        expect(metadata.kind).toBe('table');
        expect(metadata.preferencesKey).toBe('wallet-transactions');
        expect(metadata.densityFamily).toBe('finance');
        expect(metadata.columns.filter(column => !column.hiddenByDefault)).toHaveLength(8);
        expect(metadata.columns.filter(column => column.hiddenByDefault).map(column => column.preferenceKey)).toEqual(['balance_before', 'creator.name']);
        await info.attach('wallet-direct-static-metadata', { body: JSON.stringify(metadata), contentType: 'application/json' });
        await page.screenshot({ path: info.outputPath('dashboard-wallet-direct-before-' + info.project.name + '.png'), fullPage: true });

        await link.click();
        await expect.poll(() => state.status, { timeout: 15_000 }).toBe(200);
        expect(state.requests).toBe(1);
        const frame = page.locator('#admin-navigation-status');
        await expect(frame).toBeVisible();
        await expect(frame).toHaveAttribute('data-admin-skeleton-scope', 'main');
        await expect(frame).toHaveAttribute('data-admin-skeleton-archetype', 'table');
        const shape = frame.locator('[data-admin-loading-shape="table"]');
        await expect(shape).toBeVisible();
        await expect(shape).toHaveAttribute('aria-hidden', 'true');
        await expect(shape.locator('a,button,input,select,textarea,[tabindex]')).toHaveCount(0);
        await expect(frame.locator('[role="status"]')).toHaveCount(1);
        const row = shape.locator('.admin-loading-table tbody > .fi-ta-row').first();
        await expect(row.locator('td[data-admin-loading-track]')).toHaveCount(8);
        await expect(row.locator('td.admin-loading-table-action-cell')).toHaveCount(1);
        await expect(page).toHaveURL(url => url.pathname === '/admin');
        await page.screenshot({ path: info.outputPath('dashboard-wallet-direct-held-' + info.project.name + '.png'), fullPage: true });
        release();
        await terminal;
        await expect(page).toHaveURL(url => url.pathname === walletPath);
        await expect(frame).toHaveCount(0);
        const ready = page.locator('main .fi-ta').first();
        await expect(ready).toHaveAttribute('data-admin-loading-ready', 'table');
        await expect(ready.locator('.fi-ta-content-ctn > .fi-ta-table:not(.admin-loading-table) tbody > .fi-ta-row').first()).toBeVisible();
        await page.screenshot({ path: info.outputPath('dashboard-wallet-direct-ready-' + info.project.name + '.png'), fullPage: true });
        expect(errors.filter(error => error.startsWith('pageerror:'))).toEqual([]);
    } finally {
        release();
        if (state.requests) await terminal;
        await page.unroute(target, holdWallet);
        await context.close();
    }
});
