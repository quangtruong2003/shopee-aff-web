import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

const profiles = [
    { viewport: { width: 1440, height: 900 }, fontSize: 15, mobile: false, target: 0 },
    { viewport: { width: 390, height: 844 }, fontSize: 15, mobile: true, target: 44 },
    { viewport: { width: 320, height: 844 }, fontSize: 20, mobile: true, target: 55 },
];
const pagerRoutes = ['/admin/cashback-orders', '/admin/wallet-transactions', '/admin/users'];
const menuActions = ['Từ chối & Hoàn tiền', 'Đóng băng hoa hồng / tài khoản', 'Xem chi tiết'];
const allowedCalls = ['__lazyLoad', '$commit', 'setTableRecordsPerPage', 'setPage', 'resetPage', 'nextPage', 'previousPage', 'gotoPage'];

async function profileContext(browser, state, profile) {
    const { context, page } = await openAdminContext(browser, {
        authState: state, viewport: profile.viewport, isMobile: profile.mobile,
        hasTouch: profile.mobile, colorScheme: profile.mobile ? 'dark' : 'light', reducedMotion: 'reduce',
    });
    const blocked = [];
    await context.route('**/*', route => {
        const request = route.request();
        if (new URL(request.url()).origin !== ORIGIN) return route.abort();
        if (request.method() === 'POST' && request.url().includes('/livewire')) {
            const components = request.postDataJSON().components || [];
            if (components.some(component =>
                Object.keys(component.updates || {}).some(key => !/^(tableRecordsPerPage|paginators(?:\.|$))/.test(key)) ||
                (component.calls || []).some(call => !allowedCalls.includes(call.method)))) {
                blocked.push(request.url());
                return route.abort();
            }
        } else if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method())) {
            blocked.push(request.url());
            return route.abort();
        }
        return route.continue();
    });
    await gotoAdmin(page);
    await page.evaluate(({ fontSize, mobile }) => {
        const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
        const saved = JSON.parse(window.localStorage.getItem(key) || '{}');
        window.localStorage.setItem(key, JSON.stringify({
            ...saved, version: 1,
            prefs: { ...saved.prefs, fontSize, density: 'standard', mode: mobile ? 'dark' : 'light' },
        }));
    }, profile);
    return { context, page, blocked };
}

