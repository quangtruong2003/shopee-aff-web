import { expect, test } from '@playwright/test';
import { randomBytes } from 'node:crypto';

const actions = ['runReport', 'runFeeds', 'runFeedData'];
const fixtureHeader = 'X-Browser-Shopee-Api-Fixture';
const fixtureName = 'report-feed-read-v1';

function deferred() {
    let release;
    const promise = new Promise(resolve => { release = resolve; });
    return { promise, release };
}

async function openApiRead(page, baseURL, projectName, tab) {
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    const fixtureClient = '2001:db8:0:0:' + randomBytes(8).toString('hex').match(/.{4}/g).join(':');
    const errors = [];
    const counts = Object.fromEntries(actions.map(action => [action, 0]));
    const held = new Map();
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (! ['localhost', '127.0.0.1'].includes(url.hostname) || url.port !== origin.port) {
            return route.abort('blockedbyclient');
        }
        if (request.method() === 'POST' && url.pathname.includes('/livewire')) {
            for (const action of actions) {
                if (! request.postDataJSON()?.components?.some(component => component.calls?.some(call => call.method === action))) continue;
                counts[action]++;
                if (held.has(action)) {
                    const pending = held.get(action);
                    held.delete(action);
                    pending.observed.release();
                    await pending.gate.promise;
                    if (pending.abort) return route.abort('failed');
                }
            }
        }
        return route.continue({ headers: { ...request.headers(), [fixtureHeader]: fixtureName, 'x-browser-fixture-client': fixtureClient } });
    });

    await page.goto(new URL('/admin/login', origin).href);
    await page.getByLabel('Email quản trị').fill('browser-admin-' + projectName + '@example.test');
    await page.getByRole('button', { name: 'Tiếp tục' }).click();
    const password = page.locator('input[autocomplete=current-password]');
    await expect(password).toBeVisible();
    await password.fill('browser-fixture-123');
    await page.getByRole('button', { name: 'Đăng nhập', exact: true }).click();
    await expect(page).toHaveURL(/\/admin\/?$/);
    const notificationsSettled = () => page.waitForFunction(() => window.Livewire?.all().some(component =>
        component.snapshot.memo.name === 'Filament\\Livewire\\DatabaseNotifications' && component.snapshot.memo.lazyLoaded !== false));
    await notificationsSettled();
    await page.goto(new URL('/admin/shopee-api-data', origin).href);
    await notificationsSettled();
    const tabs = page.getByRole('tablist', { name: 'API Shopee' });
    const selectTab = async name => {
        const control = tabs.locator('#api-tab-' + name);
        await control.click();
        await expect(control).toHaveAttribute('aria-selected', 'true');
    };
    await selectTab(tab);
    return {
        panel: page.getByRole('tabpanel'),
        tabs, errors, counts, selectTab,
        hold(action, abort = false) {
            if (! actions.includes(action) || held.has(action)) throw Error('Unexpected held action');
            const observed = deferred();
            const gate = deferred();
            held.set(action, { observed, gate, abort });
            return { observed: observed.promise, release: gate.release };
        },
    };
}

const visibleMasks = '[data-admin-pending-value] > .admin-shimmer[aria-hidden="true"]:visible';
const box = locator => locator.evaluate(el => {
    const r = el.getBoundingClientRect();
    return { x: r.x, y: r.y + window.scrollY, width: r.width, height: r.height };
});
async function expectStable(locator, original, tolerance = 1) {
    const current = await box(locator);
    for (const dim of ['x', 'y', 'width', 'height']) {
        expect(Math.abs(current[dim] - original[dim]), dim + ' must not shift while loading').toBeLessThanOrEqual(tolerance);
    }
}

