import { test, expect } from '@playwright/test';
import { writeFileSync } from 'node:fs';
import { createV2AuthState, openAdminContext, gotoAdmin, ORIGIN } from './admin-v2-helpers.mjs';

let auth;

async function saveScreenshot(info, name, locator) {
    const path = info.outputPath(name + '.png');
    await locator.screenshot({ path });
    await info.attach(name, { path, contentType: 'image/png' });
}

async function saveMetrics(info, name, sample) {
    const path = info.outputPath(name + '.json');
    writeFileSync(path, JSON.stringify(sample, null, 2));
    await info.attach(name, { path, contentType: 'application/json' });
}

test.beforeAll(async ({ browser }, info) => {
    if (info.project.name === 'desktop') auth = await createV2AuthState(browser);
});
test.afterAll(() => auth?.cleanup());

test('R7 Worker: commission intro remains readable and stacks CTA only in narrow cards', async ({ browser }, info) => {
    test.skip(info.project.name !== 'desktop', 'Owns its viewport matrix');
    const { page, context } = await openAdminContext(browser, { authState: auth.statePath, colorScheme: 'dark' });
    try {
        for (const width of [390, 320, 1440]) {
            await page.setViewportSize({ width, height: 844 });
            await gotoAdmin(page, '/admin/shopee-browser-worker');
            const heading = page.getByRole('heading', { name: 'Kiểm tra hoa hồng sản phẩm', exact: true });
            await expect(heading).toBeVisible();
            const row = heading.locator('xpath=../..');
            const cta = row.getByRole('link', { name: 'Mở công cụ kiểm tra hoa hồng' });
            await expect(cta).toBeVisible();
            await expect(cta).toHaveAttribute('href', /\/admin\/shopee-commission-check$/);
            const geometry = await row.evaluate(el => {
                const box = node => {
                    const r = node.getBoundingClientRect();
                    return { x: r.x, y: r.y, width: r.width, height: r.height, right: r.right, bottom: r.bottom };
                };
                const lineCount = node => {
                    const range = document.createRange();
                    range.selectNodeContents(node);
                    return new Set([...range.getClientRects()].filter(rect => rect.width > 0).map(rect => Math.round(rect.top))).size;
                };
                const title = el.querySelector('h2'), description = el.querySelector('p'), link = el.querySelector('a');
                return {
                    card: box(el), copy: box(title.parentElement), title: box(title), description: box(description),
                    cta: box(link), titleLines: lineCount(title), descriptionLines: lineCount(description),
                };
            });
            await saveMetrics(info, 'worker-commission-intro-' + width, geometry);
            await saveScreenshot(info, 'worker-commission-intro-' + width, page);
            expect(geometry.cta.x).toBeGreaterThanOrEqual(geometry.card.x - 1);
            expect(geometry.cta.right).toBeLessThanOrEqual(geometry.card.right + 1);
            if (width <= 390) {
                expect(geometry.copy.width, 'Text column must use the card width, not the remaining sliver').toBeGreaterThanOrEqual(geometry.card.width * 0.95);
                expect(geometry.cta.y).toBeGreaterThanOrEqual(geometry.copy.bottom + 8);
                expect(geometry.titleLines).toBeLessThanOrEqual(2);
                expect(geometry.descriptionLines).toBeLessThanOrEqual(width === 320 ? 6 : 5);
            } else {
                expect(geometry.cta.x).toBeGreaterThanOrEqual(geometry.copy.right + 8);
                expect(geometry.cta.y).toBeLessThan(geometry.copy.bottom);
                expect(geometry.titleLines).toBe(1);
            }
            const hit = await cta.evaluate(el => {
                const box = el.getBoundingClientRect();
                const target = document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2);
                return target === el || el.contains(target);
            });
            expect(hit, 'CTA must be the actual pointer target').toBe(true);
        }
    } finally { await context.close(); }
});

