import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

for (const viewport of [{ width: 1440, height: 900 }, { width: 1024, height: 900 }]) {
    test(`native affiliate and privacy copy tokens stay readable at ${viewport.width}px`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Exact desktop widths are exercised explicitly.');
        const existing = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
        const auth = existing ? { statePath: existing, cleanup() {} } : await createV2AuthState(browser);
        const { context, page } = await openAdminContext(browser, { authState: auth.statePath, viewport });
        try {
            await context.route('**/*', route => new URL(route.request().url()).origin === ORIGIN ? route.continue() : route.abort());
            for (const [route, column] of [['converted-links', 'affiliate-link'], ['privacy-requests', 'reference']]) {
                await gotoAdmin(page, `/admin/${route}`);
                const copy = page.locator(`main .fi-ta-row .fi-ta-cell-${column} .fi-copyable[role=button]`).first();
                await expect(copy).toBeVisible();
                await copy.scrollIntoViewIfNeeded();
                await expect(copy).toHaveCSS('white-space', 'nowrap');
                const geometry = await copy.evaluate(el => {
                    const walker = document.createTreeWalker(el, window.NodeFilter.SHOW_TEXT, {
                        acceptNode: node => node.textContent.trim() ? window.NodeFilter.FILTER_ACCEPT : window.NodeFilter.FILTER_REJECT,
                    });
                    const lines = [];
                    let node;
                    while ((node = walker.nextNode())) {
                        const range = document.createRange();
                        range.selectNodeContents(node);
                        for (const rect of range.getClientRects()) if (rect.width > 1 && rect.height > 1) lines.push(rect);
                    }
                    const rect = el.getBoundingClientRect();
                    const icon = el.querySelector('svg').getBoundingClientRect();
                    return {
                        lines: new Set(lines.map(line => Math.round(line.top))).size,
                        delta: Math.abs(icon.top + icon.height / 2 - lines[0].top - lines[0].height / 2),
                        height: rect.height,
                        noOverflow: document.documentElement.scrollWidth <= window.innerWidth,
                        hit: [rect.left + 3, rect.left + rect.width / 2, rect.right - 3].every(x =>
                            [rect.top + 3, rect.top + rect.height / 2, rect.bottom - 3].every(y => el.contains(document.elementFromPoint(x, y)))),
                    };
                });
                expect(geometry.lines).toBe(1);
                expect(geometry.delta).toBeLessThanOrEqual(2);
                expect(geometry.height).toBeGreaterThanOrEqual(24);
                expect(geometry.noOverflow).toBe(true);
                expect(geometry.hit).toBe(true);
                const action = copy.locator('xpath=ancestor::tr[1]').locator('.fi-ta-actions :is(a,button)').first();
                await action.scrollIntoViewIfNeeded();
                await expect(action).toBeVisible();
                expect(await action.evaluate(el => {
                    const r = el.getBoundingClientRect();
                    return el.contains(document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2));
                })).toBe(true);
            }
        } finally {
            await context.close();
            auth.cleanup();
        }
    });
}

const toolGroups = [
    ['addlivetag-tools', 'market', true, [
        ['marketSort', 'Sắp xếp theo', ['revenue_all', 'revenue_30d', 'sales', 'sold_30d', 'comm_rate', 'growth', 'rating_star', 'price']],
        ['marketLimit', 'Số sản phẩm trả về', ['20', '50', '100']],
    ]],
    ['addlivetag-tools', 'live', true, [
        ['liveMode', 'Chế độ gợi ý', ['hot', 'rising', 'commission']],
        ['liveLimit', 'Số sản phẩm', ['30', '50', '100', '200']],
    ]],
    ['shopee-api-data', 'offers', false, [
        ['offerType', 'Nhóm ưu đãi', ['shop', 'shopee', 'product']],
    ]],
    ['shopee-api-data', 'reports', false, [
        ['reportType', 'Loại báo cáo', ['conversion', 'validated']],
    ]],
];

