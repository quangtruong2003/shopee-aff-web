import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, gotoAdmin, openAdminContext, waitRuntime } from './admin-v2-helpers.mjs';

// These are real application routes in the disposable V2 SQLite fixture. Do
// not replace their HTML with test mockups or warm the measured navigation
// in the same context used for its ready baseline.
const pilot = [
    { id: 'M17c', index: '/admin/affiliate-accounts', target: /\/admin\/affiliate-accounts\/create$/, purpose: 'create' },
    { id: 'M17e', index: '/admin/affiliate-accounts', target: /\/admin\/affiliate-accounts\/\d+\/edit$/, purpose: 'edit' },
    { id: 'M18v', index: '/admin/converted-links', target: /\/admin\/converted-links\/\d+$/, purpose: 'detail' },
];

const profiles = [
    { tag: 'desktop-light', viewport: { width: 1440, height: 900 }, colorScheme: 'light' },
    { tag: 'mobile-dark', viewport: { width: 390, height: 844 }, colorScheme: 'dark', isMobile: true, hasTouch: true },
];

const READY = '[data-admin-loading-ready="schema"]';
const PENDING = '#admin-navigation-status [data-admin-loading-shape="schema"]';
const safeLivewireMethods = new Set(['__lazyLoad', 'mountAction', 'unmountAction', '$commit', 'pullNotifications']);

let auth;
test.beforeAll(async ({ browser }) => {
    auth = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE
        ? { statePath: process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE, cleanup() {} }
        : await createV2AuthState(browser);
});
test.afterAll(() => auth?.cleanup());

function gate(predicate, { fetchResponse = false } = {}) {
    let markStarted, release, markCompleted;
    const started = new Promise(resolve => { markStarted = resolve; });
    const hold = new Promise(resolve => { release = resolve; });
    const completed = new Promise(resolve => { markCompleted = resolve; });
    let hits = 0;
    let status = null;
    return {
        started, completed, release, hits: () => hits, responseStatus: () => status,
        async waitStarted() {
            let timeout;
            try {
                await Promise.race([started, new Promise((_, reject) => {
                    timeout = setTimeout(() => reject(new Error('Expected real fixture request was not observed')), 12_000);
                })]);
            } finally { clearTimeout(timeout); }
        },
        async maybeHold(route, methods) {
            if (!predicate(route.request(), methods)) return false;
            hits++;
            // A duplicate transition must not hang the fixture or produce a
            // second real response while the first is still held.
            if (hits !== 1) {
                await route.abort();
                return true;
            }
            // For a superseded navigation, hold the genuine server response,
            // not a fabricated HTML body or an artificial app-side delay.
            const response = fetchResponse ? await route.fetch({ maxRedirects: 0 }) : null;
            status = response?.status() ?? null;
            markStarted();
            try {
                await hold;
                if (response) await route.fulfill({ response }).catch(() => {});
                else await route.continue().catch(() => {});
            } finally { markCompleted(); }
            return true;
        },
    };
}

async function safeFixtureGuard(context, held = null) {
    const blocked = [];
    const calls = [];
    const loopback = new Set([ORIGIN, ORIGIN.replace('localhost', '127.0.0.1')]);
    await context.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (!loopback.has(url.origin)) return route.abort();
        let methods = [];
        if (request.method() !== 'GET' && request.method() !== 'HEAD') {
            // This regression must never submit a form, adjust an actual wallet,
            // contact Shopee/Telegram, or confirm a financial/admin action.
            if (request.method() !== 'POST' || !url.pathname.includes('livewire')) {
                blocked.push({ method: request.method(), path: url.pathname });
                return route.abort();
            }
            let components;
            try {
                components = request.postDataJSON().components || [];
            } catch {
                blocked.push({ method: 'POST', path: url.pathname, badPayload: true });
                return route.abort();
            }
            methods = components.flatMap(component => (component.calls || []).map(call => call.method));
            const changedFields = components.flatMap(component => Object.keys(component.updates || {}));
            calls.push(...methods);
            if (changedFields.length || methods.some(method => !safeLivewireMethods.has(method))) {
                blocked.push({ methods, changedFields });
                return route.abort();
            }
        }
        if (held && await held.maybeHold(route, methods)) return;
        return route.continue();
    });
    return { blocked, calls };
}