test('R7 Worker: Cookie card and disclosed endpoints fit their container; denied clipboard returns focus to Copy', async ({ browser }, info) => {
    test.skip(info.project.name !== 'desktop', 'Owns its mobile viewport matrix');
    const { page, context } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        // Deny clipboard access and simulate the browser's fallback result without touching the host clipboard.
        await context.addInitScript(() => {
            Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async () => { throw new Error('Clipboard denied'); } } });
            document.execCommand = (command) => command === 'copy';
        });
        for (const width of [390, 320]) {
            await page.setViewportSize({ width, height: 844 });
            await gotoAdmin(page, '/admin/shopee-browser-worker');
            const card = page.locator('.admin-worker-card').filter({ has: page.getByRole('heading', { name: 'Phiên Cookie Shopee Affiliate' }) });
            await expect(card).toHaveCount(1);
            const endpoints = page.locator('[data-worker-endpoint-details]');
            await endpoints.locator('summary').click();
            const row = endpoints.locator('.admin-worker-code-row').first();
            const copy = row.getByRole('button');
            await copy.focus();
            await copy.press('Enter');
            await expect(page.locator('.admin-worker-page [role="status"]').first()).toContainText('Đã sao chép');
            await expect(copy).toBeFocused();
            for (const section of [card, endpoints]) {
                const clipped = await section.evaluate((group) => {
                    const rect = (el) => { const r = el.getBoundingClientRect(); return [r.left, r.right]; };
                    const [left, right] = rect(group.parentElement);
                    const failures = [];
                    for (const el of [group, ...group.querySelectorAll('button, summary, input, textarea, [data-admin-scroll]')]) {
                        if (!el.getClientRects().length) continue;
                        const [a, b] = rect(el);
                        if (a < Math.max(0, left) - 1 || b > Math.min(innerWidth, right) + 1) failures.push([el.tagName, Math.round(a), Math.round(b)]);
                    }
                    return failures;
                });
                expect(clipped, `Control(s) clipped at ${width}px`).toEqual([]);
            }
            await saveScreenshot(info, `worker-endpoints-${width}`, endpoints);
            await saveScreenshot(info, `worker-cookie-${width}`, card);
            await saveMetrics(info, `worker-bounds-${width}`, { viewport: width, cookie: await card.boundingBox(), endpoints: await endpoints.boundingBox(), focusRestored: await copy.evaluate(el => el === document.activeElement) });
        }
    } finally { await context.close(); }
});