test('withdrawal action group exposes full native labels and scaled touch targets without changing actions', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact desktop and mobile viewports are covered explicitly.');
    test.setTimeout(150_000);
    const existing = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existing ? { statePath: existing, cleanup() {} } : await createV2AuthState(browser);
    try {
        for (const profile of profiles) {
            const { context, page, blocked } = await profileContext(browser, auth.statePath, profile);
            try {
                await gotoAdmin(page, '/admin/withdrawals');
                const row = page.locator('main tr.fi-ta-row').filter({ hasText: 'WD-FIX-003' }).first();
                await expect(row).toBeVisible();
                const original = await row.innerText();
                const trigger = row.getByRole('button', { name: 'Thao tác', exact: true });
                await trigger.scrollIntoViewIfNeeded();
                const panel = trigger.locator('xpath=../..').locator('.fi-dropdown-panel').first();
                if (profile.mobile) await trigger.tap();
                else await trigger.click();
                await expect(panel).toBeVisible();
                const items = panel.locator('.fi-dropdown-list-item').filter({ visible: true });
                await expect(items).toHaveText(menuActions);
                const geometry = await panel.evaluate(menu => {
                    const rect = menu.getBoundingClientRect();
                    const rows = [...menu.querySelectorAll('.fi-dropdown-list-item')].filter(el => el.checkVisibility());
                    return {
                        inViewport: rect.left >= -1 && rect.top >= -1 && rect.right <= window.innerWidth + 1 && rect.bottom <= window.innerHeight + 1,
                        overflow: window.document.documentElement.scrollWidth - window.innerWidth,
                        items: rows.map(item => {
                            const label = item.querySelector('.fi-dropdown-list-item-label');
                            const box = label.getBoundingClientRect();
                            const target = item.getBoundingClientRect();
                            const range = window.document.createRange();
                            range.selectNodeContents(label);
                            const ink = [...range.getClientRects()].filter(r => r.width > 0);
                            const hits = [target.left + 5, target.left + target.width / 2, target.right - 5].every(x =>
                                [target.top + 5, target.top + target.height / 2, target.bottom - 5].every(y =>
                                    item.contains(window.document.elementFromPoint(x, y))));
                            return {
                                label: label.innerText.trim(), width: label.clientWidth, scroll: label.scrollWidth,
                                overflow: window.getComputedStyle(label).textOverflow, height: target.height, hits,
                                inside: ink.length > 0 && ink.every(r => r.left >= box.left - 1 && r.right <= box.right + 1 &&
                                    r.top >= box.top - 1 && r.bottom <= box.bottom + 1),
                            };
                        }),
                    };
                });
                expect(geometry.inViewport).toBe(true);
                expect(geometry.overflow).toBeLessThanOrEqual(1);
                for (const item of geometry.items) {
                    expect(item.inside, item.label + ' at ' + profile.viewport.width).toBe(true);
                    expect(item.scroll).toBeLessThanOrEqual(item.width + 1);
                    expect(item.hits).toBe(true);
                    expect(item.height).toBeGreaterThanOrEqual(profile.target - .5);
                }
                await page.screenshot({ path: testInfo.outputPath('withdrawal-menu-' + profile.viewport.width + '.png') });
                await page.keyboard.press('Escape');
                await expect(panel).toBeHidden();
                await expect(trigger).toBeFocused();
                await trigger.press('Enter');
                await expect(panel).toBeVisible();
                await expect(items.first()).toBeFocused();
                await page.keyboard.press('Escape');
                await expect(panel).toBeHidden();
                await expect(trigger).toBeFocused();
                if (profile.mobile) await trigger.tap();
                else await trigger.click();
                await expect(panel).toBeVisible();
                const search = page.locator('main input[type=search]').filter({ visible: true }).first();
                await search.scrollIntoViewIfNeeded();
                if (profile.mobile) await search.tap();
                else await search.click();
                await expect(panel).toBeHidden();
                await expect(search).toBeFocused();
                expect(await row.innerText()).toBe(original);
                await expect(page).toHaveURL(ORIGIN + '/admin/withdrawals');
                expect(blocked).toEqual([]);
            } finally {
                await context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});

async function measurePager(nav) {
    return nav.evaluate(rail => {
        const visible = el => el && el.checkVisibility() && el.getBoundingClientRect().width > 0;
        const size = el => { const r = el?.getBoundingClientRect(); return r && [r.x, r.y + window.scrollY, r.width, r.height]; };
        const next = [...rail.querySelectorAll('.fi-pagination-next-btn')].find(visible);
        const prev = [...rail.querySelectorAll('.fi-pagination-previous-btn')].find(visible);
        const group = rail.querySelector('.fi-pagination-records-per-page-select-ctn');
        const select = group.querySelector('.fi-pagination-records-per-page-select:not(.fi-compact) select');
        const wrapper = select.closest('.fi-input-wrp');
        const prefix = wrapper.querySelector('.fi-input-wrp-prefix');
        const ns = size(rail), bs = size(next || prev), gs = size(group), ss = size(select);
        const style = window.getComputedStyle(select);
        const canvas = window.document.createElement('canvas').getContext('2d');
        canvas.font = style.fontWeight + ' ' + style.fontSize + ' ' + style.fontFamily;
        const options = [...select.options].map(option => [option.value, option.textContent.trim()]);
        const optionWidth = Math.max(...options.map(option => canvas.measureText(option[1]).width));
        const ink = window.document.createRange();
        ink.selectNodeContents(prefix);
        const prefixBox = prefix.getBoundingClientRect();
        const prefixFits = [...ink.getClientRects()].every(r => r.left >= prefixBox.left - 1 && r.right <= prefixBox.right + 1);
        const hit = el => {
            if (!el) return true;
            const r = el.getBoundingClientRect();
            return [r.left + 6, r.left + r.width / 2, r.right - 6].every(x =>
                [r.top + 6, r.top + r.height / 2, r.bottom - 6].every(y => el.contains(window.document.elementFromPoint(x, y))));
        };
        const groupStyle = window.getComputedStyle(group);
        const required = bs && bs[2] + gs[2] + parseFloat(window.getComputedStyle(rail).columnGap) +
            parseFloat(groupStyle.marginInlineStart) + parseFloat(groupStyle.marginInlineEnd);
        return {
            rail: ns, next: size(next), prev: size(prev), group: gs, select: ss,
            rootFont: window.getComputedStyle(window.document.documentElement).fontSize,
            overflow: window.document.documentElement.scrollWidth - window.innerWidth,
            rowAligned: !bs || Math.abs(bs[1] - gs[1]) <= .5, required,
            prefix: prefix.textContent.trim(), prefixFits, prefixWidth: prefix.clientWidth, prefixScroll: prefix.scrollWidth,
            selected: select.value, options, optionWidth,
            selectInner: ss[2] - parseFloat(style.paddingInlineStart) - parseFloat(style.paddingInlineEnd),
            visibleSelects: [...rail.querySelectorAll('select')].filter(visible).length,
            hits: [hit(next), hit(prev), hit(select)].every(Boolean),
        };
    });
}

test('three compact lists keep the full native page-size and next controls on one row where intrinsic width fits', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact viewports are covered explicitly.');
    test.setTimeout(240_000);
    const existing = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existing ? { statePath: existing, cleanup() {} } : await createV2AuthState(browser);
    try {
        for (const profile of profiles) {
            const { context, page, blocked } = await profileContext(browser, auth.statePath, profile);
            try {
                for (const route of pagerRoutes) {
                    await gotoAdmin(page, route);
                    const rows = page.locator('main tr.fi-ta-row');
                    await expect(rows.first()).toBeVisible();
                    const original = await rows.first().innerText();
                    const originalCount = await rows.count();
                    const nav = page.locator('main .fi-pagination').first();
                    await nav.scrollIntoViewIfNeeded();
                    const select = nav.locator('.fi-pagination-records-per-page-select:not(.fi-compact) select').filter({ visible: true }).first();
                    const before = await measurePager(nav);
                    expect(before.rootFont).toBe(profile.fontSize + 'px');
                    expect(before.overflow).toBeLessThanOrEqual(1);
                    expect(before.prefix).toBe('Mỗi trang');
                    expect(before.prefixFits).toBe(true);
                    expect(before.prefixScroll).toBeLessThanOrEqual(before.prefixWidth + 1);
                    expect(before.visibleSelects).toBe(1);
                    expect(before.options).toEqual([['5', '5'], ['10', '10'], ['25', '25'], ['50', '50']]);
                    expect(before.selected).toBe('10');
                    expect(before.selectInner).toBeGreaterThan(before.optionWidth);
                    expect(before.hits).toBe(true);
                    if (profile.mobile) {
                        expect(before.next).toBeTruthy();
                        expect(before.required).toBeLessThanOrEqual(before.rail[2] + .5);
                        expect(before.rowAligned).toBe(true);
                        expect(before.next[3]).toBeGreaterThanOrEqual(profile.target - .5);
                        expect(before.select[3]).toBeGreaterThanOrEqual(profile.target - .5);
                    }
                    if (profile.fontSize === 20) expect(before.select[2]).toBeCloseTo(65, 0);
                    await select.focus();
                    const focused = await measurePager(nav);
                    for (const [i, value] of before.select.entries()) expect(focused.select[i]).toBeCloseTo(value, 0);
                    expect(focused.rowAligned).toBe(before.rowAligned);
                    await page.screenshot({ path: testInfo.outputPath(route.split('/').at(-1) + '-' + profile.viewport.width + '-pager.png') });
                    await select.selectOption('5');
                    await expect(rows).toHaveCount(5);
                    if (profile.fontSize === 20) {
                        await nav.locator('.fi-pagination-next-btn').filter({ visible: true }).first().tap();
                        await expect.poll(() => rows.first().innerText()).not.toBe(original);
                        await nav.scrollIntoViewIfNeeded();
                        const middle = await measurePager(nav);
                        expect(middle.next).toBeTruthy();
                        expect(middle.prev).toBeTruthy();
                        expect(middle.overflow).toBeLessThanOrEqual(1);
                        expect(middle.select[2]).toBeCloseTo(65, 0);
                        expect(middle.select[3]).toBeGreaterThanOrEqual(54.5);
                        expect(middle.hits).toBe(true);
                        await nav.locator('.fi-pagination-previous-btn').filter({ visible: true }).first().tap();
                        await expect.poll(() => rows.first().innerText()).toBe(original);
                    }
                    await select.selectOption('10');
                    await expect(rows).toHaveCount(originalCount);
                    expect(await rows.first().innerText()).toBe(original);
                    await expect(page).toHaveURL(ORIGIN + route);
                }
                expect(blocked).toEqual([]);
            } finally {
                await context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});