async function columnGeometry(table) {
    return table.locator('thead th, tbody tr:first-child td').evaluateAll(nodes => nodes.map(el => {
        const r = el.getBoundingClientRect();
        return { x: r.x, y: r.y + window.scrollY, width: r.width, height: r.height };
    }));
}
async function expectSameColumns(table, expected, testInfo, label) {
    const actual = await columnGeometry(table);
    await testInfo.attach(label + '-actual-column-geometry', {
        body: JSON.stringify({ expected, actual }), contentType: 'application/json',
    });
    expect(actual).toHaveLength(expected.length);
    actual.forEach((cell, i) => {
        for (const dim of ['x', 'y', 'width', 'height']) {
            expect(Math.abs(cell[dim] - expected[i][dim]), label + ' column ' + i + ' ' + dim).toBeLessThanOrEqual(1);
        }
    });
}


async function expectDefaultSummaryMask(region) {
    const mask = region.locator(':scope > p ' + visibleMasks);
    await expect(mask).toHaveCount(1);
    const mode = await mask.evaluate(decoration => {
        const host = decoration.parentElement, r = decoration.getBoundingClientRect(), h = host.getBoundingClientRect();
        return {
            position: window.getComputedStyle(decoration).position,
            hostPosition: window.getComputedStyle(host).position,
            visible: r.width > 0 && r.height > 0,
            within: r.left >= h.left - 1 && r.right <= h.right + 1 && r.top >= h.top - 1 && r.bottom <= h.bottom + 1,
        };
    });
    // The shared opt-in must not alter the existing normal summary mode.
    expect(mode.position).not.toBe('absolute');
    expect(mode.hostPosition).not.toBe('relative');
    expect(mode.visible).toBe(true);
    expect(mode.within).toBe(true);
}
async function expectIntrinsicNeutralMasks(table, testInfo, label) {
    const actual = await table.locator('tbody ' + visibleMasks).evaluateAll(decorations => decorations.map(decoration => {
        const host = decoration.parentElement, mask = decoration.getBoundingClientRect(), h = host.getBoundingClientRect();
        const shape = { x: h.x, y: h.y, width: h.width, height: h.height };
        return {
            shape, mask: { x: mask.x, y: mask.y, width: mask.width, height: mask.height },
            position: window.getComputedStyle(decoration).position,
            pointerEvents: window.getComputedStyle(decoration).pointerEvents,
            realVisibility: window.getComputedStyle(host.firstElementChild).visibility,
            within: mask.left >= h.left - 1 && mask.right <= h.right + 1 && mask.top >= h.top - 1 && mask.bottom <= h.bottom + 1,
            centerError: Math.abs((mask.top + mask.bottom - h.top - h.bottom) / 2),
        };
    }));
    await testInfo.attach(label + '-nonintrinsic-decoration', { body: JSON.stringify(actual), contentType: 'application/json' });
    expect(actual).toHaveLength(3);
    for (const item of actual) {
        expect(item.position).toBe('absolute');
        expect(item.pointerEvents).toBe('none');
        expect(item.realVisibility).toBe('hidden');
        expect(item.mask.width).toBeGreaterThan(0);
        expect(item.mask.height).toBeGreaterThan(0);
        expect(item.within).toBe(true);
        expect(item.centerError).toBeLessThanOrEqual(1);
    }
}


async function dismissNativeReadError(page) {
    const toast = page.locator('#admin-livewire-error-toast');
    await expect(toast).toBeVisible();
    await expect(toast.getByText('Không thể kết nối máy chủ', { exact: true })).toBeVisible();
    const close = toast.getByRole('button', { name: 'Đóng thông báo lỗi' });
    await expect(close).toBeVisible();
    await expect(close).toBeEnabled();
    await close.click();
    await expect(toast).toBeHidden();
    await expect.poll(() => page.evaluate(() => !window.document.getElementById('admin-livewire-error-toast')?.contains(window.document.activeElement))).toBe(true);
}

async function capture(page, region, phase, testInfo) {
    await region.scrollIntoViewIfNeeded();
    await expect(region).toBeInViewport();
    const path = testInfo.outputPath(phase + '-' + testInfo.project.name + '.png');
    await page.screenshot({ path });
    await testInfo.attach(phase, { path, contentType: 'image/png' });
}
async function expectInertRows(table) {
    await expect(table.locator('tbody')).toHaveAttribute('aria-hidden', 'true');
    await expect.poll(() => table.locator('tbody').evaluate(el => el.inert)).toBe(true);
}
const reportHeaders = ['orderId', 'status', 'commission'];
const feedHeaders = ['feedId', 'name', 'itemCount'];

