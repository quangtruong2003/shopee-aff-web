import { devices, expect, test } from '@playwright/test';
import { createV2AuthState, ORIGIN, trackErrors } from './admin-v2-helpers.mjs';

const origin = new URL(ORIGIN);
const cases = [
    {
        tab: 'market', method: 'runMarketSearch', field: 'Từ khóa sản phẩm', submit: 'Phân tích thị trường',
        heading: /^Tổng quan thị trường/, kpi: 'Tổng sản phẩm / Shop', fixedKpis: 5,
        first: 'fixture-alpha', next: 'fixture-bravo', empty: 'fixture-empty', error: 'fixture-error',
        product: 'Thị trường ', emptyText: 'Không tìm thấy sản phẩm phù hợp', errorText: 'Không tải được dữ liệu thị trường',
        headers: ['Sản phẩm', 'Giá', 'Hoa hồng %', 'Bán 7N / 30N', 'Tăng trưởng', 'Doanh thu 30N', 'Liên kết'],
    },
    {
        tab: 'live', method: 'runLiveCartSuggest', field: 'Từ khóa lọc (tùy chọn)', submit: 'Lấy danh sách giỏ Live',
        heading: /^Kết quả giỏ Shopee Live/, kpi: 'Sản phẩm gợi ý', fixedKpis: 3,
        first: 'fixture-alpha', next: 'fixture-bravo', empty: 'fixture-empty', error: 'fixture-error',
        product: 'Giỏ Live ', emptyText: 'Không có sản phẩm giỏ Live phù hợp', errorText: 'Không tải được gợi ý giỏ Shopee Live',
        headers: ['Sản phẩm', 'Giá', 'Hoa hồng %', 'Ước tính HH', 'Bán 7N / 30N', 'Điểm', 'Link'],
    },
    {
        tab: 'batch', method: 'runBatchLookup', field: 'Mã sản phẩm hoặc URL Shopee', submit: 'Tra cứu hàng loạt',
        heading: /^Kết quả tra cứu/, kpi: 'Từ bộ nhớ đệm', fixedKpis: 6,
        first: '81001', next: '81002', empty: '81003', error: '81004',
        product: 'Lô thử ', emptyText: 'Không có sản phẩm nào được trả về', errorText: 'Tra cứu hàng loạt không thành công',
        headers: ['Trạng thái', 'Sản phẩm', 'Giá', 'Hoa hồng tổng (Shop + Sàn)', 'Link Affiliate'],
    },
];

let auth;
test.beforeAll(async ({ browser }) => { auth = await createV2AuthState(browser); });
test.afterAll(() => auth?.cleanup());

function gate() {
    let release, observe;
    const held = new Promise(resolve => { release = resolve; });
    const observed = new Promise(resolve => { observe = resolve; });
    return { held, release, observed, observe };
}

async function hydrateNotifications(page) {
    await page.waitForFunction(() => window.Livewire?.all().some(component =>
        component.snapshot.memo.name === 'Filament\\Livewire\\DatabaseNotifications' && component.snapshot.memo.lazyLoaded !== false));
}

async function box(locator) {
    return locator.evaluate(element => {
        const rect = element.getBoundingClientRect();
        return [rect.x + window.scrollX, rect.y + window.scrollY, rect.width, rect.height];
    });
}

function expectSameBoxes(before, after, label) {
    expect(after.length, label).toBe(before.length);
    after.forEach((rect, i) => rect.forEach((n, j) => expect(
        Math.abs(n - before[i][j]),
        `${label}: box ${i}, ${['x', 'y', 'width', 'height'][j]}, ${before[i][j]} → ${n}`,
    ).toBeLessThanOrEqual(1)));
}