for (const profile of [
    { viewport: { width: 1440, height: 900 }, fontSize: 15, mode: 'light' },
    { viewport: { width: 390, height: 844 }, fontSize: 15, mode: 'dark' },
    { viewport: { width: 320, height: 844 }, fontSize: 20, mode: 'dark' },
]) {
    test(`tool select appearance retains native labels, options and hit areas at ${profile.viewport.width}px`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Exact viewports are exercised explicitly.');
        test.setTimeout(180000);
        const existing = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
        const auth = existing ? { statePath: existing, cleanup() {} } : await createV2AuthState(browser);
        const mobile = profile.viewport.width < 768;
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath, viewport: profile.viewport, colorScheme: profile.mode, isMobile: mobile, hasTouch: mobile,
        });
        const deniedCalls = [];
        try {
            await context.route('**/*', route => {
                const request = route.request();
                const url = new URL(request.url());
                if (url.origin !== ORIGIN) return route.abort();
                if (request.method() === 'POST' && url.pathname.includes('livewire')) {
                    const calls = (request.postDataJSON().components || []).flatMap(component => component.calls || []);
                    const denied = calls.filter(call => !['setTab', '$commit', '__lazyLoad'].includes(call.method));
                    if (denied.length) {
                        deniedCalls.push(...denied.map(call => call.method));
                        return route.abort();
                    }
                }
                return route.continue();
            });
            await gotoAdmin(page);
            await page.evaluate(({ fontSize, mode }) => {
                const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
                const existing = JSON.parse(localStorage.getItem(key) || '{}');
                localStorage.setItem(key, JSON.stringify({ ...existing, version: 1, prefs: { ...existing.prefs, mode, fontSize } }));
            }, profile);
            for (const [route, tab, advanced, fields] of toolGroups) {
                await gotoAdmin(page, `/admin/${route}`);
                const tabControl = page.locator(`#${route === 'addlivetag-tools' ? 'alt' : 'api'}-tab-${tab}`);
                if (await tabControl.getAttribute('aria-selected') !== 'true') await tabControl.click();
                await expect(tabControl).toHaveAttribute('aria-selected', 'true');
                if (advanced) {
                    const details = page.locator('main [role=tabpanel] details.admin-tool-advanced').first();
                    if (!await details.evaluate(el => el.open)) await details.locator('summary').click();
                    await expect(details).toHaveJSProperty('open', true);
                }
                for (const [field, label, values] of fields) {
                    const select = page.getByRole('combobox', { name: label, exact: true });
                    await expect(select).toBeVisible();
                    await select.scrollIntoViewIfNeeded();
                    const native = await select.evaluate(el => ({
                        tag: el.tagName,
                        model: el.getAttribute('wire:model'),
                        values: [...el.options].map(option => option.value),
                        associated: el.closest('label').control === el,
                        height: el.getBoundingClientRect().height,
                        arrow: el.parentElement.querySelector('svg')?.getAttribute('aria-hidden'),
                    }));
                    expect(native).toMatchObject({ tag: 'SELECT', model: field, values, associated: true, arrow: 'true' });
                    if (mobile) expect(native.height).toBeGreaterThanOrEqual(profile.fontSize === 20 ? 55 : 44);
                    await expect(select).toHaveCSS('appearance', 'none');
                    await expect(select.locator('..').locator('svg')).toHaveCSS('pointer-events', 'none');
                    expect(await select.evaluate(el => {
                        const r = el.getBoundingClientRect();
                        return document.elementFromPoint(r.right - 8, r.top + r.height / 2) === el;
                    })).toBe(true);
                    const previous = await select.inputValue();
                    const next = values.find(value => value !== previous);
                    await select.selectOption(next);
                    await expect(select).toHaveValue(next);
                    await select.selectOption(previous);
                    await expect(select).toHaveValue(previous);
                    if (!mobile) {
                        await page.emulateMedia({ forcedColors: 'active' });
                        await expect(select).toHaveCSS('appearance', 'auto');
                        await expect(select.locator('..').locator('svg')).toBeHidden();
                        await page.emulateMedia({ forcedColors: 'none' });
                    }
                    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
                }
            }
            expect(deniedCalls).toEqual([]);
        } finally {
            await context.close();
            auth.cleanup();
        }
    });
}