// Use links that the authenticated native index actually rendered. Do not
// synthesize a data attribute, navigate directly to an invented href, or
// call an action that is hidden for this user.
async function destinationLink(page, target) {
    const anchors = page.locator('main a[href]');
    const candidates = [];
    for (const candidate of await anchors.all()) {
        const href = await candidate.getAttribute('href');
        if (!href) continue;
        const url = new URL(href, ORIGIN);
        if (url.origin === ORIGIN && target.test(url.pathname)) candidates.push({ candidate, url });
    }
    expect(candidates.length, 'Native resource returned no authorized destination href').toBeGreaterThan(0);
    for (const entry of candidates) {
        if (await entry.candidate.isVisible()) return entry;
    }
    const first = candidates[0];
    const dropdown = first.candidate.locator('xpath=ancestor::*[contains(concat(" ", normalize-space(@class), " "), " fi-dropdown ")][1]');
    const trigger = dropdown.locator('.fi-dropdown-trigger button').first();
    await expect(trigger, 'Authorized href is not reachable via a native action').toBeVisible();
    await trigger.click();
    await expect(first.candidate).toBeVisible();
    return first;
}

async function readProjection(anchor) {
    const encoded = await anchor.evaluate(el => {
        const owner = el.closest('[data-admin-loading-region]');
        if (!owner || (owner !== el && el.parentElement !== owner)) return null;
        return owner.getAttribute('data-admin-loading-region');
    });
    expect(encoded, 'Rendered navigation anchor must own its pure layout contract').toBeTruthy();
    const raw = Buffer.from(encoded, 'base64').toString('utf8');
    const projection = JSON.parse(raw);
    // Known fixture values, secret/record field names and values and URLs are
    // not geometry. Never snapshot a real credential/cookie into an artifact.
    expect(raw).not.toMatch(/Browser fixture|17335480149|browser-desktop@example\.test|123400001234|default_sub[123]|bank_account_number|confirmation_password|https?:\/\//i);
    expect(JSON.stringify(projection)).not.toContain('/admin/');
    return projection;
}

function authoredMeasurementLiterals(projection) {
    const literals = new Set();
    function visit(nodes) {
        if (!Array.isArray(nodes)) return;
        for (const node of nodes) {
            for (const key of ['heading', 'description', 'label', 'helper']) {
                if (typeof node[key] === 'string' && node[key].trim()) literals.add(node[key].trim());
            }
            visit(node.children);
        }
    }
    visit(projection.nodes);
    return literals;
}

async function readLandmarks(root) {
    return root.evaluate(el => {
        const shown = node => Boolean(node && node.getBoundingClientRect().width > 0 && node.getBoundingClientRect().height > 0 && window.getComputedStyle(node).display !== 'none');
        const section = [...el.querySelectorAll('.fi-section')].find(shown);
        const header = section?.querySelector('.fi-section-header');
        const grid = section?.querySelector('.fi-section-content.fi-grid, .fi-section-content > .fi-grid');
        const firstSlot = grid && [...grid.children].find(shown);
        const rootRect = el.getBoundingClientRect();
        function box(node) {
            if (!shown(node)) return null;
            const rect = node.getBoundingClientRect();
            const css = window.getComputedStyle(node);
            return {
                x: rect.x, y: rect.y - rootRect.y, width: rect.width, height: rect.height,
                background: css.backgroundColor, border: css.borderTopColor, radius: css.borderTopLeftRadius,
                columnGap: css.columnGap, rowGap: css.rowGap, tracks: css.gridTemplateColumns,
            };
        }
        return {
            root: box(el), section: box(section), header: box(header), grid: box(grid), firstSlot: box(firstSlot),
            overflow: document.documentElement.scrollWidth - window.innerWidth,
        };
    });
}

function near(pending, ready, tolerance, label) {
    expect(Math.abs(pending - ready), label + ': ' + pending + ' vs ' + ready).toBeLessThanOrEqual(tolerance);
}

function assertLandmarks(pending, ready, label, purpose) {
    for (const name of ['root', 'section', 'header', 'grid', 'firstSlot']) {
        expect(ready[name], label + ' missing real ready ' + name).toBeTruthy();
        expect(pending[name], label + ' missing pending ' + name).toBeTruthy();
        near(pending[name].x, ready[name].x, 2, label + ' ' + name + ' x');
        near(pending[name].width, ready[name].width, 2, label + ' ' + name + ' width');
        near(pending[name].y, ready[name].y, 4, label + ' ' + name + ' block-start');
    }
    near(pending.header.height, ready.header.height, 4, label + ' stable header height');
    if (purpose !== 'detail') near(pending.firstSlot.height, ready.firstSlot.height, 4, label + ' first form slot height');
    expect(pending.section.background, label + ' section surface').toBe(ready.section.background);
    expect(pending.section.border, label + ' section border').toBe(ready.section.border);
    expect(pending.section.radius, label + ' section radius').toBe(ready.section.radius);
    expect(pending.grid.columnGap, label + ' grid column gap').toBe(ready.grid.columnGap);
    expect(pending.grid.rowGap, label + ' grid row gap').toBe(ready.grid.rowGap);
    const trackWidths = raw => [...raw.matchAll(/([\d.]+)px/g)].map(match => Number(match[1]));
    const a = trackWidths(pending.grid.tracks);
    const b = trackWidths(ready.grid.tracks);
    expect(a.length, label + ' responsive grid tracks').toBe(b.length);
    expect(a.length, label + ' real grid has no tracks').toBeGreaterThan(0);
    a.forEach((value, i) => near(value, b[i], 2, label + ' track ' + i));
    expect(pending.overflow, label + ' horizontal overflow while loading').toBeLessThanOrEqual(1);
    expect(ready.overflow, label + ' horizontal overflow when ready').toBeLessThanOrEqual(1);
    // Total heights and dynamic content below the first stable landmarks may
    // differ; don't turn a conditional field into a fake row merely to pass.
}

async function instrumentTime(page) {
    await page.evaluate(() => {
        const metrics = { started: null, shown: null, hidden: null, committed: null };
        window.__resourceSkeletonTestMetrics = metrics;
        document.addEventListener('livewire:navigate', () => { metrics.started ??= performance.now(); }, { once: true });
        document.addEventListener('livewire:navigated', () => { metrics.committed ??= performance.now(); }, { once: true });
        const frame = () => {
            const shape = document.querySelector('#admin-navigation-status [data-admin-loading-shape="schema"]');
            let visible = Boolean(shape && shape.getBoundingClientRect().width > 0 && shape.getBoundingClientRect().height > 0);
            for (let node = shape; node && visible; node = node.parentElement) {
                const css = window.getComputedStyle(node);
                visible = css.visibility !== 'hidden' && css.display !== 'none' && Number(css.opacity) > 0;
            }
            if (visible && metrics.shown === null) metrics.shown = performance.now();
            if (!visible && metrics.shown !== null) metrics.hidden ??= performance.now();
            if (metrics.committed === null || metrics.hidden === null) window.requestAnimationFrame(frame);
        };
        window.requestAnimationFrame(frame);
    });
}

for (const profile of profiles) {
    for (const scenario of pilot) {
        test(scenario.id + ' shared native schema loads in its real geometry (' + profile.tag + ')', async ({ browser }, testInfo) => {
            test.skip(!['desktop', 'webkit390'].includes(testInfo.project.name), 'Exact viewports are exercised explicitly.');
            const source = await openAdminContext(browser, { authState: auth.statePath, ...profile });
            let baseline;
            let hold;
            try {
                // Initially the fixture has only an ordinary real index and
                // registered anchor. The destination has not been cached.
                const state = await safeFixtureGuard(source.context);
                await gotoAdmin(source.page, scenario.index);
                const { candidate: anchor, url } = await destinationLink(source.page, scenario.target);
                const projection = await readProjection(anchor);
                const literals = authoredMeasurementLiterals(projection);
                expect(literals.size, 'Pure descriptor must derive static measurement literals from the ready schema').toBeGreaterThan(0);
                const target = url.pathname + url.search;
                const sourceUrl = source.page.url();

                baseline = await openAdminContext(browser, { authState: auth.statePath, ...profile });
                const baselineState = await safeFixtureGuard(baseline.context);
                await gotoAdmin(baseline.page, target);
                const ready = baseline.page.locator(READY);
                await expect(ready).toHaveCount(1);
                await expect(ready).toBeVisible();
                await expect(baseline.page.locator(PENDING)).toHaveCount(0);
                if (scenario.purpose === 'detail') {
                    expect(await ready.locator('.fi-in-entry').count()).toBeGreaterThan(0);
                } else {
                    expect(await ready.locator('input:not([type="hidden"])').count()).toBeGreaterThan(0);
                }
                const readyText = await ready.evaluate(el => (el.textContent || '').replace(/\s+/g, ' ').trim());
                const unknownReadyLiterals = [...literals].filter(value => !readyText.includes(value.replace(/\s+/g, ' ')));
                expect(unknownReadyLiterals.length, 'Every descriptor measurement literal must be present in the actual ready schema').toBe(0);
                const baselineMetrics = await readLandmarks(ready);
                await baseline.page.screenshot({ path: testInfo.outputPath(scenario.id + '-ready-baseline.png') });
                expect(baselineState.blocked).toEqual([]);
                expect(baseline.errors.filter(error => error.startsWith('pageerror:'))).toEqual([]);

                hold = gate(request => {
                    const requestUrl = new URL(request.url());
                    return request.method() === 'GET' && requestUrl.pathname === url.pathname
                        && requestUrl.search === url.search && request.headers()['x-livewire-navigate'] === '1';
                });
                // Replace only this context's previously installed guard so
                // the exact destination GET can be held under the same rules.
                await source.context.unroute('**/*');
                const guarded = await safeFixtureGuard(source.context, hold);
                await source.page.screenshot({ path: testInfo.outputPath(scenario.id + '-source.png') });
                await instrumentTime(source.page);
                await anchor.focus();
                const opened = anchor.press('Enter');
                await hold.waitStarted();

                const pending = source.page.locator(PENDING);
                await expect(source.page.locator('#admin-navigation-status').getByRole('status')).toHaveCount(1);
                await expect(pending).toHaveCount(1, { timeout: 4_000 });
                await expect(pending).toBeVisible();
                await expect(pending).toHaveAttribute('data-admin-loading-schema-purpose', scenario.purpose);
                const inspection = await pending.evaluate(el => {
                    const walker = document.createTreeWalker(el, window.NodeFilter.SHOW_TEXT);
                    const measurement = [];
                    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
                        const value = node.nodeValue?.trim();
                        if (!value) continue;
                        const owner = node.parentElement;
                        measurement.push({
                            value,
                            sourceLayoutMeasure: Boolean(owner?.closest('.admin-loading-layout-measure')),
                            hidden: owner ? window.getComputedStyle(owner).visibility === 'hidden' : false,
                        });
                    }
                    return {
                        hidden: Boolean(el.closest('[aria-hidden="true"]')),
                        inert: Boolean(el.closest('[inert]')),
                        controls: el.querySelectorAll('a[href],form,button,input,textarea,select,[contenteditable="true"],[role="button"],[role="textbox"],[tabindex]:not([tabindex="-1"])').length,
                        measurement,
                    };
                });
                expect({ hidden: inspection.hidden, inert: inspection.inert, controls: inspection.controls })
                    .toEqual({ hidden: true, inert: true, controls: 0 });
                expect(inspection.measurement.length, 'Skeleton must retain source-owned intrinsic measurement text').toBeGreaterThan(0);
                const unknown = inspection.measurement.filter(item =>
                    !item.sourceLayoutMeasure || !item.hidden || !literals.has(item.value));
                expect(unknown.length, 'Only source-owned static, visually hidden descriptor text may exist in a pending region').toBe(0);
                await expect(source.page).toHaveURL(sourceUrl);
                const oldPage = source.page.locator('main > .fi-page:not(#admin-navigation-status)');
                await expect(oldPage).toHaveAttribute('inert', '');
                for (let i = 0; i < 7; i++) {
                    await source.page.keyboard.press('Tab');
                    expect(await source.page.evaluate(() => Boolean(document.activeElement?.closest('[inert], [data-admin-loading-shape]'))),
                        'Tab must never enter source stale controls or decorative destination shape').toBe(false);
                }
                const pendingMetrics = await readLandmarks(pending);
                await source.page.screenshot({ path: testInfo.outputPath(scenario.id + '-pending.png') });
                assertLandmarks(pendingMetrics, baselineMetrics, scenario.id + ' ' + profile.tag, scenario.purpose);
                await testInfo.attach(scenario.id + '-metrics', {
                    body: JSON.stringify({ pending: pendingMetrics, ready: baselineMetrics }, null, 2), contentType: 'application/json',
                });
                hold.release();
                await opened;
                await expect(source.page).toHaveURL(url.href);
                await waitRuntime(source.page);
                await expect(source.page.locator(READY)).toBeVisible();
                await expect(source.page.locator(PENDING)).toHaveCount(0);
                await expect(source.page.locator('[data-admin-skel-locked]')).toHaveCount(0);
                expect(hold.hits(), 'Exactly one real target request').toBe(1);
                const times = await source.page.evaluate(() => window.__resourceSkeletonTestMetrics);
                for (const key of ['started', 'shown', 'hidden', 'committed']) expect(times[key], key).not.toBeNull();
                expect(times.shown - times.started, 'No premature decorative flash').toBeGreaterThanOrEqual(150);
                expect(times.hidden - times.committed, 'Remove visual skeleton within the R4/R5 window').toBeLessThanOrEqual(150);
                await source.page.screenshot({ path: testInfo.outputPath(scenario.id + '-ready.png') });
                expect(state.blocked).toEqual([]);
                expect(guarded.blocked).toEqual([]);
                expect(source.errors.filter(error => error.startsWith('pageerror:'))).toEqual([]);
            } finally {
                hold?.release();
                await baseline?.context.close();
                await source.context.close();
            }
        });
    }

    test('M25 native edit dialog waits for its authorized mount, never a fabricated dialog (' + profile.tag + ')', async ({ browser }, testInfo) => {
        test.skip(!['desktop', 'webkit390'].includes(testInfo.project.name), 'Exact viewports are exercised explicitly.');
        const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath, ...profile });
        const held = gate((request, methods) => request.method() === 'POST' && methods.includes('mountAction'));
        const readOnly = await safeFixtureGuard(context, held);
        try {
            await gotoAdmin(page, '/admin/article-categories');
            const row = page.locator('.fi-ta-row').filter({ hasText: 'browser-topic' });
            const edit = row.getByRole('button', { name: 'Chỉnh sửa', exact: true });
            const modal = page.locator('.fi-modal-window:visible').last();
            await expect(edit).toBeVisible();
            await edit.focus();
            const opened = edit.press('Enter');
            await held.waitStarted();
            await expect.poll(() => edit.evaluate(el => {
                const local = el.parentElement;
                return el.matches(':disabled,[aria-disabled="true"],[aria-busy="true"],[data-loading]')
                    || Boolean(local?.matches('[aria-busy="true"],[data-loading]'));
            }), { timeout: 4_000, message: 'Only the actual action trigger must signal pending mount' }).toBe(true);
            await expect(modal).toHaveCount(0);
            await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
            await expect(page.locator('.fi-ta-content-ctn')).not.toHaveAttribute('inert', '');
            await page.screenshot({ path: testInfo.outputPath('M25-actual-action-pending.png') });
            held.release();
            await opened;
            await expect(modal).toBeVisible();
            await expect(modal.getByLabel(/Tên danh mục/)).toHaveValue('Chủ đề thử nghiệm');
            await expect(modal.getByLabel(/Đường dẫn/)).toHaveValue('browser-topic');
            await expect.poll(() => modal.evaluate(el => el.contains(document.activeElement))).toBe(true);
            await page.screenshot({ path: testInfo.outputPath('M25-real-dialog-ready.png') });
            await page.keyboard.press('Escape');
            await expect(modal).toBeHidden();
            await expect(edit).toBeFocused();
            await expect(page).toHaveURL(ORIGIN + '/admin/article-categories');
            await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
            expect(held.hits()).toBe(1);
            expect(readOnly.blocked).toEqual([]);
            expect(readOnly.calls.filter(method => method === 'mountAction')).toHaveLength(1);
            await expect.poll(() => readOnly.calls.filter(method => method === 'unmountAction').length).toBe(1);
            expect(errors.filter(error => error.startsWith('pageerror:'))).toEqual([]);
        } finally {
            held.release();
            await context.close();
        }
    });
}

