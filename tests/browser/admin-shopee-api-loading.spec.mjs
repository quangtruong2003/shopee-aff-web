import { expect, test } from '@playwright/test';
import { randomBytes } from 'node:crypto';

const fixtureHeader = 'X-Browser-Shopee-Api-Fixture';

function fixtureClient() {
    return '2001:db8:0:0:' + randomBytes(8).toString('hex').match(/.{4}/g).join(':');
}

async function openOfferPage(page, origin, projectName) {
    await page.goto(new URL('/admin/login', origin).href);
    await page.getByLabel('Email quản trị').fill(`browser-admin-${projectName}@example.test`);
    await page.getByRole('button', { name: 'Tiếp tục' }).click();
    const password = page.locator('input[autocomplete=current-password]');
    await expect(password).toBeVisible();
    await password.fill('browser-fixture-123');
    await page.getByRole('button', { name: 'Đăng nhập', exact: true }).click();
    await expect(page).toHaveURL(/\/admin\/?$/);
    // A deliberate fixture navigation must not cancel unrelated lazy notification hydration.
    const notificationsSettled = () => page.waitForFunction(() => window.Livewire?.all().some(component =>
        component.snapshot.memo.name === 'Filament\\Livewire\\DatabaseNotifications' && component.snapshot.memo.lazyLoaded !== false));
    await notificationsSettled();
    await page.goto(new URL('/admin/shopee-api-data', origin).href);
    await notificationsSettled();
}

function deferred() {
    let release;
    const promise = new Promise(resolve => { release = resolve; });
    return { promise, release };
}