test('report read pending uses its actual summary and only a previously known matching table schema', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(120_000);
    const h = await openApiRead(page, baseURL, testInfo.project.name, 'reports');
    const { panel } = h;
    const submit = panel.getByRole('button', { name: 'Lấy báo cáo', exact: true });
    const from = panel.getByLabel('Từ ngày');
    const to = panel.getByLabel('Đến ngày');
    const type = panel.getByLabel('Loại báo cáo');
    const region = panel.locator('[data-api-report-results]');
    const table = region.locator('table.alt-table');
    await from.fill('2026-01-01');
    await to.fill('2026-01-05');
    const formBefore = await box(submit);
    const tabsBefore = await box(h.tabs);
    const cold = h.hold('runReport');
    await submit.click();
    try {
        await cold.observed;
        // The current implementation fails here: it swaps the entire result for a generic spinner.
        await expect(panel.getByText('Đang tải báo cáo…', { exact: false })).toBeHidden();
        await expect(region).toHaveAttribute('aria-busy', 'true');
        await expect(region.locator(visibleMasks)).toHaveCount(1);
        await expectDefaultSummaryMask(region);
        await expect(table).toBeHidden(); // No provider response = no schema/headers.
        await expect(submit).toBeDisabled();
        await expectStable(submit, formBefore);
        await expectStable(h.tabs, tabsBefore);
        expect(h.counts.runReport).toBe(1);
        await capture(page, region, 'report-cold', testInfo);
    } finally { cold.release(); }

    await expect(table.getByRole('cell', { name: 'fixture-order-alpha' })).toBeVisible();
    await expect(table.locator('thead th')).toHaveText(reportHeaders);
    await expect(region).not.toHaveAttribute('aria-busy', 'true');
    await expect(region.locator(visibleMasks)).toHaveCount(0);
    await capture(page, region, 'report-ready', testInfo);

    await from.fill('2026-01-02');
    const warmBefore = await box(table);
    const reportColumns = await columnGeometry(table);
    const sameTable = await table.elementHandle();
    const warm = h.hold('runReport', true);
    await submit.click();
    try {
        await warm.observed;
        await expect(region.locator(visibleMasks)).toHaveCount(4); // Real summary + three returned cells.
        await expect(table.locator('thead th')).toHaveText(reportHeaders);
        await expect(table.getByText('fixture-order-alpha')).toBeHidden();
        await expectInertRows(table);
        await expectStable(table, warmBefore, 2);
        await expectSameColumns(table, reportColumns, testInfo, 'report-warm');
        await expectIntrinsicNeutralMasks(table, testInfo, 'report-warm');
        expect(await table.evaluate((current, before) => current === before, sameTable)).toBe(true);
        await capture(page, region, 'report-warm', testInfo);
        expect(h.counts.runReport).toBe(2);
    } finally { warm.release(); }
    await expect(region.getByRole('alert').filter({ hasText: 'Không nhận được kết quả mới.' })).toBeVisible();
    await expect(table).toBeHidden();
    await expect(submit).toBeEnabled();
    await dismissNativeReadError(page);
    await expect(table).toBeHidden();
    await expect(from).toBeEditable();

    await h.selectTab('offers');
    await h.selectTab('reports');
    await expect(from).toHaveValue('2026-01-02');
    await expect(table).toBeHidden();
    await expect(region.getByRole('alert').filter({ hasText: 'Không nhận được kết quả mới.' })).toBeVisible();

    await submit.click();
    await expect(table.getByRole('cell', { name: 'fixture-order-beta' })).toBeVisible();
    expect(h.counts.runReport).toBe(3);

    // A different report type must not pretend that the other endpoint's keys are its schema.
    await type.selectOption('validated');
    const switching = h.hold('runReport');
    await submit.click();
    try {
        await switching.observed;
        await expect(region).toHaveAttribute('aria-busy', 'true');
        await expect(region.locator(visibleMasks)).toHaveCount(1);
        await expect(table).toBeHidden();
        await expect(region.getByText('orderId', { exact: true })).toBeHidden();
        expect(h.counts.runReport).toBe(4);
    } finally { switching.release(); }
    await expect(table.locator('thead th')).toHaveText(['validationId','settlementAmount']);
    await expect(table.getByRole('cell', { name: 'fixture-validation-beta' })).toBeVisible();
    await expect(table.getByText('fixture-order-beta')).toHaveCount(0);

    // Livewire validation is an HTTP 200 outcome and cannot re-expose stale results.
    await from.fill('2026-01-06');
    const responsePromise = page.waitForResponse(response => response.request().method() === 'POST' &&
        response.request().postDataJSON()?.components?.some(component => component.calls?.some(call => call.method === 'runReport')));
    await submit.click();
    const invalid = await responsePromise;
    const invalidResponse = await invalid.json();
    const validationKeys = (invalidResponse.components ?? []).flatMap(component => Object.keys(JSON.parse(component.snapshot).memo.errors ?? {}));
    expect(invalid.status()).toBe(200);
    expect(validationKeys).toContain('reportTo');
    await expect(panel.getByRole('alert').filter({ hasText: 'Ngày kết thúc không hợp lệ' })).toBeVisible();
    await expect(table).toBeHidden();
    await expect(submit).toBeEnabled();

    await type.selectOption('conversion');
    await from.fill('2026-01-03');
    await submit.click();
    await expect(region.getByText('Không có dữ liệu trong khoảng ngày này.')).toBeVisible();
    await expect(table).toBeHidden();
    await from.fill('2026-01-04');
    await submit.click();
    await expect(region.getByRole('alert').filter({ hasText: 'Shopee từ chối truy cập dữ liệu này.' })).toBeVisible();
    await expect(table).toBeHidden();
    await expect(submit).toBeEnabled();
    expect(h.counts).toEqual({ runReport: 7, runFeeds: 0, runFeedData: 0 });
    expect(h.errors).toEqual([]);
});