test('a superseded native schema response cannot replace the newest authorized settings page', async ({ browser }, testInfo) => {
    test.skip(!['desktop', 'webkit390'].includes(testInfo.project.name), 'Independent race test uses the explicit desktop viewport.');
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    const target = pilot[1].target;
    const held = gate(request => {
        const url = new URL(request.url());
        return request.method() === 'GET' && target.test(url.pathname) && request.headers()['x-livewire-navigate'] === '1';
    }, { fetchResponse: true });
    const readOnly = await safeFixtureGuard(context, held);
    try {
        await gotoAdmin(page, pilot[1].index);
        const { candidate: edit } = await destinationLink(page, target);
        await readProjection(edit);
        await edit.focus();
        const openingA = edit.press('Enter');
        await held.waitStarted();
        expect(held.responseStatus(), 'The held response is a real successful resource GET').toBe(200);
        await expect(page.locator(PENDING)).toBeVisible({ timeout: 4_000 });
        // A is not yet committed. B is selected via a still-valid visible
        // navigation surface; do not simulate a synthetic user click.
        const settings = page.locator('a[href$="/admin/admin-settings"]:visible').first();
        await expect(settings).toBeVisible();
        await settings.click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await waitRuntime(page);
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
        const activeSettings = page.locator('a[href$="/admin/admin-settings"][aria-current="page"]:visible');
        // Native settings navigation may mark its actual footer entry with
        // is-active rather than aria-current, so require either authorized
        // existing route indicator, never one for the old resource route.
        const footer = page.locator('[data-admin-footer-settings].is-active');
        expect((await activeSettings.count()) + (await footer.count())).toBeGreaterThan(0);
        await page.locator('a[href$="/admin/admin-settings"]:visible').first().focus();
        const committed = await page.evaluate(() => ({
            url: window.location.href, history: window.history.length, heading: document.querySelector('h1')?.textContent,
            focusedHref: document.activeElement?.getAttribute('href'),
        }));
        held.release();
        await openingA;
        await held.completed;
        // One released real response is now allowed to arrive late. Wait for
        // UI to settle through the same observed R1 guard rather than a fake
        // HTML response or extra application delay.
        await page.evaluate(() => new Promise(resolve => window.requestAnimationFrame(() => window.requestAnimationFrame(resolve))));
        await page.waitForTimeout(600); // Observe the late response window, as in the existing A1 regression.
        await expect(page).toHaveURL(committed.url);
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
        await expect(page.locator(READY)).toHaveCount(0);
        await expect(page.locator('[data-admin-skel-locked]')).toHaveCount(0);
        expect(await page.evaluate(() => ({
            url: window.location.href, history: window.history.length, heading: document.querySelector('h1')?.textContent,
            focusedHref: document.activeElement?.getAttribute('href'),
        }))).toEqual(committed);
        expect((await activeSettings.count()) + (await footer.count())).toBeGreaterThan(0);
        expect(held.hits()).toBe(1);
        expect(readOnly.blocked).toEqual([]);
        expect(errors.filter(error => error.startsWith('pageerror:'))).toEqual([]);
        await page.screenshot({ path: testInfo.outputPath('M17e-stale-response-ignored.png') });
    } finally {
        held.release();
        await context.close();
    }
});