test('Shopee API offer skeleton uses actual table cells and only current result', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(120_000);
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    await page.emulateMedia({ colorScheme: testInfo.project.name === 'mobile' ? 'dark' : 'light' });
    const pageErrors = [];
    page.on('pageerror', error => pageErrors.push(error.message));

    let nextHeld;
    let checks = 0;
    let captureNext = false;
    let replayCachedNext = false;
    let cachedResponse;
    let cachedDeliveries = 0;
    const client = fixtureClient();
    const holdNext = (abort = false) => {
        const observed = deferred();
        const gate = deferred();
        nextHeld = { observed, gate, abort };
        return { observed: observed.promise, release: gate.release };
    };

    await page.route('**/*', async route => {
        const req = route.request();
        const url = new URL(req.url());
        // Only the disposable application and its assets may be contacted by this test.
        if (! ['localhost', '127.0.0.1'].includes(url.hostname) || url.port !== origin.port) {
            return route.abort('blockedbyclient');
        }
        const headers = { ...req.headers(), [fixtureHeader]: 'offers-read-v1', 'x-browser-fixture-client': client };
        if (req.method() === 'POST' && url.pathname.includes('/livewire') &&
            req.postDataJSON()?.components?.some(component => component.calls?.some(call => call.method === 'runOffers'))) {
            checks++;
            if (nextHeld) {
                const held = nextHeld;
                nextHeld = null;
                held.observed.release();
                await held.gate.promise;
                if (held.abort) return route.abort('failed');
            }
            if (replayCachedNext) {
                replayCachedNext = false;
                cachedDeliveries++;
                return route.fulfill(cachedResponse);
            }
            if (captureNext) {
                captureNext = false;
                const response = await route.fetch({ headers, maxRedirects: 0 });
                expect(response.ok()).toBe(true);
                // Cache a real, same-component authorized fixture response; do not fabricate its snapshot.
                cachedResponse = { status: response.status(), contentType: 'application/json', body: await response.text() };
                return route.fulfill(cachedResponse);
            }
        }
        return route.continue({ headers });
    });

    await openOfferPage(page, origin, testInfo.project.name);
    const panel = page.getByRole('tabpanel');
    const tabs = page.getByRole('tablist', { name: 'API Shopee' });
    const keyword = panel.getByRole('textbox', { name: 'Từ khóa (tùy chọn)' });
    const submit = panel.getByRole('button', { name: 'Tra cứu ưu đãi', exact: true });
    const result = panel.locator('[data-offer-results]');
    const tableHost = result.locator('[data-offer-table-host]');
    const table = tableHost.locator('table.alt-table');
    const mask = table.locator('tbody [data-admin-pending-value] > .admin-shimmer[aria-hidden="true"]:visible');
    const headingNames = ['Tên / Sản phẩm', 'ID', 'Giá', 'Hoa hồng', 'Link'];

    const geometry = locator => locator.evaluate(el => {
        const r = el.getBoundingClientRect();
        return { x: r.x, y: r.y + window.scrollY, width: r.width, height: r.height };
    });
    const taskControls = () => Promise.all([tabs, keyword, submit].map(geometry));
    const assertTaskStable = async baseline => {
        const current = await taskControls();
        current.forEach((box, i) => {
            for (const dim of ['x','y','width','height']) expect(Math.abs(box[dim] - baseline[i][dim])).toBeLessThanOrEqual(1);
        });
    };
    const assertHeaders = async () => expect(table.locator('thead th')).toHaveText(headingNames);
    const columnGeometry = () => table.locator('thead th, tbody tr:first-child td').evaluateAll(nodes => nodes.map(el => {
        const r = el.getBoundingClientRect();
        return { x: r.x, y: r.y + window.scrollY, width: r.width, height: r.height };
    }));
    const assertWarmColumns = async expected => {
        const actual = await columnGeometry();
        await testInfo.attach('offer-warm-actual-column-geometry', {
            body: JSON.stringify({ expected, actual }), contentType: 'application/json',
        });
        expect(actual).toHaveLength(expected.length);
        actual.forEach((cell, i) => {
            for (const dim of ['x','y','width','height']) {
                expect(Math.abs(cell[dim] - expected[i][dim]), 'Offer warm column ' + i + ' ' + dim).toBeLessThanOrEqual(1);
            }
        });
    };
    const assertNeutralBounds = async label => {
        const values = await mask.evaluateAll(decorations => decorations.map(decoration => {
            const host = decoration.parentElement, h = host.getBoundingClientRect(), r = decoration.getBoundingClientRect();
            const end = !!host.closest('td.num');
            return {
                position: window.getComputedStyle(decoration).position,
                pointerEvents: window.getComputedStyle(decoration).pointerEvents,
                realVisibility: window.getComputedStyle(host.firstElementChild).visibility,
                width: r.width, height: r.height,
                within: r.left >= h.left - 1 && r.right <= h.right + 1 && r.top >= h.top - 1 && r.bottom <= h.bottom + 1,
                alignedError: end ? Math.abs(h.right - r.right) : Math.abs(r.left - h.left),
                centerError: Math.abs((r.top + r.bottom - h.top - h.bottom) / 2),
            };
        }));
        await testInfo.attach('offer-' + label + '-neutral-decoration', { body: JSON.stringify(values), contentType: 'application/json' });
        expect(values).toHaveLength(5);
        for (const value of values) {
            expect(value.position).toBe('absolute');
            expect(value.pointerEvents).toBe('none');
            expect(value.realVisibility).toBe('hidden');
            expect(value.width).toBeGreaterThan(0);
            expect(value.height).toBeGreaterThan(0);
            expect(value.within).toBe(true);
            expect(value.alignedError).toBeLessThanOrEqual(1);
            expect(value.centerError).toBeLessThanOrEqual(1);
        }
    };
    const assertNumericMaskAlignment = async () => {
        const offsets = await table.locator('tbody td.num [data-admin-pending-value]').evaluateAll(nodes => nodes.map(el => ({
            textAlign: window.getComputedStyle(el.closest('td')).textAlign,
            endGap: el.getBoundingClientRect().right - el.querySelector('.admin-shimmer').getBoundingClientRect().right,
        })));
        expect(offsets).toHaveLength(2);
        offsets.forEach(offset => {
            expect(offset.textAlign).toBe('right');
            expect(Math.abs(offset.endGap)).toBeLessThanOrEqual(1);
        });
    };
    const screenshot = async phase => {
        const path = testInfo.outputPath(`offer-${phase}-${testInfo.project.name}.png`);
        await page.screenshot({ path });
        await testInfo.attach(`offer-${phase}`, { path, contentType: 'image/png' });
    };

    await expect(panel.getByText('Chưa có kết quả.', { exact: false })).toBeVisible();
    await keyword.fill('fixture-offer-alpha');
    const baseline = await taskControls();
    await screenshot('before');
    const cold = holdNext();
    await keyword.press('Enter');
    let pendingTable;
    let pendingHost;
    try {
        await cold.observed;
        await expect(submit).toBeDisabled();
        await expect(panel.getByText('Đang truy vấn Shopee…', { exact: false })).toBeHidden();
        await expect(result).toHaveAttribute('aria-busy', 'true');
        await expect(table).toBeVisible();
        await assertHeaders();
        await expect(mask).toHaveCount(5);
        await assertNumericMaskAlignment();
        await assertNeutralBounds('cold');
        expect(await mask.first().evaluate(el => window.getComputedStyle(el, '::after').animationName)).toBe('none');
        await expect(table.locator('tbody')).toHaveAttribute('aria-hidden', 'true');
        await expect.poll(() => table.locator('tbody').evaluate(el => el.inert)).toBe(true);
        await expect(table.getByRole('link')).toHaveCount(0);
        await expect(keyword).toBeFocused();
        expect(checks).toBe(1);
        await assertTaskStable(baseline);
        pendingTable = await table.elementHandle();
        pendingHost = await geometry(tableHost);
        await screenshot('loading');
    } finally {
        cold.release();
    }

    await expect(table.getByText('Sản phẩm kiểm thử Alpha')).toBeVisible();
    await expect(result).not.toHaveAttribute('aria-busy', 'true');
    await expect(mask).toHaveCount(0);
    await expect(table.getByRole('link', { name: 'Mở ↗' })).toHaveCount(1);
    await expect(table.getByRole('cell', { name: '123.000 đ' })).toBeVisible();
    await assertHeaders();
    expect(await table.evaluate((current, pending) => current === pending, pendingTable)).toBe(true);
    const readyHost = await geometry(tableHost);
    for (const dim of ['x','y','width']) expect(Math.abs(readyHost[dim] - pendingHost[dim])).toBeLessThanOrEqual(2);
    await assertTaskStable(baseline);
    await screenshot('ready');
    expect(checks).toBe(1);

    await keyword.fill('fixture-offer-beta');
    const warmColumns = await columnGeometry();
    const warm = holdNext(true);
    await keyword.press('Enter');
    try {
        await warm.observed;
        await expect(result).toHaveAttribute('aria-busy', 'true');
        await expect(mask).toHaveCount(5);
        await assertNumericMaskAlignment();
        await assertWarmColumns(warmColumns);
        await assertNeutralBounds('warm');
        await expect(table.getByText('Sản phẩm kiểm thử Alpha')).toBeHidden();
        await expect(table.getByRole('link')).toHaveCount(0);
        await expect(keyword).toBeFocused();
        await keyword.press('Enter');
        expect(checks).toBe(2);
    } finally {
        warm.release();
    }
    await expect(panel.getByRole('alert').filter({ hasText: 'Không nhận được kết quả mới.' })).toBeVisible();
    await expect(table).toBeHidden();
    await expect(keyword).toBeEditable();
    await expect(keyword).toBeFocused();
    await expect(submit).toBeEnabled();
    await expect(result).not.toHaveAttribute('aria-busy','true');
    expect(checks).toBe(2);
    const toast = page.locator('#admin-livewire-error-toast');
    await expect(toast).toBeVisible();
    await expect(toast.getByText('Không thể kết nối máy chủ', { exact: true })).toBeVisible();
    const closeError = toast.getByRole('button', { name: 'Đóng thông báo lỗi' });
    await expect(closeError).toBeEnabled();
    await closeError.click();
    await expect(toast).toBeHidden();
    await expect.poll(() => page.evaluate(() => !window.document.getElementById('admin-livewire-error-toast')?.contains(window.document.activeElement))).toBe(true);
    await expect(table).toBeHidden();

    // A failed query must remain rejected when the tab's actual component remounts.
    const reports = tabs.locator('#api-tab-reports');
    const offers = tabs.locator('#api-tab-offers');
    await reports.click();
    await expect(reports).toHaveAttribute('aria-selected', 'true');
    await offers.click();
    await expect(offers).toHaveAttribute('aria-selected', 'true');
    await expect(keyword).toHaveValue('fixture-offer-beta');
    await expect(table).toBeHidden();
    await expect(panel.getByRole('alert').filter({ hasText: 'Không nhận được kết quả mới.' })).toBeVisible();
    expect(checks).toBe(2);

    // A genuine long-pending read keeps its actual skeleton and one truthful SR status.
    // Native Livewire may serialize tab selection behind that read; don't invent cancellation.
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    captureNext = true;
    const inFlight = holdNext();
    await keyword.press('Enter');
    let reportsSelectedEarly;
    try {
        await inFlight.observed;
        await expect(mask).toHaveCount(5);
        expect(await mask.first().evaluate(el => window.getComputedStyle(el, '::after').animationName)).not.toBe('none');
        const beforeLong = await geometry(tableHost);
        await expect(panel.getByRole('status').filter({ hasText: 'Yêu cầu vẫn đang chờ phản hồi; chưa có kết quả mới.' })).toHaveCount(1, { timeout: 17000 });
        await expect(panel.getByText('Vẫn đang chờ dữ liệu…', { exact: true })).toBeVisible();
        await expect(mask).toHaveCount(5);
        expect(await mask.first().evaluate(el => window.getComputedStyle(el, '::after').animationName)).toBe('none');
        const afterLong = await geometry(tableHost);
        for (const dim of ['x','y','width','height']) expect(Math.abs(afterLong[dim] - beforeLong[dim])).toBeLessThanOrEqual(1);
        await screenshot('long-static');
        await reports.click();
        reportsSelectedEarly = await page.waitForFunction(() => window.document.querySelector('#api-tab-reports')?.getAttribute('aria-selected') === 'true', undefined, { timeout: 800 }).then(() => true, () => false);
        if (reportsSelectedEarly) {
            await offers.click();
            // In a runtime allowing an in-flight tab remount, old values must remain unavailable.
            const offersSelectedEarly = await page.waitForFunction(() => window.document.querySelector('#api-tab-offers')?.getAttribute('aria-selected') === 'true', undefined, { timeout: 800 }).then(() => true, () => false);
            if (offersSelectedEarly) {
                await expect(table.getByText('Sản phẩm kiểm thử Alpha')).toBeHidden();
                await expect(result).toHaveAttribute('aria-busy', 'true');
                await expect(submit).toBeDisabled();
                await keyword.press('Enter');
                expect(checks).toBe(3);
            }
        }
        expect(checks).toBe(3);
    } finally {
        inFlight.release();
    }
    if (!reportsSelectedEarly) {
        await expect(reports).toHaveAttribute('aria-selected', 'true');
        await offers.click();
    }
    await expect(offers).toHaveAttribute('aria-selected', 'true');
    await expect(table.getByText('Sản phẩm kiểm thử Beta')).toBeVisible();
    await expect(table.getByText('Sản phẩm kiểm thử Alpha')).toHaveCount(0);
    expect(checks).toBe(3);
    await testInfo.attach('native-inflight-tab', { body: JSON.stringify({ reportsSelectedEarly }), contentType: 'application/json' });

    // An immediate cached response to the same authorized fixture query cannot flash the delayed masks.
    await page.evaluate(() => {
        const region = window.document.querySelector('[data-offer-results]');
        const trace = { busyStart: null, busyEnd: null, maskSeen: false, hostCollapsed: false };
        const sample = () => {
            const now = window.performance.now();
            const busy = region.getAttribute('aria-busy') === 'true';
            if (busy && trace.busyStart === null) trace.busyStart = now;
            if (!busy && trace.busyStart !== null && trace.busyEnd === null) trace.busyEnd = now;
            const host = region.querySelector('[data-offer-table-host]').getBoundingClientRect();
            if (trace.busyStart !== null && (host.width === 0 || host.height === 0)) trace.hostCollapsed = true;
            if ([...region.querySelectorAll('tbody .admin-shimmer')].some(el => {
                const rect = el.getBoundingClientRect();
                return rect.width > 0 && rect.height > 0 && window.getComputedStyle(el).visibility !== 'hidden';
            })) trace.maskSeen = true;
        };
        const observer = new window.MutationObserver(sample);
        observer.observe(region, { attributes: true, childList: true, subtree: true });
        window.__offerFixtureTiming = { trace, observer, sample };
    });
    replayCachedNext = true;
    await keyword.press('Enter');
    await expect.poll(() => cachedDeliveries).toBe(1);
    await expect(submit).toBeEnabled();
    await expect(result).not.toHaveAttribute('aria-busy', 'true');
    const fast = await page.evaluate(() => {
        const state = window.__offerFixtureTiming;
        state.sample();
        state.observer.disconnect();
        delete window.__offerFixtureTiming;
        return state.trace;
    });
    expect(fast.busyStart).not.toBeNull();
    expect(fast.busyEnd).not.toBeNull();
    expect(fast.busyEnd - fast.busyStart, 'The fixture cached response finished before the 150ms mask threshold').toBeLessThan(150);
    expect(fast.maskSeen).toBe(false);
    expect(fast.hostCollapsed, 'A settled real table must not collapse during the fast refresh grace').toBe(false);
    await testInfo.attach('fast-cached-response', { body: JSON.stringify(fast), contentType: 'application/json' });
    expect(checks).toBe(4);

    await keyword.fill('fixture-offer-empty');
    await keyword.press('Enter');
    await expect(panel.getByText('Shopee không trả về dữ liệu phù hợp.')).toBeVisible();
    await expect(table).toBeHidden();
    await expect(mask).toHaveCount(0);
    expect(checks).toBe(5);

    await keyword.fill('fixture-offer-source-error');
    await keyword.press('Enter');
    await expect(panel.getByRole('alert').filter({ hasText: 'Shopee từ chối truy cập dữ liệu này.' })).toBeVisible();
    await expect(table).toBeHidden();
    await expect(submit).toBeEnabled();
    await expect(keyword).toBeEditable();
    expect(checks).toBe(6);
    expect(pageErrors).toEqual([]);
});