test('feed list pending masks only its actual schema and does not disturb a completed download', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(120_000);
    const h = await openApiRead(page, baseURL, testInfo.project.name, 'feeds');
    const { panel } = h;
    const submit = panel.getByRole('button', { name: 'Lấy danh sách feed', exact: true });
    const downloadSubmit = panel.getByRole('button', { name: 'Lấy link dữ liệu', exact: true });
    const feedId = panel.getByLabel('Datafeed ID');
    const region = panel.locator('[data-api-feed-results]');
    const table = region.locator('table.alt-table');

    // Existing genuine result from the independent download section.
    await feedId.fill('fixture_ALPHA');
    await downloadSubmit.click();
    const existingDownload = panel.getByRole('link', { name: 'https://example.test/data/alpha.csv' });
    await expect(existingDownload).toBeVisible();
    const downloadBefore = await box(downloadSubmit);

    const cold = h.hold('runFeeds');
    await submit.click();
    try {
        await cold.observed;
        await expect(panel.getByText('Đang tải danh sách feed…', { exact: false })).toBeHidden();
        await expect(region).toHaveAttribute('aria-busy', 'true');
        await expect(region.locator(visibleMasks)).toHaveCount(1);
        await expectDefaultSummaryMask(region);
        await expect(table).toBeHidden(); // Variable response shape cannot be fabricated.
        await expect(existingDownload).toBeVisible();
        await expect(downloadSubmit).toBeEnabled();
        await expect(feedId).toBeEditable();
        const downloadCurrent = await box(downloadSubmit);
        expect(Math.abs(downloadCurrent.x - downloadBefore.x)).toBeLessThanOrEqual(2);
        expect(Math.abs(downloadCurrent.width - downloadBefore.width)).toBeLessThanOrEqual(2);
        expect(Math.abs(downloadCurrent.height - downloadBefore.height)).toBeLessThanOrEqual(2);
        // The unknown result may legitimately change document height; the independent control itself must not change.
        expect(h.counts.runFeeds).toBe(1);
        await capture(page, region, 'feed-list-cold', testInfo);
    } finally { cold.release(); }
    await expect(table.locator('thead th')).toHaveText(feedHeaders);
    await expect(table.getByRole('cell', { name: 'fixture-feed-alpha' })).toBeVisible();
    await expect(region.locator(visibleMasks)).toHaveCount(0);
    await capture(page, region, 'feed-list-ready', testInfo);

    await panel.locator('details.admin-tool-advanced summary').click();
    const pageNumber = panel.getByLabel('Trang', { exact: true });
    await pageNumber.fill('2');
    const warmBefore = await box(table);
    const feedColumns = await columnGeometry(table);
    const sameNode = await table.elementHandle();
    const warm = h.hold('runFeeds');
    await submit.click();
    try {
        await warm.observed;
        await expect(region.locator(visibleMasks)).toHaveCount(4);
        await expect(table.locator('thead th')).toHaveText(feedHeaders);
        await expect(table.getByText('fixture-feed-alpha')).toBeHidden();
        await expectInertRows(table);
        await expectStable(table, warmBefore, 2);
        await expectSameColumns(table, feedColumns, testInfo, 'feed-list-warm');
        await expectIntrinsicNeutralMasks(table, testInfo, 'feed-list-warm');
        expect(await table.evaluate((current, before) => current === before, sameNode)).toBe(true);
        await expect(existingDownload).toBeVisible();
        await expect(downloadSubmit).toBeEnabled();
        await capture(page, region, 'feed-list-warm', testInfo);
    } finally { warm.release(); }
    await expect(table.getByRole('cell', { name: 'fixture-feed-beta' })).toBeVisible();
    await expect(table.getByText('fixture-feed-alpha')).toHaveCount(0);

    await pageNumber.fill('3');
    await submit.click();
    await expect(region.getByText('Tài khoản chưa có Product Feed nào.')).toBeVisible();
    await expect(table).toBeHidden();
    await pageNumber.fill('4');
    await submit.click();
    await expect(region.getByRole('alert').filter({ hasText: 'Shopee từ chối truy cập dữ liệu này.' })).toBeVisible();
    await expect(table).toBeHidden();
    await expect(submit).toBeEnabled();
    expect(h.counts).toEqual({ runReport: 0, runFeeds: 4, runFeedData: 1 });
    expect(h.errors).toEqual([]);
});