for (const profile of profiles) {
    test('M17c empty fixture header and empty-state create anchors each own the native schema (' + profile.tag + ')', async ({ browser }, testInfo) => {
        test.skip(!['desktop', 'webkit390'].includes(testInfo.project.name), 'Exact viewports are exercised explicitly.');
        test.skip(process.env.BROWSER_TEST_EMPTY_AFFILIATE !== '1', 'Runs against the dedicated V2 fixture with no Affiliate account seed.');
        let baseline;
        let baselineMetrics;
        try {
            for (const entryPoint of ['header', 'empty-state']) {
                const source = await openAdminContext(browser, { authState: auth.statePath, ...profile });
                let held;
                try {
                    const initialGuard = await safeFixtureGuard(source.context);
                    await gotoAdmin(source.page, pilot[0].index);
                    const empty = source.page.locator('.fi-ta-empty-state');
                    await expect(empty).toBeVisible();
                    await expect(empty).toContainText('Chưa có tài khoản Affiliate nào');
                    await expect(source.page.locator('.fi-ta-row')).toHaveCount(0);
                    const emptyLink = empty.getByRole('link', { name: 'Tạo tài khoản Affiliate', exact: true });
                    const headerLink = source.page.locator('main .fi-header a[href$="/admin/affiliate-accounts/create"]');
                    await expect(emptyLink).toHaveCount(1);
                    await expect(headerLink).toHaveCount(1);
                    // Both are real, separately authored, policy-authorized anchors;
                    // an identical href elsewhere must not compensate for missing
                    // metadata on either anchor itself.
                    const headerProjection = await readProjection(headerLink);
                    const emptyProjection = await readProjection(emptyLink);
                    expect(headerProjection).toEqual(emptyProjection);
                    expect(emptyProjection.purpose).toBe('create');

                    const anchor = entryPoint === 'header' ? headerLink : emptyLink;
                    if (!(await anchor.isVisible())) {
                        const dropdown = anchor.locator('xpath=ancestor::*[contains(concat(" ", normalize-space(@class), " "), " fi-dropdown ")][1]');
                        const trigger = dropdown.locator('.fi-dropdown-trigger button').first();
                        await expect(trigger).toBeVisible();
                        await trigger.click();
                    }
                    await expect(anchor).toBeVisible();
                    const href = await anchor.getAttribute('href');
                    const target = new URL(href, ORIGIN);
                    expect(target.origin).toBe(ORIGIN);
                    expect(pilot[0].target.test(target.pathname)).toBe(true);

                    if (!baseline) {
                        baseline = await openAdminContext(browser, { authState: auth.statePath, ...profile });
                        const readyGuard = await safeFixtureGuard(baseline.context);
                        await gotoAdmin(baseline.page, target.pathname + target.search);
                        const ready = baseline.page.locator(READY);
                        await expect(ready).toHaveCount(1);
                        await expect(ready).toBeVisible();
                        baselineMetrics = await readLandmarks(ready);
                        await baseline.page.screenshot({ path: testInfo.outputPath('M17c-empty-ready-baseline.png') });
                        expect(readyGuard.blocked).toEqual([]);
                        expect(baseline.errors.filter(error => error.startsWith('pageerror:'))).toEqual([]);
                    }

                    held = gate(request => {
                        const url = new URL(request.url());
                        return request.method() === 'GET' && url.pathname === target.pathname && url.search === target.search
                            && request.headers()['x-livewire-navigate'] === '1';
                    });
                    await source.context.unroute('**/*');
                    const guarded = await safeFixtureGuard(source.context, held);
                    await source.page.screenshot({ path: testInfo.outputPath(entryPoint + '-source.png') });
                    const opening = anchor.click();
                    await held.waitStarted();
                    const pending = source.page.locator(PENDING);
                    await expect(pending).toBeVisible();
                    await expect(pending).toHaveAttribute('data-admin-loading-schema-purpose', 'create');
                    const pendingMetrics = await readLandmarks(pending);
                    await source.page.screenshot({ path: testInfo.outputPath(entryPoint + '-pending.png') });
                    assertLandmarks(pendingMetrics, baselineMetrics, 'M17c empty fixture ' + entryPoint + ' ' + profile.tag, 'create');
                    await testInfo.attach(entryPoint + '-metrics', {
                        body: JSON.stringify({ pending: pendingMetrics, ready: baselineMetrics }, null, 2), contentType: 'application/json',
                    });
                    held.release();
                    await opening;
                    await expect(source.page).toHaveURL(target.href);
                    await waitRuntime(source.page);
                    await expect(source.page.locator(READY)).toBeVisible();
                    await expect(source.page.locator(PENDING)).toHaveCount(0);
                    await expect(source.page.locator('[data-admin-skel-locked]')).toHaveCount(0);
                    expect(held.hits()).toBe(1);
                    expect(initialGuard.blocked).toEqual([]);
                    expect(guarded.blocked).toEqual([]);
                    expect(source.errors.filter(error => error.startsWith('pageerror:'))).toEqual([]);
                    await source.page.screenshot({ path: testInfo.outputPath(entryPoint + '-ready.png') });
                } finally {
                    held?.release();
                    await source.context.close();
                }
            }
        } finally {
            await baseline?.context.close();
        }
    });
}