test('R8: invalid password remains on guest login with legible feedback; example dialog closes back to its trigger', async ({ browser }, info) => {
    test.skip(info.project.name !== 'desktop', 'Owns its theme/viewport matrix');
    for (const colorScheme of ['light', 'dark']) {
        const guest = await browser.newContext({ viewport: { width: 320, height: 568 }, colorScheme });
        try {
            const page = await guest.newPage();
            await page.goto(ORIGIN + '/admin/login');
            await expect(page.getByRole('heading', { name: 'Đăng nhập', exact: true })).toBeVisible();
            await expect(page).toHaveTitle(/Đăng nhập/);
            await page.getByLabel('Email quản trị').fill('browser-admin-desktop@example.test');
            await page.getByRole('button', { name: 'Tiếp tục' }).click();
            await page.locator('input[autocomplete="current-password"]').fill('incorrect-fixture-only');
            await page.getByRole('button', { name: 'Đăng nhập', exact: true }).click();
            const error = page.getByText('Email hoặc mật khẩu chưa đúng.', { exact: true });
            await expect(error).toBeVisible();
            await expect(page).toHaveURL(/\/admin\/login$/);
            const metrics = await error.evaluate(el => {
                const ctx = document.createElement('canvas').getContext('2d');
                const rgba = raw => { ctx.clearRect(0, 0, 1, 1); ctx.fillStyle = raw; ctx.fillRect(0, 0, 1, 1); return [...ctx.getImageData(0, 0, 1, 1).data]; };
                const blend = (fg, bg) => fg.slice(0, 3).map((c, n) => (fg[3] * c + (255 - fg[3]) * bg[n]) / 255);
                let background = [255, 255, 255];
                const layers = [];
                for (let node = el; node; node = node.parentElement) layers.unshift(rgba(window.getComputedStyle(node).backgroundColor));
                for (const layer of layers) background = blend(layer, background);
                const foreground = blend(rgba(window.getComputedStyle(el).color), background);
                const luminance = rgb => rgb.map(v => v / 255).map(v => v <= .04045 ? v / 12.92 : ((v + .055) / 1.055) ** 2.4).reduce((sum, v, n) => sum + v * [.2126, .7152, .0722][n], 0);
                const [dark, light] = [luminance(foreground), luminance(background)].sort((a, b) => a - b);
                return { ratio: (light + .05) / (dark + .05), foreground, background, overflow: document.documentElement.scrollWidth - innerWidth };
            });
            expect(metrics.ratio, colorScheme + ' login error ' + JSON.stringify(metrics)).toBeGreaterThanOrEqual(4.5);
            expect(metrics.overflow).toBeLessThanOrEqual(1);
            await saveMetrics(info, 'login-error-' + colorScheme, metrics);
            await saveScreenshot(info, 'login-error-' + colorScheme, page);
        } finally { await guest.close(); }
    }
    const { page, context } = await openAdminContext(browser, { authState: auth.statePath, viewport: { width: 320, height: 568 } });
    try {
        await gotoAdmin(page, '/admin/admin-settings');
        const opener = page.locator('[data-admin-action="open-example-dialog"]').first();
        await opener.focus();
        await opener.press('Enter');
        const dialog = page.locator('#admin-example-dialog[open]');
        await expect(dialog).toBeVisible();
        const box = await dialog.boundingBox();
        const viewport = await dialog.evaluate(el => ({
            width: window.innerWidth, height: window.innerHeight,
            visualWidth: window.visualViewport?.width, visualHeight: window.visualViewport?.height,
            rootWidth: document.documentElement.clientWidth, rootBoundsWidth: document.documentElement.getBoundingClientRect().width,
            gutter: window.getComputedStyle(document.documentElement).scrollbarGutter,
            cssWidth: window.getComputedStyle(el).width,
        }));
        await saveMetrics(info, 'example-dialog-320', { ...box, viewport });
        await saveScreenshot(info, 'example-dialog-320', page);
        expect(box.x).toBeGreaterThanOrEqual(12);
        expect(box.y).toBeGreaterThanOrEqual(12);
        expect(Math.abs(box.x + box.width / 2 - 160)).toBeLessThanOrEqual(2);
        expect(Math.abs(box.y + box.height / 2 - 284)).toBeLessThanOrEqual(2);
        await page.keyboard.press('Escape');
        await expect(dialog).toHaveCount(0);
        await expect(opener).toBeFocused();
    } finally { await context.close(); }
});

test('R4 system settings: desktop fields sit beside the section menu; mobile uses its section picker', async ({ browser }, info) => {
    test.skip(info.project.name !== 'desktop', 'Owns its viewport matrix');
    const { page, context } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        for (const width of [1920, 1024, 390]) {
            await page.setViewportSize({ width, height: width === 390 ? 844 : 1080 });
            for (const section of ['general', 'telegram']) {
                await gotoAdmin(page, '/admin/manage-settings/' + section);
                const pane = page.locator('.fi-page-main > .fi-page-content');
                const sidebar = page.locator('.fi-page-main > .fi-page-sub-navigation-sidebar-ctn');
                await expect(pane.locator('form.shopee-admin-settings__form')).toBeVisible();
                if (width === 390) {
                    await expect(sidebar).toBeHidden();
                    const picker = page.locator('.fi-page-sub-navigation-dropdown:visible');
                    await expect(picker).toBeVisible();
                    await expect(picker.getByRole('button').first()).toBeVisible();
                } else {
                    await expect(sidebar).toBeVisible();
                    const navigation = await sidebar.boundingBox(), content = await pane.boundingBox();
                    const m = { navigation, content, width };
                    await saveMetrics(info, `settings-${section}-${width}`, m);
                    expect(content.x, JSON.stringify(m)).toBeGreaterThanOrEqual(navigation.x + navigation.width + 1);
                    expect(Math.abs(content.y - navigation.y), JSON.stringify(m)).toBeLessThanOrEqual(4);
                }
                await saveScreenshot(info, `settings-layout-${section}-${width}`, page);
            }
        }
    } finally { await context.close(); }
});