test('feed download pending shares its actual list shape without stale actionable links', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(100_000);
    const h = await openApiRead(page, baseURL, testInfo.project.name, 'feeds');
    const { panel } = h;
    const listSubmit = panel.getByRole('button', { name: 'Lấy danh sách feed', exact: true });
    const submit = panel.getByRole('button', { name: 'Lấy link dữ liệu', exact: true });
    const feedId = panel.getByLabel('Datafeed ID');
    const region = panel.locator('[data-api-feed-download-results]');
    const list = region.locator('ul');
    await listSubmit.click();
    const existingFeed = panel.getByRole('cell', { name: 'fixture-feed-alpha' });
    await expect(existingFeed).toBeVisible();

    await feedId.fill('fixture_ALPHA');
    const cold = h.hold('runFeedData');
    await submit.click();
    let sameList;
    try {
        await cold.observed;
        await expect(panel.getByText('Đang lấy link dữ liệu…', { exact: false })).toBeHidden();
        await expect(region).toHaveAttribute('aria-busy', 'true');
        await expect(region.locator(visibleMasks)).toHaveCount(2);
        await expect(list.locator('li')).toHaveCount(1);
        await expect(list.getByRole('link')).toHaveCount(0);
        await expect.poll(() => list.evaluate(el => el.inert)).toBe(true);
        await expect(existingFeed).toBeVisible();
        await expect(listSubmit).toBeEnabled();
        expect(h.counts.runFeedData).toBe(1);
        sameList = await list.elementHandle();
        await capture(page, region, 'feed-download-loading', testInfo);
    } finally { cold.release(); }
    const oldLink = region.getByRole('link', { name: 'https://example.test/data/alpha.csv' });
    await expect(oldLink).toBeVisible();
    expect(await list.evaluate((current, before) => current === before, sameList)).toBe(true);
    await expect(region.locator(visibleMasks)).toHaveCount(0);
    await capture(page, region, 'feed-download-ready', testInfo);

    await feedId.fill('fixture_BETA');
    const linkBefore = await box(list.locator('li').first());
    const warm = h.hold('runFeedData', true);
    await submit.click();
    try {
        await warm.observed;
        await expect(region.locator(visibleMasks)).toHaveCount(2);
        const pendingLink = await box(list.locator('li').first());
        await testInfo.attach('feed-download-warm-actual-li-geometry', {
            body: JSON.stringify({ expected: linkBefore, actual: pendingLink }), contentType: 'application/json',
        });
        await expectStable(list.locator('li').first(), linkBefore);
        await expect(region.getByRole('link')).toHaveCount(0);
        await expect(region.getByText('https://example.test/data/alpha.csv', { exact: true })).toBeHidden();
        await expect(existingFeed).toBeVisible();
        await feedId.press('Enter');
        expect(h.counts.runFeedData).toBe(2);
    } finally { warm.release(); }
    await expect(region.getByRole('alert').filter({ hasText: 'Không nhận được kết quả mới.' })).toBeVisible();
    await expect(list).toBeHidden();
    await expect(submit).toBeEnabled();
    await dismissNativeReadError(page);
    await expect(list).toBeHidden();
    await expect(feedId).toBeEditable();

    await h.selectTab('offers');
    await h.selectTab('feeds');
    await expect(feedId).toHaveValue('fixture_BETA');
    await expect(list).toBeHidden();
    await expect(existingFeed).toBeVisible();
    await submit.click();
    await expect(region.getByRole('link', { name: 'https://example.test/data/beta.csv' })).toBeVisible();
    await expect(region.getByText('https://example.test/data/alpha.csv', { exact: true })).toHaveCount(0);

    await feedId.fill('fixture_EMPTY');
    await submit.click();
    await expect(region.getByText('Không có link tải cho feed này.')).toBeVisible();
    await expect(list).toBeHidden();
    await feedId.fill('fixture_ERROR');
    await submit.click();
    await expect(region.getByRole('alert').filter({ hasText: 'Shopee từ chối truy cập dữ liệu này.' })).toBeVisible();
    await expect(list).toBeHidden();
    await expect(submit).toBeEnabled();
    expect(h.counts).toEqual({ runReport: 0, runFeeds: 1, runFeedData: 5 });
    expect(h.errors).toEqual([]);
});