test('Shopee API offer validation cannot expose a previous successful result', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(90_000);
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    const pageErrors = [];
    page.on('pageerror', error => pageErrors.push(error.message));
    const client = fixtureClient();
    let attempts = 0;
    const isOffer = request => request.method() === 'POST' && request.url().includes('/livewire') &&
        request.postDataJSON()?.components?.some(component => component.calls?.some(call => call.method === 'runOffers'));
    await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (! ['localhost','127.0.0.1'].includes(url.hostname) || url.port !== origin.port) return route.abort('blockedbyclient');
        if (isOffer(request)) attempts++;
        return route.continue({ headers: { ...request.headers(), [fixtureHeader]: 'offers-read-v1', 'x-browser-fixture-client': client } });
    });
    await openOfferPage(page, origin, testInfo.project.name);
    const panel = page.getByRole('tabpanel');
    const submit = panel.getByRole('button', { name: 'Tra cứu ưu đãi', exact: true });
    const keyword = panel.getByRole('textbox', { name: 'Từ khóa (tùy chọn)' });
    const table = panel.locator('[data-offer-table-host] table');
    await keyword.fill('fixture-offer-alpha');
    await keyword.press('Enter');
    await expect(table.getByText('Sản phẩm kiểm thử Alpha')).toBeVisible();
    expect(attempts).toBe(1);

    await panel.locator('details.admin-tool-advanced summary').click();
    const shopId = panel.getByRole('textbox', { name: 'Shop ID (tùy chọn)' });
    await shopId.fill('invalid-shop-id');
    const responsePromise = page.waitForResponse(response => isOffer(response.request()));
    await shopId.press('Enter');
    const response = await responsePromise;
    const result = await response.json();
    const validationKeys = (result.components ?? []).flatMap(component =>
        Object.keys(JSON.parse(component.snapshot).memo.errors ?? {}));
    await testInfo.attach('actual-validation-response', {
        body: JSON.stringify({ httpStatus: response.status(), validationKeys }),
        contentType: 'application/json',
    });

    await expect(panel.getByRole('alert').filter({ hasText: 'Shop ID chỉ gồm chữ số.' })).toBeVisible();
    expect(validationKeys).toContain('offerShopId');
    await expect(table).toBeHidden();
    await expect(panel.getByRole('link', { name: 'Mở ↗' })).toHaveCount(0);
    await expect(submit).toBeEnabled();
    await expect(shopId).toBeEditable();
    expect(attempts).toBe(2);
    expect(pageErrors).toEqual([]);
});