test('R6 withdrawals: visible header remains the actual pointer target for sorting at 1280 and 1440', async ({ browser }, info) => {
    test.skip(info.project.name !== 'desktop', 'Owns its desktop viewport matrix');
    const { context, page } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        for (const width of [1280, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            await gotoAdmin(page, '/admin/withdrawals?tab=pending');
            const header = page.getByRole('button', { name: /Số tiền rút/ }).first();
            const amounts = page.locator('.fi-ta-row .fi-ta-cell-amount-vnd');
            await expect(amounts).toHaveCount(3);
            const before = await amounts.allInnerTexts();
            const hit = await header.evaluate((button) => {
                const bounds = button.getBoundingClientRect();
                const x = bounds.x + bounds.width / 2;
                const y = bounds.y + bounds.height / 2;
                const top = document.elementFromPoint(x, y);
                return { x, y, clear: top === button || button.contains(top), name: top?.tagName };
            });
            expect(hit.clear, JSON.stringify(hit)).toBe(true);
            await page.mouse.click(hit.x, hit.y);
            await expect.poll(() => amounts.allInnerTexts()).not.toEqual(before);
            await saveScreenshot(info, `withdrawals-sorted-${width}`, page);
            await saveMetrics(info, `withdrawals-hit-${width}`, { width, ...hit, before, after: await amounts.allInnerTexts() });
        }
    } finally { await context.close(); }
});

test('R7 reports: keyboard End reaches the last data column without moving the page sideways', async ({ browser }, info) => {
    test.skip(info.project.name !== 'desktop', 'Owns its mobile viewport');
    const { page, context } = await openAdminContext(browser, { authState: auth.statePath, viewport: { width: 320, height: 844 } });
    try {
        for (const path of ['/admin/analytics', '/admin/executive-profit']) {
            await gotoAdmin(page, path);
            const details = page.locator('details.shopee-admin-analytics__details').first();
            await details.locator('summary').click();
            const scroller = details.getByRole('region');
            await expect(scroller).toBeVisible();
            await scroller.focus();
            await scroller.press('End');
            const geometry = await scroller.evaluate((region) => {
                const end = region.querySelector('thead th:last-child').getBoundingClientRect();
                const frame = region.getBoundingClientRect();
                return { lastRight: end.right, right: frame.right, left: frame.left, lastLeft: end.left,
                    distance: region.scrollWidth - region.clientWidth, scrollLeft: region.scrollLeft, windowX: window.scrollX };
            });
            expect(geometry.windowX, path).toBe(0);
            expect(geometry.lastRight, path).toBeLessThanOrEqual(geometry.right + 2);
            expect(geometry.lastLeft, path).toBeGreaterThanOrEqual(geometry.left - 2);
            if (geometry.distance > 2) {
                expect(geometry.scrollLeft, path).toBeGreaterThan(0);
                await scroller.press('Home');
                await expect.poll(() => scroller.evaluate(el => el.scrollLeft)).toBe(0);
                await expect(details.locator('.shopee-admin-scroll-cue')).toBeVisible();
            }
            await saveMetrics(info, `keyboard-${path.split('/').at(-1)}`, geometry);
        }
    } finally { await context.close(); }
});