test('a failed feed download does not replace the independent valid feed list', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(90_000);
    const h = await openApiRead(page, baseURL, testInfo.project.name, 'feeds');
    const { panel } = h;
    const listRegion = panel.locator('[data-api-feed-results]');
    const dataRegion = panel.locator('[data-api-feed-download-results]');
    const listSubmit = panel.getByRole('button', { name: 'Lấy danh sách feed', exact: true });
    const dataSubmit = panel.getByRole('button', { name: 'Lấy link dữ liệu', exact: true });
    const feedId = panel.getByLabel('Datafeed ID');
    const currentFeed = listRegion.getByRole('cell', { name: 'fixture-feed-alpha' });
    const genuineError = 'Shopee từ chối truy cập dữ liệu này.';

    await listSubmit.click();
    await expect(currentFeed).toBeVisible();
    const before = await box(currentFeed);
    await feedId.fill('fixture_ERROR');
    const pending = h.hold('runFeedData');
    await dataSubmit.click();
    try {
        await pending.observed;
        await expect(dataRegion).toHaveAttribute('aria-busy', 'true');
        await expect(dataRegion.locator(visibleMasks)).toHaveCount(2);
        await expect(listRegion).not.toHaveAttribute('aria-busy', 'true');
        await expect(currentFeed).toBeVisible();
        await expectStable(currentFeed, before);
        await expect(listRegion.getByRole('alert')).toHaveCount(0);
        expect(h.counts).toEqual({ runReport: 0, runFeeds: 1, runFeedData: 1 });
    } finally { pending.release(); }

    await expect(dataRegion.getByRole('alert').filter({ hasText: genuineError })).toBeVisible();
    const actual = {
        listVisible: await currentFeed.isVisible(),
        listAlerts: await listRegion.getByRole('alert').filter({ hasText: genuineError }).count(),
        downloadAlerts: await dataRegion.getByRole('alert').filter({ hasText: genuineError }).count(),
    };
    await testInfo.attach('download-error-isolation-actual', { body: JSON.stringify(actual), contentType: 'application/json' });
    await expect(currentFeed).toBeVisible();
    await expect(listRegion.getByRole('alert')).toHaveCount(0);
    await expect(dataRegion.getByRole('alert').filter({ hasText: genuineError })).toHaveCount(1);
    await expect(dataSubmit).toBeEnabled();
    await expect(listSubmit).toBeEnabled();
    expect(h.counts).toEqual({ runReport: 0, runFeeds: 1, runFeedData: 1 });
    expect(h.errors).toEqual([]);
});