for (const config of cases) {
    test(`${config.tab}: a held query masks only real result slots; empty, error and abort settle truthfully`, async ({ browser }, info) => {
        const mobile = info.project.name === 'mobile';
        const tablet = info.project.name === 'tablet';
        const useIphone = mobile && browser.browserType().name() === 'webkit';
        const context = await browser.newContext({
            storageState: auth.statePath,
            viewport: mobile ? { width: 390, height: 844 } : tablet ? { width: 820, height: 1024 } : { width: 1440, height: 900 },
            userAgent: useIphone ? devices['iPhone 13'].userAgent : undefined,
            deviceScaleFactor: 1,
            isMobile: mobile,
            hasTouch: mobile || tablet,
            locale: 'vi-VN',
            reducedMotion: 'reduce',
            colorScheme: mobile ? 'dark' : 'light',
        });
        context.setDefaultTimeout(15_000);
        context.setDefaultNavigationTimeout(45_000);
        const page = await context.newPage();
        const errors = trackErrors(page);
        const counts = new Map();
        let held = null;
        let captureNext = false;
        let replayCachedNext = false;
        let cachedResponse = null;
        let cachedDeliveries = 0;
        const holdNext = (method = config.method, abort = false) => {
            if (held) throw new Error('Previous request gate not released');
            const current = { ...gate(), method, abort };
            held = current;
            return current;
        };
        await page.route('**/*', async route => {
            const request = route.request();
            const url = new URL(request.url());
            if (! ['localhost', '127.0.0.1'].includes(url.hostname) || url.port !== origin.port) {
                return route.abort('blockedbyclient');
            }
            const headers = { ...request.headers(), 'x-browser-addlivetag-fixture': 'pending-slots-v1' };
            if (request.method() === 'POST' && url.pathname.includes('/livewire')) {
                let matchesMain = false;
                for (const component of request.postDataJSON()?.components ?? []) {
                    for (const call of component.calls ?? []) {
                        counts.set(call.method, (counts.get(call.method) ?? 0) + 1);
                        if (call.method === config.method) matchesMain = true;
                        if (held?.method !== call.method) continue;
                        const current = held;
                        current.observe();
                        await current.held;
                        held = null;
                        if (current.abort) return route.abort('failed');
                    }
                }
                if (matchesMain && replayCachedNext) {
                    replayCachedNext = false;
                    cachedDeliveries++;
                    if (!cachedResponse) throw new Error('No actual local response was captured for this request');
                    return route.fulfill(cachedResponse);
                }
                if (matchesMain && captureNext) {
                    captureNext = false;
                    const response = await route.fetch({ headers, maxRedirects: 0 });
                    expect(response.ok()).toBe(true);
                    // Replay an authorized response from this exact fixture and same query only.
                    cachedResponse = { status: response.status(), contentType: 'application/json', body: await response.text() };
                    return route.fulfill(cachedResponse);
                }
            }
            return route.continue({ headers });
        });

        const capture = async phase => {
            const path = info.outputPath(`addlivetag-${config.tab}-${phase}-${info.project.name}.png`);
            await page.screenshot({ path, fullPage: true });
            await info.attach(phase, { path, contentType: 'image/png' });
        };

        try {
            const tabQuery = config.tab === 'market' ? '' : '?tab=' + config.tab;
            await page.goto(new URL('/admin/addlivetag-tools' + tabQuery, origin).href);
            await hydrateNotifications(page);
            const panel = page.getByRole('tabpanel');
            const tabs = page.getByRole('tablist', { name: 'Công cụ Shopee' });
            const activeTab = tabs.getByRole('tab', { selected: true });
            const input = panel.getByRole('textbox', { name: config.field });
            const submit = panel.getByRole('button', { name: config.submit, exact: true });
            const table = panel.locator('table.alt-table');
            const result = panel.locator('section.fi-section').filter({ has: page.getByRole('heading', { name: config.heading }) });
            const slots = result.locator('[data-admin-pending-value] > .admin-shimmer:visible');
            const assertOneAnnouncement = async () => {
                await expect.poll(async () => (await panel.getByRole('status').allTextContents())
                    .map(value => value.trim()).filter(Boolean)).toHaveLength(1);
            };
            const dismissRecoveryToast = async () => {
                const toast = page.locator('#admin-livewire-error-toast');
                await expect(toast).toBeVisible();
                const close = toast.getByRole('button', { name: 'Đóng thông báo lỗi', exact: true });
                await expect(close).toBeVisible();
                await close.click();
                await expect(toast).toBeHidden();
                await expect(submit).toBeEnabled();
                await input.focus();
                await expect(input).toBeFocused();
            };
            const query = async value => {
                await input.fill(value);
                if (config.tab === 'batch') {
                    await submit.click();
                } else {
                    await input.evaluate(el => el.setSelectionRange(3, 7));
                    await input.press('Enter');
                }
            };
            const controls = () => Promise.all([tabs, input, submit].map(box));
            const layout = () => Promise.all([result, result.locator('.alt-kpi-strip'), table,
                ...Array.from({ length: config.headers.length }, (_, index) => table.locator('thead th').nth(index)),
                table.locator('tbody tr').first()].map(box));
            const selectedTab = await activeTab.getAttribute('id');
            const currentUrl = page.url();
            await expect(input).toBeVisible();
            await expect(result).toBeHidden();
            await input.fill(config.first);
            const initialControls = await controls();
            await capture('before');
            const first = holdNext();
            await query(config.first);
            await first.observed;
            // Deliberately wait on a real visual change. A no-mask implementation must fail too.
            await expect(panel.locator('.admin-shimmer:visible').first()).toBeVisible();
            await capture('first-held');
            await expect(panel.locator('.admin-skeleton-row:visible, .admin-loading-overlay:visible')).toHaveCount(0);
            await expect(result.getByText(config.kpi, { exact: true })).toBeVisible();
            await expect(result.locator('.alt-kpi')).toHaveCount(config.fixedKpis);
            if (config.tab === 'market') {
                await expect(result.getByRole('heading')).toContainText(config.first);
                await expect(result.getByText('Mức tập trung HHI', { exact: true })).toBeVisible();
                await expect(result.getByText('HHI thấp dễ tham gia hơn.', { exact: true })).toBeVisible();
            }
            await expect(slots.first()).toBeVisible();
            await assertOneAnnouncement();
            expect(await slots.first().evaluate(el => window.getComputedStyle(el, '::after').animationName)).toBe('none');
            await expect(table.locator('tbody tr')).toHaveCount(0);
            const firstSection = await result.elementHandle();
            const firstKpi = await box(result.locator('.alt-kpi').first());
            const measureKpis = () => result.locator('.alt-kpi').evaluateAll(cards => cards.map(card => ({
                rect: card.getBoundingClientRect().toJSON(),
                absoluteBox: (() => {
                    const rect = card.getBoundingClientRect();
                    return [rect.x + window.scrollX, rect.y + window.scrollY, rect.width, rect.height];
                })(),
                fields: Array.from(card.children, field => ({
                    tag: field.tagName,
                    rect: field.getBoundingClientRect().toJSON(),
                    font: window.getComputedStyle(field).fontSize,
                    display: window.getComputedStyle(field).display,
                })),
            })));
            const pendingKpis = await measureKpis();
            expectSameBoxes(initialControls, await controls(), 'first query form and tab layout');
            await expect(activeTab).toHaveAttribute('id', selectedTab);
            await expect(page).toHaveURL(currentUrl);
            if (config.tab !== 'batch') {
                await expect(input).toBeFocused();
                expect(await input.evaluate(el => [el.selectionStart, el.selectionEnd])).toEqual([3, 7]);
            }
            await expect(submit).toBeDisabled();
            await expect(submit.locator('.admin-btn-inline__label')).toHaveCSS('visibility', 'visible');
            await expect(submit.locator('.admin-btn-inline__label')).toHaveCSS('opacity', '1');
            await page.emulateMedia({ reducedMotion: 'no-preference' });
            await expect.poll(() => slots.first().evaluate(el => window.getComputedStyle(el, '::after').animationName)).not.toBe('none');
            // The shared 15s long-pending timer is viewport-independent; keep it on desktop to bound CI runtime.
            if (!mobile && !tablet) {
                await expect(result.getByText('Vẫn đang chờ', { exact: true })).toBeVisible({ timeout: 16_000 });
                await expect.poll(() => slots.first().evaluate(el => window.getComputedStyle(el, '::after').animationName)).toBe('none');
                expectSameBoxes([firstKpi], [await box(result.locator('.alt-kpi').first())], 'long query stays in its real KPI');
                await capture('first-held-15s');
            }
            await page.emulateMedia({ reducedMotion: 'reduce' });
            first.release();
            await expect(table.getByText(config.product + config.first, { exact: true })).toBeVisible();
            expect(await result.evaluate((el, old) => el === old, firstSection)).toBe(true);
            const readyKpis = await measureKpis();
            await info.attach('first-kpi-layout', {
                body: JSON.stringify({ pending: pendingKpis, ready: readyKpis }, null, 2),
                contentType: 'application/json',
            });
            console.log('First KPI geometry:', JSON.stringify({
                pending: pendingKpis.map(card => ({ rect: card.rect, fields: card.fields.map(field => [field.tag, field.rect.width, field.rect.height, field.font, field.display]) })),
                ready: readyKpis.map(card => ({ rect: card.rect, fields: card.fields.map(field => [field.tag, field.rect.width, field.rect.height, field.font, field.display]) })),
            }));
            expectSameBoxes([firstKpi], [await box(result.locator('.alt-kpi').first())], 'same fixed KPI on first settlement');
            expectSameBoxes(pendingKpis.map(card => card.absoluteBox), readyKpis.slice(0, config.fixedKpis).map(card => card.absoluteBox), 'all known fixed KPI cards on first settlement');
            await expect(result).not.toContainText('@else');
            await expect(slots).toHaveCount(0);
            await expect(table.locator('thead th')).toHaveText(config.headers);
            await capture('first-after');

            if (config.tab === 'batch') {
                // Simulate successful writes in this disposable document only, never touch the OS clipboard.
                await page.evaluate(() => Object.defineProperty(navigator, 'clipboard', {
                    configurable: true,
                    value: { writeText: async () => undefined },
                }));
                await result.getByRole('button', { name: 'Sao chép toàn bộ link affiliate' }).click();
                await expect(result.getByRole('status')).toHaveText('Đã sao chép toàn bộ link affiliate vào bộ nhớ tạm.');
            }
            const settledLayout = await layout();
            const beforeTable = await table.elementHandle();
            const badgePaint = badge => badge.evaluate(element => {
                const style = window.getComputedStyle(element);
                return { visibility: style.visibility, background: style.backgroundColor };
            });
            if (config.tab === 'batch') {
                const staleBadge = table.locator('tbody .alt-badge--warn');
                await expect(staleBadge).toBeVisible();
                expect((await badgePaint(staleBadge)).background).not.toBe('rgba(0, 0, 0, 0)');
            }
            await result.evaluate(el => {
                const heights = [];
                const observer = new window.ResizeObserver(entries => heights.push(entries[0].contentRect.height));
                observer.observe(el);
                el.addEventListener('addlivetag-measure-pending', event => {
                    observer.disconnect();
                    event.detail.push(...heights);
                }, { once: true });
            });
            await expect(table.getByRole('link')).toHaveCount(1);
            captureNext = true;
            const repeat = holdNext();
            await query(config.next);
            await repeat.observed;
            await expect(slots.first()).toBeVisible();
            await expect(panel.locator('.admin-skeleton-row:visible, .admin-loading-overlay:visible')).toHaveCount(0);
            await expect(table.locator('thead th')).toHaveText(config.headers);
            await expect(table.locator('tbody tr')).toHaveCount(1);
            expect(await table.evaluate((el, old) => el === old, beforeTable)).toBe(true);
            await expect.poll(() => table.locator('tbody').evaluate(el => el.inert)).toBe(true);
            await expect(table.getByRole('link')).toHaveCount(0);
            await expect(table.getByText(config.product + config.first, { exact: true })).toBeHidden();
            await assertOneAnnouncement();
            await submit.evaluate(button => button.click());
            if (config.tab === 'batch') {
                await expect(result.getByText(/Quét lại 1 mục cần làm mới/)).toBeHidden();
                await expect(result.getByRole('button', { name: /Sao chép toàn bộ link/ })).toHaveCount(0);
                const staleBadge = table.locator('tbody .alt-badge--warn');
                expect.soft((await badgePaint(staleBadge)).visibility, 'Old warning badge paint must be hidden, not just its label').toBe('hidden');
                const commission = table.locator('tbody tr').first().locator('td').nth(3);
                await expect(commission.locator('[data-admin-pending-value]')).toHaveCount(2);
                await expect(commission.locator('[data-admin-pending-value] [data-admin-pending-value]')).toHaveCount(0);
                await expect(commission.locator('[data-admin-pending-value] > .admin-shimmer:visible')).toHaveCount(2);
            }
            expectSameBoxes(settledLayout, await layout(), 'settled → held table geometry');
            const measuredMasks = await table.locator('tbody [data-admin-pending-value] > .admin-shimmer:visible').evaluateAll(masks => masks.map(mask => {
                const slot = mask.parentElement.getBoundingClientRect();
                const rect = mask.getBoundingClientRect();
                return {
                    leftOverflow: slot.left - rect.left,
                    rightOverflow: rect.right - slot.right,
                    isNumeric: !!mask.closest('td.num'),
                    endGap: slot.right - rect.right,
                };
            }));
            expect(measuredMasks.length).toBeGreaterThan(0);
            for (const mask of measuredMasks) {
                expect(mask.leftOverflow).toBeLessThanOrEqual(1);
                expect(mask.rightOverflow).toBeLessThanOrEqual(1);
                if (mask.isNumeric) expect(Math.abs(mask.endGap)).toBeLessThanOrEqual(1);
            }
            expectSameBoxes(initialControls, await controls(), 'repeat query form and tab layout');
            await capture('repeat-held');
            repeat.release();
            await expect(table.getByText(config.product + config.next, { exact: true })).toBeVisible();
            await expect(table.getByText(config.product + config.first, { exact: true })).toHaveCount(0);
            await expect(table.getByRole('link')).toHaveCount(1);
            await expect(slots).toHaveCount(0);
            const heightsThroughSettlement = await result.evaluate(el => {
                const heights = [];
                el.dispatchEvent(new CustomEvent('addlivetag-measure-pending', { detail: heights }));
                return heights;
            });
            expect(heightsThroughSettlement.length).toBeGreaterThan(0);
            expect(heightsThroughSettlement).not.toContain(0);
            await capture('repeat-after');

            // A cached response to this exact authorized fixture query must not flash masks.
            await result.evaluate(region => {
                const trace = { busyStart: null, busyEnd: null, maskSeen: false, hostCollapsed: false };
                const sample = () => {
                    const now = window.performance.now();
                    const busy = region.getAttribute('aria-busy') === 'true';
                    if (busy && trace.busyStart === null) trace.busyStart = now;
                    if (!busy && trace.busyStart !== null && trace.busyEnd === null) trace.busyEnd = now;
                    const resultRect = region.getBoundingClientRect();
                    const tableRect = region.querySelector('table.alt-table')?.getBoundingClientRect();
                    if (trace.busyStart !== null && (resultRect.width === 0 || resultRect.height === 0 ||
                        !tableRect || tableRect.width === 0 || tableRect.height === 0)) trace.hostCollapsed = true;
                    if ([...region.querySelectorAll('.admin-shimmer')].some(mask => {
                        const rect = mask.getBoundingClientRect();
                        return rect.width > 0 && rect.height > 0 && window.getComputedStyle(mask).visibility !== 'hidden';
                    })) trace.maskSeen = true;
                };
                const observer = new window.MutationObserver(sample);
                observer.observe(region, { attributes: true, childList: true, subtree: true });
                window.__addlivetagFastFixture = { trace, observer, sample };
            });
            replayCachedNext = true;
            await query(config.next);
            await expect.poll(() => cachedDeliveries).toBe(1);
            await expect(submit).toBeEnabled();
            await expect(result).not.toHaveAttribute('aria-busy', 'true');
            const fast = await page.evaluate(() => {
                const state = window.__addlivetagFastFixture;
                state.sample();
                state.observer.disconnect();
                delete window.__addlivetagFastFixture;
                return state.trace;
            });
            expect(fast.busyStart).not.toBeNull();
            expect(fast.busyEnd).not.toBeNull();
            expect(fast.busyEnd - fast.busyStart, 'Actual cached fixture response before the 150ms reveal threshold').toBeLessThan(150);
            expect(fast.maskSeen).toBe(false);
            expect(fast.hostCollapsed).toBe(false);
            await expect(table.getByText(config.product + config.next, { exact: true })).toBeVisible();
            await info.attach('fast-cached-response', { body: JSON.stringify(fast), contentType: 'application/json' });
            console.log('Fast cached query:', JSON.stringify(fast));

            if (config.tab === 'batch') {
                const retry = holdNext('retryBatchPending');
                const retryButton = result.getByRole('button', { name: /Quét lại 1 mục/ });
                await retryButton.focus();
                await retryButton.press('Enter');
                await retry.observed;
                await expect(slots.first()).toBeVisible();
                await expect(table.getByRole('link')).toHaveCount(0);
                const checkingRetry = result.getByRole('button', { name: 'Đang quét lại', exact: true });
                await expect(checkingRetry).toBeDisabled();
                await expect(checkingRetry).toBeFocused();
                await expect(result.getByText(/Quét lại 1 mục cần làm mới/)).toBeHidden();
                await assertOneAnnouncement();
                await checkingRetry.evaluate(button => button.click());
                retry.release();
                await expect(table.getByText(config.product + '81012', { exact: true })).toBeVisible();
                expect(counts.get('retryBatchPending')).toBe(1);

                // The real retry result has an actual success badge and no affiliate URL.
                const successBadge = table.locator('tbody .alt-badge--ok');
                const missingLinkCell = table.locator('tbody tr').first().locator('td').nth(4);
                await expect(successBadge).toBeVisible();
                expect((await badgePaint(successBadge)).background).not.toBe('rgba(0, 0, 0, 0)');
                await expect(missingLinkCell).toHaveText('-');
                await expect(missingLinkCell.getByRole('link')).toHaveCount(0);
                const missingLinkLayout = await layout();
                const emptyPending = holdNext();
                await query(config.empty);
                await emptyPending.observed;
                await expect(slots.first()).toBeVisible();
                expect.soft((await badgePaint(successBadge)).visibility, 'Old success badge paint must be hidden').toBe('hidden');
                const missingPaint = await missingLinkCell.evaluate(cell => {
                    const host = cell.querySelector('[data-admin-pending-value]');
                    const value = host?.firstElementChild;
                    const mask = host?.querySelector('.admin-shimmer');
                    const rect = mask?.getBoundingClientRect();
                    return {
                        hasSlot: !!host,
                        valueHidden: !!value && window.getComputedStyle(value).visibility === 'hidden',
                        maskVisible: !!rect && rect.width > 0 && rect.height > 0
                            && window.getComputedStyle(mask).visibility === 'visible',
                    };
                });
                expect.soft(missingPaint, 'Old missing-link glyph must be masked in its actual native value slot').toEqual({
                    hasSlot: true, valueHidden: true, maskVisible: true,
                });
                await expect(missingLinkCell.getByRole('link')).toHaveCount(0);
                expectSameBoxes(missingLinkLayout, await layout(), 'actual missing-link row stays in its settled layout');
                await assertOneAnnouncement();
                await capture('missing-link-held');
                emptyPending.release();
            } else {
                await query(config.empty);
            }
            await expect(result.getByText(config.emptyText, { exact: true })).toBeVisible();
            await expect(slots).toHaveCount(0);
            await expect(table).toHaveCount(0);

            await query(config.error);
            await expect(panel.getByText(config.errorText, { exact: true })).toBeVisible();
            await expect(result).toBeHidden();
            await expect(slots).toHaveCount(0);

            // A failed retry must not revive the old provider error or expose two error announcements.
            await input.fill(config.first);
            const errorRetry = panel.getByRole('button', { name: 'Thử lại', exact: true });
            const retryAbort = holdNext(config.method, true);
            await errorRetry.focus();
            await errorRetry.press('Enter');
            await retryAbort.observed;
            await expect(slots.first()).toBeVisible();
            await expect(errorRetry).toBeDisabled();
            await expect(errorRetry).toBeFocused();
            await expect(panel.getByText(config.errorText, { exact: true })).toBeHidden();
            await assertOneAnnouncement();
            await errorRetry.evaluate(button => button.click());
            retryAbort.release();
            await expect(errorRetry).toBeEnabled();
            await expect(errorRetry).toBeFocused();
            await expect(slots).toHaveCount(0);
            await expect(panel.getByText(config.errorText, { exact: true })).toHaveCount(0);
            await expect(panel.getByRole('alert')).toHaveCount(1);
            await expect(panel.getByRole('alert')).toContainText('Không tải được kết quả mới.');
            await dismissRecoveryToast();
            await query(config.first);
            await expect(table.getByText(config.product + config.first, { exact: true })).toBeVisible();

            const abort = holdNext(config.method, true);
            await query(config.next);
            await abort.observed;
            await expect(slots.first()).toBeVisible();
            abort.release();
            await expect(submit).toBeEnabled();
            await expect(slots).toHaveCount(0);
            await expect(table.getByRole('link')).toHaveCount(0);
            await expect(table.getByText(config.product + config.first, { exact: true })).toBeHidden();
            await dismissRecoveryToast();
            if (config.tab === 'market') {
                await tabs.locator('#alt-tab-live').click();
                await expect(tabs.locator('#alt-tab-live')).toHaveAttribute('aria-selected', 'true');
                await tabs.locator('#alt-tab-market').click();
                await expect(tabs.locator('#alt-tab-market')).toHaveAttribute('aria-selected', 'true');
                await expect(table.getByText(config.product + config.first, { exact: true })).toBeHidden();
                await expect(result).toBeHidden();
            }
            await query(config.next);
            await expect(table.getByText(config.product + config.next, { exact: true })).toBeVisible();
            await expect(slots).toHaveCount(0);
            expect(counts.get(config.method)).toBe(9);
            await expect(activeTab).toHaveAttribute('id', selectedTab);
            await expect(page).toHaveURL(currentUrl);
            expect(errors.filter(error => error.startsWith('pageerror:'))).toEqual([]);
        } finally {
            held?.release();
            await context.close();
        }
    });
}