test('a failed feed list does not replace the independent valid download link', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(90_000);
    const h = await openApiRead(page, baseURL, testInfo.project.name, 'feeds');
    const { panel } = h;
    const listRegion = panel.locator('[data-api-feed-results]');
    const dataRegion = panel.locator('[data-api-feed-download-results]');
    const listSubmit = panel.getByRole('button', { name: 'Lấy danh sách feed', exact: true });
    const dataSubmit = panel.getByRole('button', { name: 'Lấy link dữ liệu', exact: true });
    const feedId = panel.getByLabel('Datafeed ID');
    const download = dataRegion.getByRole('link', { name: 'https://example.test/data/alpha.csv' });
    const genuineError = 'Shopee từ chối truy cập dữ liệu này.';

    await feedId.fill('fixture_ALPHA');
    await dataSubmit.click();
    await expect(download).toBeVisible();
    await expect(download).toHaveAttribute('href', 'https://example.test/data/alpha.csv');
    await panel.locator('details.admin-tool-advanced summary').click();
    await panel.getByLabel('Trang', { exact: true }).fill('4');
    const before = await box(download);
    const pending = h.hold('runFeeds');
    await listSubmit.click();
    try {
        await pending.observed;
        await expect(listRegion).toHaveAttribute('aria-busy', 'true');
        await expect(listRegion.locator(visibleMasks)).toHaveCount(1);
        await expect(dataRegion).not.toHaveAttribute('aria-busy', 'true');
        await expect(download).toBeVisible();
        await expect(download).toHaveAttribute('href', 'https://example.test/data/alpha.csv');
        const current = await box(download);
        // Upstream unknown list result may change natural document height; not the independent link size.
        for (const dim of ['x','width','height']) expect(Math.abs(current[dim] - before[dim])).toBeLessThanOrEqual(1);
        await expect(dataRegion.getByRole('alert')).toHaveCount(0);
    } finally { pending.release(); }

    await expect(listRegion.getByRole('alert').filter({ hasText: genuineError })).toBeVisible();
    const actual = {
        downloadVisible: await download.isVisible(),
        listAlerts: await listRegion.getByRole('alert').filter({ hasText: genuineError }).count(),
        downloadAlerts: await dataRegion.getByRole('alert').filter({ hasText: genuineError }).count(),
    };
    await testInfo.attach('list-error-isolation-actual', { body: JSON.stringify(actual), contentType: 'application/json' });
    await expect(download).toBeVisible();
    await expect(download).toHaveAttribute('href', 'https://example.test/data/alpha.csv');
    await expect(dataRegion.getByRole('alert')).toHaveCount(0);
    await expect(listRegion.getByRole('alert').filter({ hasText: genuineError })).toHaveCount(1);
    await expect(dataSubmit).toBeEnabled();
    await expect(listSubmit).toBeEnabled();
    expect(h.counts).toEqual({ runReport: 0, runFeeds: 1, runFeedData: 1 });
    expect(h.errors).toEqual([]);
});
