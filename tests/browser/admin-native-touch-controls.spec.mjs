import { expect, test } from '@playwright/test';
import { createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

let auth;
test.beforeAll(async ({ browser }) => { auth = await createV2AuthState(browser); });
test.afterAll(() => auth?.cleanup());

async function expectDrawerFullyTappable(page) {
    const close = page.locator('.admin-drawer-close');
    const brand = page.locator('.admin-drawer-brand');
    await expect(close).toBeVisible();
    await expect.poll(() => close.evaluate(el => {
        const r = el.getBoundingClientRect();
        const header = document.querySelector('.fi-topbar-ctn').getBoundingClientRect();
        return r.top >= header.bottom && r.width >= 44 && r.height >= 44 &&
            [r.left + 1, r.left + r.width / 2, r.right - 1].every(x =>
                [r.top + 1, r.top + 5, r.top + r.height / 2, r.bottom - 1].every(y => el.contains(document.elementFromPoint(x, y))));
    })).toBe(true);
    await expect.poll(() => brand.evaluate(el => {
        const r = el.getBoundingClientRect();
        return el.contains(document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2));
    })).toBe(true);
}

async function drawerActiveVisible(page) {
    const active = page.locator('.fi-main-sidebar .fi-sidebar-item.fi-active > .fi-sidebar-item-btn').first();
    await expect.poll(() => active.evaluate(el => {
        const r = el.getBoundingClientRect();
        const nav = el.closest('.fi-sidebar-nav');
        const n = nav.getBoundingClientRect();
        const head = nav.querySelector('.admin-drawer-head').getBoundingClientRect();
        return r.top >= head.bottom - 1 && r.bottom <= n.top + nav.clientHeight + 1 &&
            el.contains(document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2));
    })).toBe(true);
}

for (const width of [320, 375, 390]) {
    test(`drawer at ${width}px keeps all close hits, active route, native focus and truthful state`, async ({ browser }) => {
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath, viewport: { width, height: width === 320 ? 720 : 844 }, isMobile: true, hasTouch: true,
        });
        try {
            await gotoAdmin(page, '/admin/privacy-requests');
            const trigger = page.locator('.admin-mobile-menu');
            const nav = page.locator('#fi-main-sidebar .fi-sidebar-nav');
            await expect(trigger).toHaveAttribute('aria-controls', 'fi-main-sidebar');
            await expect(trigger).toHaveAttribute('aria-expanded', 'false');
            await trigger.tap();
            await expect(trigger).toHaveAttribute('aria-expanded', 'true');
            await drawerActiveVisible(page);
            await expectDrawerFullyTappable(page);
            // Explicit user-scroll intent, not an await for some fixed timing-dependent y position.
            await nav.evaluate(el => { el.scrollTop = 0; });
            await expectDrawerFullyTappable(page);
            expect(await nav.evaluate(el => el.scrollTop)).toBe(0);
            await nav.evaluate(el => { el.scrollTop = el.scrollHeight - el.clientHeight; });
            await expectDrawerFullyTappable(page);
            await page.locator('.admin-drawer-close').tap({ position: { x: 5, y: 5 } });
            await expect(trigger).toHaveAttribute('aria-expanded', 'false');
            await expect(trigger).toBeFocused();
            await trigger.focus();
            await trigger.press('Enter');
            await expect(trigger).toHaveAttribute('aria-expanded', 'true');
            await drawerActiveVisible(page);
            await page.keyboard.press('Escape');
            await expect(trigger).toHaveAttribute('aria-expanded', 'false');
            await expect(trigger).toBeFocused();
            // Route navigation is a different native flow, not a dismissal.
            await trigger.tap();
            await expectDrawerFullyTappable(page);
            await page.locator('.admin-drawer-brand').tap();
            await expect(page).toHaveURL(/\/admin\/?$/, { timeout: 20_000 });
            await expect(trigger).toHaveAttribute('aria-expanded', 'false');
            await expect(page.locator('main > .fi-page')).toBeVisible();
            await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
            await trigger.tap();
            await drawerActiveVisible(page);
        } finally { await context.close(); }
    });
}

test('native mobile inputs respect selected 20px size and pagination remains fully reachable at 320px', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath, viewport: { width: 320, height: 720 }, isMobile: true, hasTouch: true,
    });
    try {
        await gotoAdmin(page);
        await page.evaluate(() => {
            const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
            const state = JSON.parse(localStorage.getItem(key) || '{}');
            localStorage.setItem(key, JSON.stringify({ ...state, version: 1, prefs: { ...state.prefs, fontSize: 20, density: 'loose' } }));
        });
        await gotoAdmin(page, '/admin/converted-links');
        await expect(page.locator('.fi-ta-row').first()).toBeVisible();
        expect(await page.evaluate(() => window.getComputedStyle(document.documentElement).fontSize)).toBe('20px');
        const search = page.locator('.fi-ta-search-field input').first();
        await expect(search).toBeVisible();
        expect(await search.evaluate(el => ({ height: el.getBoundingClientRect().height, font: window.getComputedStyle(el).fontSize }))).toMatchObject({ height: expect.any(Number), font: '20px' });
        expect((await search.boundingBox()).height).toBeGreaterThanOrEqual(55);
        await search.tap({ position: { x: 8, y: 6 } });
        await expect(search).toBeFocused();
        await search.blur();
        const select = page.locator('.fi-pagination select.fi-select-input:visible').last();
        await expect(select).toBeVisible();
        expect((await select.boundingBox()).height).toBeGreaterThanOrEqual(55);
        expect(await select.evaluate(el => window.getComputedStyle(el).fontSize)).toBe('20px');
        await select.scrollIntoViewIfNeeded();
        expect(await select.evaluate(el => {
            const r = el.getBoundingClientRect();
            return [r.top + 4, r.bottom - 4].every(y => el.contains(document.elementFromPoint(r.left + r.width / 2, y)));
        })).toBe(true);
        const rail = page.locator('.fi-pagination-items');
        await expect(rail).toBeVisible();
        expect(await rail.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
        const buttons = await rail.locator('.fi-pagination-item-btn').evaluateAll(items => items.map(el => ({ w: el.getBoundingClientRect().width, h: el.getBoundingClientRect().height })).filter(b => b.w && b.h));
        expect(buttons.length).toBeGreaterThan(0);
        expect(buttons.every(b => b.w >= 55 && b.h >= 55)).toBe(true);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    } finally { await context.close(); }
});

for (const profile of [{ width: 390, height: 844, font: 15 }, { width: 320, height: 720, font: 20 }]) {
    test(`all native mobile fields remain label: value rows at ${profile.width}px/${profile.font}px`, async ({ browser }) => {
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath, viewport: { width: profile.width, height: profile.height }, isMobile: true, hasTouch: true,
        });
        try {
            if (profile.font === 20) {
                await gotoAdmin(page);
                await page.evaluate(() => {
                    const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
                    const state = JSON.parse(localStorage.getItem(key) || '{}');
                    localStorage.setItem(key, JSON.stringify({ ...state, version: 1, prefs: { ...state.prefs, fontSize: 20, density: 'loose' } }));
                });
            }
            for (const route of ['cashback-orders', 'import-batches', 'withdrawals', 'users', 'promo-codes', 'flash-campaigns', 'missions', 'converted-links']) {
                await gotoAdmin(page, `/admin/${route}`);
                const row = page.locator('.fi-ta-row').first();
                await expect(row).toBeVisible();
                const fields = await row.evaluate(el => {
                    const visible = element => element.getBoundingClientRect().width > 0 && element.getBoundingClientRect().height > 0;
                    return [...el.querySelectorAll(':scope > .fi-ta-cell')].flatMap(cell => {
                        const label = cell.querySelector(':scope > .fi-ta-cell-label');
                        const value = cell.querySelector(':scope > .fi-ta-cell-content');
                        if (!label || !value || !visible(label)) return [];
                        const l = label.getBoundingClientRect();
                        const v = value.getBoundingClientRect();
                        const bounds = cell.getBoundingClientRect();
                        const fragments = [];
                        const copy = value.querySelector('.fi-copyable[role="button"]');
                        const firstTextTop = node => {
                            const walker = document.createTreeWalker(node, window.NodeFilter.SHOW_TEXT);
                            let text;
                            while ((text = walker.nextNode())) {
                                if (!text.textContent.trim() || !visible(text.parentElement)) continue;
                                const range = document.createRange();
                                range.selectNodeContents(text);
                                const rect = [...range.getClientRects()].find(part => part.width > 1 && part.height > 1);
                                if (rect) return rect.top;
                            }
                            return null;
                        };
                        const labelTop = firstTextTop(label);
                        const copyTop = copy ? firstTextTop(copy) : null;
                        const baseline = copyTop === null || labelTop === null ? null : Math.abs(labelTop - copyTop);
                        for (const node of [label, ...value.querySelectorAll('.fi-ta-text-item-label, .fi-ta-text-item-description, .fi-badge-label, .fi-copyable[role="button"]')]) {
                            if (!visible(node)) continue;
                            const walker = document.createTreeWalker(node, window.NodeFilter.SHOW_TEXT);
                            let textNode;
                            while ((textNode = walker.nextNode())) {
                                if (!textNode.textContent.trim()) continue;
                                const range = document.createRange();
                                range.selectNodeContents(textNode);
                                fragments.push(...range.getClientRects());
                            }
                        }
                        return [{
                            label: label.textContent.trim(), colon: window.getComputedStyle(label, '::after').content,
                            horizontal: v.left >= l.right - 1 &&
                                (copy ? baseline !== null && baseline <= 5 : Math.abs(v.top - l.top) <= 5),
                            baseline, copyHeight: copy ? copy.getBoundingClientRect().height : null,
                            textFits: fragments.every(part => part.left >= bounds.left - 2 && part.right <= bounds.right + 2),
                        }];
                    });
                });
                expect(fields.length, route).toBeGreaterThan(0);
                expect(fields.filter(field => !field.horizontal || !field.textFits || field.colon !== '":"'), route).toEqual([]);
                expect(fields.filter(field => field.copyHeight !== null).every(field => field.copyHeight >= (profile.font === 20 ? 55 : 44)), route).toBe(true);
                expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), route).toBe(true);
                if (route === 'converted-links') {
                    // Visible by default in V3, but the user's actual native
                    // column preference must survive morphs and page reloads.
                    const source = row.locator('.fi-ta-cell-source');
                    await expect(source).toBeVisible();
                    await expect(row.locator('.fi-ta-cell-affiliate-link')).toBeVisible();
                    const changeSourceColumn = async enabled => {
                        await page.getByRole('button', { name: 'Quản lý cột', exact: true }).click();
                        const label = page.locator('.fi-dropdown-panel label').filter({ hasText: /^\s*Nguồn\s*$/ }).first();
                        const checkbox = label.locator('input[type=checkbox]');
                        await expect(checkbox).toBeEnabled();
                        if (await checkbox.isChecked() !== enabled) await label.click();
                        await expect(checkbox).toHaveJSProperty('checked', enabled);
                        await page.getByRole('button', { name: 'Áp dụng cột', exact: true }).click();
                        if (enabled) await expect(source).toBeVisible({ timeout: 20000 });
                        else await expect(source).toBeHidden({ timeout: 20000 });
                    };
                    await changeSourceColumn(false);
                    await gotoAdmin(page, '/admin/converted-links');
                    await expect(source).toBeHidden({ timeout: 20000 });
                    await changeSourceColumn(true);
                    await gotoAdmin(page, '/admin/converted-links');
                    await expect(source).toBeVisible({ timeout: 20000 });
                }
            }
        } finally { await context.close(); }
    });
}

test('mobile admin worklist uses native card identity, accessible review, selection, and explicit pager', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath, viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true,
    });
    try {
        await gotoAdmin(page, '/admin/cashback-orders');
        const row = page.locator('.fi-ta-row').first();
        await expect(row).toBeVisible();
        await expect(row).toHaveClass(/admin-order-card-identity/);
        const image = row.locator('.fi-ta-cell-group-image-url > .fi-ta-cell-content');
        const identity = row.locator('.fi-ta-cell-order-id > .fi-ta-cell-label');
        expect((await image.boundingBox()).x + (await image.boundingBox()).width).toBeLessThanOrEqual((await identity.boundingBox()).x + 2);
        const view = row.getByRole('link', { name: 'Xem chi tiết' });
        await expect(view).toBeVisible();
        expect((await view.boundingBox()).height).toBeGreaterThanOrEqual(44);
        const selectAll = page.getByText('Chọn tất cả', { exact: true });
        await expect(selectAll).toBeVisible();
        const pageCheckbox = page.locator('main .fi-ta-page-checkbox').first();
        expect(await selectAll.evaluate(label => label.control?.classList.contains('fi-ta-page-checkbox'))).toBe(true);
        await expect(pageCheckbox).not.toBeChecked();
        await selectAll.tap();
        await expect(pageCheckbox).toBeChecked();
        await selectAll.tap();
        await expect(pageCheckbox).not.toBeChecked();
        const checkbox = row.locator('.fi-ta-record-checkbox');
        const hit = row.locator('label.admin-record-selection-hit');
        await expect(hit).toBeVisible();
        expect(await hit.evaluate(label => label.control?.classList.contains('fi-ta-record-checkbox'))).toBe(true);
        expect((await hit.boundingBox()).width).toBeGreaterThanOrEqual(44);
        expect((await hit.boundingBox()).height).toBeGreaterThanOrEqual(44);
        const initial = await checkbox.isChecked();
        for (const [xRatio, yRatio] of [[0, 0], [1, 0], [0, 1], [1, 1], [.5, 0], [.5, 1], [0, .5], [1, .5]]) {
            await hit.scrollIntoViewIfNeeded();
            const rect = await hit.boundingBox();
            const x = 3 + (rect.width - 6) * xRatio;
            const y = 3 + (rect.height - 6) * yRatio;
            expect(await hit.evaluate((label, point) => {
                const r = label.getBoundingClientRect();
                const target = document.elementFromPoint(r.x + point.x, r.y + point.y);
                return target === label || target === label.control;
            }, { x, y })).toBe(true);
            const previous = await checkbox.isChecked();
            await page.touchscreen.tap(rect.x + x, rect.y + y);
            if (previous) await expect(checkbox).not.toBeChecked();
            else await expect(checkbox).toBeChecked();
            await expect(page).toHaveURL(/\/admin\/cashback-orders(?:\?.*)?$/);
        }
        expect(await checkbox.isChecked()).toBe(initial);
        await checkbox.focus();
        await checkbox.press('Space');
        if (initial) await expect(checkbox).not.toBeChecked();
        else await expect(checkbox).toBeChecked();
        await checkbox.press('Space');
        if (initial) await expect(checkbox).toBeChecked();
        else await expect(checkbox).not.toBeChecked();
        // A native search morph restores exactly one associated label per real checkbox.
        await page.locator('.fi-ta-search-field input').fill('V2-CLAWBACK');
        await expect.poll(() => page.locator('.fi-ta-row').count()).toBe(1);
        await expect(row.locator('label.admin-record-selection-hit')).toHaveCount(1);
        expect(await row.locator('label.admin-record-selection-hit').evaluate(label => label.control === label.parentElement.querySelector('input.fi-ta-record-checkbox'))).toBe(true);
        await gotoAdmin(page, '/admin/import-batches');
        await expect(page.locator('main select').first()).toBeVisible();
        expect(await page.locator('main select').first().locator('option').first().textContent()).toContain('Mặc định');
        await expect(page.locator('.fi-pagination-records-per-page-select:not(.fi-compact)')).toBeVisible();
        await expect(page.locator('.fi-pagination-records-per-page-select.fi-compact')).toBeHidden();
    } finally { await context.close(); }
});

test('320px large type keeps native tab labels and all toolbar controls in a deliberate compact rail', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath, viewport: { width: 320, height: 720 }, isMobile: true, hasTouch: true,
    });
    try {
        await gotoAdmin(page);
        await page.evaluate(() => {
            const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
            const state = JSON.parse(localStorage.getItem(key) || '{}');
            localStorage.setItem(key, JSON.stringify({ ...state, version: 1, prefs: { ...state.prefs, fontSize: 20, density: 'loose' } }));
        });
        await gotoAdmin(page, '/admin/cashback-orders');
        const tabs = page.locator('main .fi-tabs-item');
        await expect(tabs).toHaveCount(4);
        const metrics = await tabs.evaluateAll(items => items.map(el => {
            const rect = el.getBoundingClientRect();
            const label = el.querySelector('.fi-tabs-item-label');
            const range = document.createRange();
            range.selectNodeContents(label);
            return { y: Math.round(rect.y), width: rect.width, height: rect.height, fullLabel: [...range.getClientRects()].every(part => part.left >= rect.left - 1 && part.right <= rect.right + 1 && part.top >= rect.top - 1 && part.bottom <= rect.bottom + 1) };
        }));
        expect(new Set(metrics.map(item => item.y)).size).toBeLessThanOrEqual(2);
        expect(metrics.every(item => item.width >= 44 && item.height >= 44 && item.fullLabel)).toBe(true);
        const tools = await page.locator('main .fi-ta-header-toolbar').evaluate(root => {
            const search = root.querySelector('.fi-ta-search-field');
            const filters = root.querySelector('.fi-ta-filters-dropdown');
            const columns = root.querySelector('.fi-ta-col-manager-dropdown');
            return [search, filters, columns].map(el => { const r = el.getBoundingClientRect(); return { center: r.y + r.height / 2, width: r.width, height: r.height }; });
        });
        expect(Math.max(...tools.map(tool => tool.center)) - Math.min(...tools.map(tool => tool.center))).toBeLessThanOrEqual(1);
        expect(tools.every(tool => tool.width >= 44 && tool.height >= 44)).toBe(true);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    } finally { await context.close(); }
});


for (const profile of [{ width: 390, height: 844, font: 15 }, { width: 320, height: 720, font: 20 }]) {
    test(`read-only native detail pairs preserve every value and responsive rail at ${profile.width}px/${profile.font}px`, async ({ browser }) => {
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath, viewport: { width: profile.width, height: profile.height }, isMobile: true, hasTouch: true,
        });
        try {
            if (profile.font === 20) {
                await gotoAdmin(page);
                await page.evaluate(() => {
                    const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
                    const state = JSON.parse(localStorage.getItem(key) || '{}');
                    localStorage.setItem(key, JSON.stringify({ ...state, version: 1, prefs: { ...state.prefs, fontSize: 20, density: 'loose' } }));
                });
            }
            for (const [route, total, fold] of [['withdrawals/3', 15, profile.font === 20 ? 4 : 11], ['vip-subscriptions/1', 17, profile.font === 20 ? 5 : 11]]) {
                await gotoAdmin(page, `/admin/${route}`);
                await expect(page.locator('main .fi-in-entry [role="term"]').first()).toBeVisible();
                const entries = await page.locator('main .fi-in-entry').evaluateAll(items => items.flatMap(entry => {
                    const label = entry.querySelector(':scope > .fi-in-entry-label-col .fi-in-entry-label:not(.fi-sr-only)');
                    const value = entry.querySelector(':scope > .fi-in-entry-content-col > .fi-in-entry-content-ctn');
                    if (!label || !value || !label.getBoundingClientRect().width || !value.getBoundingClientRect().width) return [];
                    const l = label.getBoundingClientRect();
                    const v = value.getBoundingClientRect();
                    const bounds = entry.getBoundingClientRect();
                    const fallback = !!entry.querySelector('.admin-withdrawal-risk-reasons');
                    const fits = [label, value].every(element => {
                        const walker = document.createTreeWalker(element, window.NodeFilter.SHOW_TEXT);
                        let node;
                        while ((node = walker.nextNode())) {
                            if (!node.textContent.trim() || !node.parentElement.getBoundingClientRect().width) continue;
                            const range = document.createRange();
                            range.selectNodeContents(node);
                            if ([...range.getClientRects()].some(rect => rect.width > 1 && (rect.left < bounds.left - 2 || rect.right > bounds.right + 2))) return false;
                        }
                        return true;
                    });
                    const firstTextTop = (element) => {
                        const walker = document.createTreeWalker(element, window.NodeFilter.SHOW_TEXT);
                        let node;
                        while ((node = walker.nextNode())) {
                            if (!node.textContent.trim() || !node.parentElement.getBoundingClientRect().width) continue;
                            const range = document.createRange();
                            range.selectNodeContents(node);
                            const rect = [...range.getClientRects()].find(item => item.width > 1 && item.height > 1);
                            if (rect) return rect.top;
                        }
                        return null;
                    };
                    const labelTop = firstTextTop(label);
                    const valueTop = firstTextTop(value);
                    const baseline = labelTop === null || valueTop === null ? null : Math.abs(labelTop - valueTop);
                    const copy = value.querySelector('.fi-copyable[role="button"]');
                    return [{
                        label: label.textContent.trim(), value: value.textContent.trim(), fallback, fits, baseline,
                        horizontal: v.left >= l.right - 1 && baseline !== null && baseline <= 5,
                        punctuation: window.getComputedStyle(label, '::after').content === '":"' &&
                            (label.childNodes.length !== 1 || label.firstChild.nodeType !== window.Node.TEXT_NODE || label.textContent === label.textContent.trim()),
                        copyHeight: copy ? copy.getBoundingClientRect().height : null,
                        roles: [label.getAttribute('role'), value.getAttribute('role')],
                        inFold: Math.max(l.bottom, v.bottom) <= window.innerHeight,
                    }];
                }));
                expect(entries.length, route).toBe(total);
                expect(entries.filter(entry => !entry.fits || !entry.punctuation || (!entry.horizontal && !entry.fallback)), route).toEqual([]);
                expect(entries.filter(entry => entry.copyHeight !== null).every(entry => entry.copyHeight >= (profile.font === 20 ? 55 : 44)), route).toBe(true);
                expect(entries.every(entry => entry.roles[0] === 'term' && entry.roles[1] === 'definition'), route).toBe(true);
                expect(entries.filter(entry => entry.inFold).length, route).toBeGreaterThanOrEqual(fold);
                expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), route).toBe(true);
                // Preserve the actual native risk evidence and decision actions.
                if (route.startsWith('withdrawals')) {
                    await expect(page.locator('.admin-withdrawal-risk-reasons li')).toHaveCount(2);
                    await expect(page.locator('[data-withdrawal-step="vietqr"]')).toBeVisible();
                    await expect(page.locator('[data-withdrawal-step="decision"]')).toBeVisible();
                }
            }
        } finally { await context.close(); }
    });
}


test('320px readonly summary stays full-width and native sort displays the entire selected option', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath, viewport: { width: 320, height: 720 }, isMobile: true, hasTouch: true,
    });
    try {
        await gotoAdmin(page);
        await page.evaluate(() => {
            const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
            const state = JSON.parse(localStorage.getItem(key) || '{}');
            localStorage.setItem(key, JSON.stringify({ ...state, version: 1, prefs: { ...state.prefs, fontSize: 20, density: 'loose' } }));
        });
        for (const route of ['users/3/edit', 'cashback-orders/21', 'import-batches/1']) {
            await gotoAdmin(page, `/admin/${route}`);
            const entries = page.locator('main .fi-section').first().locator('.fi-in-entry:visible');
            await expect(entries.first()).toBeVisible();
            const details = await entries.evaluateAll(items => items.map(entry => {
                const bounds = entry.getBoundingClientRect();
                const grid = entry.closest('.fi-grid-col').parentElement;
                const value = entry.querySelector('.fi-in-entry-content');
                const label = entry.querySelector('.fi-in-entry-label:not(.fi-sr-only)');
                const first = value && document.createTreeWalker(value, window.NodeFilter.SHOW_TEXT);
                let textNode;
                let lines = [];
                while (first && (textNode = first.nextNode())) {
                    if (!textNode.textContent.trim()) continue;
                    const range = document.createRange();
                    range.selectNodeContents(textNode);
                    lines.push(...[...range.getClientRects()].filter(rect => rect.width > 1).map(rect => rect.top));
                }
                lines = [...new Set(lines)];
                return {
                    label: label?.textContent.trim(), value: value?.textContent.trim(),
                    full: bounds.width >= grid.clientWidth - parseFloat(window.getComputedStyle(grid).paddingLeft) - parseFloat(window.getComputedStyle(grid).paddingRight) - 2,
                    lines: lines.length,
                };
            }));
            expect(details.length, route).toBeGreaterThan(1);
            expect(details.every(entry => entry.full), route).toBe(true);
            if (route.startsWith('users/')) expect(details.find(entry => entry.label === 'Ví Khả dụng')?.lines).toBe(1);
        }
        await gotoAdmin(page, '/admin/users');
        const sort = page.locator('.fi-ta-table-stacked-sorting select[x-model="column"]');
        await expect(sort).toBeVisible();
        await expect(sort).toHaveValue('');
        const geometry = await sort.evaluate(el => {
            const style = window.getComputedStyle(el);
            const canvas = document.createElement('canvas').getContext('2d');
            canvas.font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
            return {
                label: el.selectedOptions[0].textContent.trim(),
                needed: canvas.measureText(el.selectedOptions[0].textContent.trim()).width,
                available: el.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight),
                tapHeight: el.getBoundingClientRect().height,
            };
        });
        expect(geometry.label).toBe('Mặc định');
        expect(geometry.available).toBeGreaterThanOrEqual(geometry.needed);
        expect(geometry.tapHeight).toBeGreaterThanOrEqual(55);
        await sort.selectOption('id');
        await expect(page.locator('.fi-ta-table-stacked-sorting select[x-model="direction"]')).toBeVisible();
        const direction = page.locator('.fi-ta-table-stacked-sorting select[x-model="direction"]');
        const originalDirection = await direction.inputValue();
        expect(['asc', 'desc']).toContain(originalDirection);
        const oppositeDirection = originalDirection === 'asc' ? 'desc' : 'asc';
        await direction.selectOption(oppositeDirection);
        await expect(direction).toHaveValue(oppositeDirection);
        await sort.selectOption('');
        await expect(page.locator('.fi-ta-table-stacked-sorting select[x-model="direction"]')).toBeHidden();
    } finally { await context.close(); }
});

test('native View modal opens on its heading and keeps prose full-width and keyboard trap', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath, viewport: { width: 320, height: 640 }, isMobile: true, hasTouch: true,
    });
    try {
        await gotoAdmin(page);
        await page.evaluate(() => {
            const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
            const state = JSON.parse(localStorage.getItem(key) || '{}');
            localStorage.setItem(key, JSON.stringify({ ...state, version: 1, prefs: { ...state.prefs, fontSize: 20, density: 'loose' } }));
        });
        for (const [route, label] of [['legal-documents', 'Xem nội dung'], ['privacy-requests', 'Xem chi tiết']]) {
            await gotoAdmin(page, `/admin/${route}`);
            const action = page.locator('main .fi-ta-row').first().locator('.fi-ta-actions :is(button, a)').filter({ hasText: label }).first();
            await action.focus();
            await action.press('Enter');
            const modal = page.locator('.fi-modal-window:visible').first();
            await expect(modal).toBeVisible();
            await expect(modal).toHaveAttribute('autofocus', 'autofocus');
            await expect(modal).toBeFocused();
            expect(await modal.evaluate(el => {
                const container = el.closest('.fi-modal-window-ctn');
                const heading = el.querySelector('.fi-modal-header').getBoundingClientRect();
                return container.scrollTop <= 1 && heading.top >= 0 && heading.top < window.innerHeight;
            })).toBe(true);
            const prose = await modal.locator('.fi-in-entry:has(.fi-prose)').evaluateAll(items => items.map(entry => {
                const label = entry.querySelector('.fi-in-entry-label').getBoundingClientRect();
                const value = entry.querySelector('.fi-in-entry-content-col').getBoundingClientRect();
                return { full: value.width >= entry.getBoundingClientRect().width - 2 && value.top >= label.bottom - 1 && Math.abs(value.left - label.left) < 2 };
            }));
            expect(prose.length).toBeGreaterThan(0);
            expect(prose.every(entry => entry.full)).toBe(true);
            await page.keyboard.press('Tab');
            expect(await modal.evaluate(el => el.contains(document.activeElement))).toBe(true);
            await page.keyboard.press('Escape');
            await expect(modal).toBeHidden();
            await expect(action).toBeFocused();
        }
    } finally { await context.close(); }
});


test('desktop order codes remain complete on one line inside the native ledger rail', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath, viewport: { width: 1440, height: 900 },
    });
    try {
        await gotoAdmin(page, '/admin/cashback-orders');
        const codes = page.locator('main .fi-ta-row .fi-ta-cell-order-id .fi-copyable[role="button"]');
        await expect(codes.first()).toBeVisible();
        await page.evaluate(() => document.fonts.ready);
        const actual = await codes.evaluateAll(items => items.map(copy => {
            const cell = copy.closest('.fi-ta-cell');
            const b = cell.getBoundingClientRect();
            const walker = document.createTreeWalker(copy, window.NodeFilter.SHOW_TEXT);
            let node;
            const parts = [];
            while ((node = walker.nextNode())) {
                if (!node.textContent.trim()) continue;
                const range = document.createRange();
                range.selectNodeContents(node);
                parts.push(...[...range.getClientRects()].filter(rect => rect.width > 1));
            }
            return {
                text: copy.textContent.trim(),
                lines: [...new Set(parts.map(rect => rect.top))].length,
                fits: parts.every(rect => rect.left >= b.left - 1 && rect.right <= b.right + 1),
                height: copy.getBoundingClientRect().height,
            };
        }));
        expect(actual.length).toBeGreaterThan(0);
        expect(actual.filter(code => code.lines !== 1 || !code.fits || code.height < 24)).toEqual([]);
        const content = page.locator('.fi-ta-content-ctn').first();
        expect(await content.evaluate(el => el.scrollWidth >= el.clientWidth)).toBe(true);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    } finally { await context.close(); }
});

test('native SEO mobile tabs are equally balanced, reachable, and show all four KPIs in the first fold', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath, viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true,
    });
    try {
        await gotoAdmin(page, '/admin/seo-center');
        const metrics = page.locator('.shopee-admin-seo__metric');
        const tabs = page.locator('.shopee-admin-seo__tabs [role=tab]');
        await expect(metrics).toHaveCount(4);
        await expect(page.locator('.shopee-admin-seo__metric-value')).toHaveCount(4);
        await expect(tabs).toHaveCount(4);
        const tabDetails = await tabs.evaluateAll(items => items.map(el => {
            const r = el.getBoundingClientRect();
            return {
                y: r.y, width: r.width, height: r.height,
                fits: el.scrollWidth <= el.clientWidth + 1,
                hit: [r.left + 4, r.right - 4].every(x =>
                    [r.top + 4, r.top + r.height / 2, r.bottom - 4].every(y => el.contains(document.elementFromPoint(x, y)))),
                selected: el.getAttribute('aria-selected') === 'true',
            };
        }));
        expect([...new Set(tabDetails.map(tab => tab.y))]).toHaveLength(2);
        expect(tabDetails.every(tab => tab.height >= 44 && tab.fits && tab.hit)).toBe(true);
        expect(Math.max(...tabDetails.map(tab => tab.width)) - Math.min(...tabDetails.map(tab => tab.width))).toBeLessThanOrEqual(1);
        expect(tabDetails.filter(tab => tab.selected)).toHaveLength(1);
        const metricDetails = await metrics.evaluateAll(items => items.map(el => {
            const r = el.getBoundingClientRect();
            return { y: r.y, bottom: r.bottom, fits: el.scrollWidth <= el.clientWidth + 1 };
        }));
        expect([...new Set(metricDetails.map(metric => metric.y))]).toHaveLength(2);
        expect(metricDetails.every(metric => metric.bottom <= 700 && metric.fits)).toBe(true);
        await tabs.first().focus();
        await tabs.first().press('ArrowRight');
        await expect(tabs.nth(1)).toHaveAttribute('aria-selected', 'true');
        await expect(tabs.nth(1)).toBeFocused();
        await tabs.nth(1).press('Home');
        await expect(tabs.first()).toHaveAttribute('aria-selected', 'true');
    } finally { await context.close(); }
});


test('admin editable values use one readable typography scale without shrinking native touch targets or disabling zoom', async ({ browser }) => {
    for (const profile of [
        { width: 1440, height: 900, mobile: false, ios: false, font: 15, expected: 14 },
        { width: 390, height: 844, mobile: true, ios: false, font: 15, expected: 14 },
        { width: 390, height: 844, mobile: true, ios: true, font: 15, expected: 14 },
        { width: 390, height: 844, mobile: true, ios: true, font: 13, expected: 13 },
        { width: 320, height: 720, mobile: true, ios: true, font: 20, expected: 20 },
    ]) {
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath, viewport: { width: profile.width, height: profile.height },
            isMobile: profile.mobile, hasTouch: profile.mobile,
            // Local platform simulation verifies the intentional Safari floor.
            // Playwright Chromium does not simulate physical iOS zoom behavior.
            init: profile.ios ? () => Object.defineProperty(window.navigator, 'userAgent', {
                configurable: true,
                get: () => 'Mozilla/5.0 (iPhone; CPU iPhone OS 15_0 like Mac OS X) AppleWebKit/605.1.15 Mobile Safari/604.1',
            }) : null,
        });
        try {
            if (profile.font !== 15) {
                await gotoAdmin(page);
                await page.evaluate(font => {
                    const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
                    const state = JSON.parse(localStorage.getItem(key) || '{}');
                    localStorage.setItem(key, JSON.stringify({ ...state, version: 1, prefs: { ...state.prefs, fontSize: font, density: font === 20 ? 'loose' : 'standard' } }));
                }, profile.font);
            }
            await gotoAdmin(page, '/admin/articles/1/edit');
            await page.evaluate(() => document.fonts.ready);
            const category = page.locator('[id="form.article_category_id"]');
            await expect(category).toBeVisible();
            const inputs = page.locator('main :is(input.fi-input:not([type=hidden], [type=checkbox], [type=radio], [type=file]), button.fi-select-input-btn, .fi-select-input-value-label, textarea, select.fi-select-input):visible');
            expect(await inputs.count()).toBeGreaterThan(3);
            const metrics = await inputs.evaluateAll(items => items.map(el => ({
                tag: el.tagName, cls: el.className,
                font: parseFloat(window.getComputedStyle(el).fontSize), height: el.getBoundingClientRect().height,
                control: el.matches('input, button, textarea, select'),
            })));
            expect(metrics.filter(item => Math.abs(item.font - profile.expected) > .05), JSON.stringify(profile)).toEqual([]);
            if (profile.mobile) expect(metrics.filter(item => item.control && item.height < (profile.font === 20 ? 55 : 44)), JSON.stringify(profile)).toEqual([]);
            const title = page.locator('main input.fi-input:visible').first();
            await expect(title).toBeVisible();
            const beforeFocus = await title.boundingBox();
            if (profile.mobile) await title.tap();
            else await title.focus();
            await expect(title).toBeFocused();
            expect(await title.evaluate(el => parseFloat(window.getComputedStyle(el).fontSize))).toBe(profile.ios ? Math.max(16, profile.expected) : profile.expected);
            const duringFocus = await title.boundingBox();
            expect(Math.abs(duringFocus.height - beforeFocus.height)).toBeLessThanOrEqual(.1);
            await title.blur();
            expect(await title.evaluate(el => parseFloat(window.getComputedStyle(el).fontSize))).toBe(profile.expected);
            await category.click();
            const options = page.locator('.fi-select-input-option[role="option"]:visible');
            await expect(options.first()).toBeVisible();
            expect(await options.first().evaluate(el => parseFloat(window.getComputedStyle(el).fontSize))).toBe(profile.expected);
            await page.keyboard.press('Escape');
            const viewport = await page.locator('meta[name=viewport]').getAttribute('content');
            expect(viewport ?? '').not.toMatch(/user-scalable\s*=\s*no|maximum-scale\s*=\s*1(?:\.0)?(?:[,\s]|$)/i);
            expect(await page.evaluate(() => document.documentElement.hasAttribute('data-admin-ios-input'))).toBe(profile.ios);
        } finally { await context.close(); }
    }
});


test('decision-first native marketing and member cards retain visible fields, actions and adaptive identity', async ({ browser }) => {
    const expected = {
        users: ['name', 'id', 'available-balance', 'withdrawal-locked', 'pending-balance', 'email'],
        'promo-codes': ['code', 'is-active', 'reward-value', 'used-count', 'budget-spent-vnd', 'ends-at'],
        'flash-campaigns': ['title', 'is-active', 'boost-percent', 'max-bonus-per-order-vnd', 'claimed-count', 'budget-spent-vnd', 'starts-at', 'ends-at'],
        missions: ['title', 'is-active', 'reward-value', 'target-count', 'mission-type', 'period', 'claims-count'],
    };
    for (const profile of [{ width: 390, height: 844, font: 15 }, { width: 320, height: 720, font: 20 }]) {
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath, viewport: { width: profile.width, height: profile.height },
            isMobile: true, hasTouch: true,
        });
        try {
            if (profile.font === 20) {
                await gotoAdmin(page);
                await page.evaluate(() => {
                    const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
                    const state = JSON.parse(localStorage.getItem(key) || '{}');
                    localStorage.setItem(key, JSON.stringify({ ...state, version: 1, prefs: { ...state.prefs, fontSize: 20, density: 'loose' } }));
                });
            }
            for (const [route, keys] of Object.entries(expected)) {
                await gotoAdmin(page, '/admin/' + route);
                const row = page.locator('tr.fi-ta-row').first();
                await expect(row).toBeVisible();
                const visibleKeys = await row.evaluate(el => [...el.querySelectorAll(':scope > .fi-ta-cell:has(> .fi-ta-cell-label)')]
                    .filter(cell => window.getComputedStyle(cell).display !== 'none')
                    .map(cell => [...cell.classList].find(name => name.startsWith('fi-ta-cell-'))?.slice(11)));
                expect(visibleKeys, route).toEqual(keys);
                const actions = row.locator('.fi-ta-actions :is(a,button):visible');
                expect(await actions.count(), route).toBeGreaterThan(0);
                expect(await actions.evaluateAll(items => items.every(el => el.getBoundingClientRect().height >= 44)), route).toBe(true);
                expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), route).toBe(true);
                if (route === 'users') {
                    const name = row.locator('.fi-ta-cell-name');
                    const id = row.locator('.fi-ta-cell-id');
                    const copy = id.locator('.fi-copyable[role="button"]');
                    await expect(copy).toBeVisible();
                    if (profile.font === 15) {
                        await expect(row).toHaveClass(/admin-user-card-identity/);
                        const n = await name.boundingBox(), i = await id.boundingBox();
                        expect(n.x + n.width).toBeLessThanOrEqual(i.x + 1);
                        expect(Math.min(n.y + n.height, i.y + i.height) - Math.max(n.y, i.y)).toBeGreaterThan(0);
                    } else {
                        await expect(row).not.toHaveClass(/admin-user-card-identity/);
                        expect((await id.boundingBox()).y).toBeGreaterThanOrEqual((await name.boundingBox()).y + (await name.boundingBox()).height - 1);
                    }
                    await copy.scrollIntoViewIfNeeded();
                    expect(await copy.evaluate(el => {
                        const r = el.getBoundingClientRect();
                        return r.height >= 44 && [r.left + 1, r.left + r.width / 2, r.right - 1].every(x =>
                            [r.top + 1, r.top + r.height / 2, r.bottom - 1].every(y => el.contains(document.elementFromPoint(x, y))));
                    })).toBe(true);
                } else if (profile.font === 15) {
                    const shortDescription = row.locator(
                        route === 'flash-campaigns' ? '.fi-ta-cell-claimed-count .fi-ta-text-has-descriptions' : '.fi-ta-cell-reward-value .fi-ta-text-has-descriptions',
                    ).first();
                    await expect(shortDescription).toBeVisible();
                    const layout = await shortDescription.evaluate(el => {
                        const main = el.querySelector('.fi-ta-text-item').getBoundingClientRect();
                        const detail = el.querySelector('.fi-ta-text-description').getBoundingClientRect();
                        return { sameLine: Math.min(main.bottom, detail.bottom) > Math.max(main.top, detail.top), gap: detail.left - main.right };
                    });
                    expect(layout, route).toMatchObject({ sameLine: true });
                    expect(layout.gap, route).toBeGreaterThanOrEqual(0);
                }
            }
        } finally { await context.close(); }
    }
});

test('native Shopee telemetry summary and pagination select keep real mobile hit areas and intrinsic width', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath, viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true,
        init: () => Object.defineProperty(window.navigator, 'userAgent', {
            configurable: true,
            get: () => 'Mozilla/5.0 (iPhone; CPU iPhone OS 15_0 like Mac OS X) AppleWebKit/605.1.15 Mobile Safari/604.1',
        }),
    });
    try {
        await gotoAdmin(page, '/admin/manage-settings/shopee');
        const summary = page.locator('.shopee-admin-settings__telemetry > summary');
        await expect(summary).toBeVisible();
        const icon = summary.locator('.shopee-admin-settings__telemetry-chevron');
        await expect(icon).toBeVisible();
        expect(await summary.evaluate(el => {
            const r = el.getBoundingClientRect();
            return r.height >= 44 && [r.left + 1, r.left + r.width / 2, r.right - 1].every(x =>
                [r.top + 1, r.top + r.height / 2, r.bottom - 1].every(y => el.contains(document.elementFromPoint(x, y))));
        })).toBe(true);
        await summary.tap();
        await expect(summary.locator('..')).toHaveJSProperty('open', true);
        await summary.tap();
        await expect(summary.locator('..')).toHaveJSProperty('open', false);
        await gotoAdmin(page, '/admin/users');
        const select = page.locator('.fi-pagination select.fi-select-input:visible').first();
        await select.scrollIntoViewIfNeeded();
        const before = await select.boundingBox();
        await select.focus();
        await expect(select).toBeFocused();
        const during = await select.boundingBox();
        expect(before.height).toBeGreaterThanOrEqual(44);
        expect(Math.abs(during.height - before.height)).toBeLessThanOrEqual(.1);
        expect(Math.abs(during.width - before.width)).toBeLessThanOrEqual(.1);
        await select.blur();
    } finally { await context.close(); }
});


test('cashback native toolbar exposes applied filters, selection count and real clear hit areas', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath, viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true,
    });
    try {
        await gotoAdmin(page, '/admin/cashback-orders');
        const row = page.locator('tr.fi-ta-row').first();
        await expect(row).toBeVisible();
        const tab = page.locator('.fi-tabs-item[data-tab-key="ready"]');
        await expect(tab).toContainText('Chờ xác nhận');
        await expect(tab).toHaveAttribute('aria-label', /^Chờ xác nhận hoa hồng/);
        const pageCheckbox = page.locator('main .fi-ta-page-checkbox').first();
        const selectPage = page.locator('.admin-table-select-all-label').first();
        await expect(pageCheckbox).not.toBeChecked();
        const pageBounds = await selectPage.boundingBox();
        expect(pageBounds.width).toBeGreaterThan(300);
        expect(pageBounds.height).toBeGreaterThanOrEqual(44);
        await page.touchscreen.tap(pageBounds.x + pageBounds.width - 5, pageBounds.y + pageBounds.height / 2);
        await expect(pageCheckbox).toBeChecked();
        const selection = page.locator('.fi-ta-selection-indicator:visible');
        await expect(selection).toBeVisible();
        await expect(selection).toContainText(/Đã chọn/);
        const clear = selection.getByRole('button', { name: 'Bỏ chọn tất cả', exact: true });
        await expect(clear).toBeVisible();
        expect((await clear.boundingBox()).height).toBeGreaterThanOrEqual(44);
        expect(await clear.evaluate(el => {
            const r = el.getBoundingClientRect();
            return [r.left + 1, r.left + r.width / 2, r.right - 1].every(x =>
                [r.top + 1, r.top + r.height / 2, r.bottom - 1].every(y => el.contains(document.elementFromPoint(x, y))));
        })).toBe(true);
        await clear.tap();
        await expect(selection).toBeHidden();
        await expect(pageCheckbox).not.toBeChecked();

        const filter = page.locator('.fi-ta-filters-dropdown .fi-dropdown-trigger button').first();
        const columns = page.locator('.fi-ta-col-manager-dropdown .fi-dropdown-trigger button').first();
        const search = page.locator('.fi-ta-header-toolbar input[type=search]').first();
        const widthBefore = await search.boundingBox();
        await filter.focus();
        await page.keyboard.press('Enter');
        const panel = page.locator('.fi-dropdown-panel:visible').last();
        await expect(panel).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(panel).toBeHidden();
        await expect(filter).toBeFocused();
        await filter.tap();
        await expect(panel).toBeVisible();
        const payout = panel.locator('[id="tableFiltersForm.payout_status.value"]');
        await payout.selectOption('pending');
        await expect(filter).toHaveAttribute('data-filter-count', '1');
        await expect(filter).toHaveAccessibleName('Lọc (1)');
        // Native panel remains open until the user closes it.
        if (await panel.isVisible()) await filter.tap();
        await expect(panel).toBeHidden();
        const indicators = page.locator('.fi-ta-filter-indicators');
        await expect(indicators).toContainText('Dự kiến');
        const clearFilter = indicators.getByRole('button', { name: 'Xóa bộ lọc', exact: true });
        await expect(clearFilter).toBeVisible();
        expect((await clearFilter.boundingBox()).height).toBeGreaterThanOrEqual(44);
        const widthAfter = await search.boundingBox();
        expect(Math.abs(widthAfter.width - widthBefore.width)).toBeLessThanOrEqual(.1);
        expect(Math.abs((await filter.boundingBox()).width - (await columns.boundingBox()).width)).toBeLessThanOrEqual(.1);
        await clearFilter.tap();
        await expect(indicators).toHaveCount(0);
        await expect(filter).toHaveAttribute('data-filter-count', '0');
        await expect(filter).toHaveAccessibleName('Lọc');
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    } finally { await context.close(); }
});

test('native pagination has distinguishable real keyboard focus without layout change', async ({ browser }, testInfo) => {
    for (const profile of [{ width: 320, height: 720, mobile: true, font: 20, route: '/admin/seo-metadata' }, { width: 1440, height: 900, mobile: false, font: 15, route: '/admin/users' }]) {
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath, viewport: { width: profile.width, height: profile.height },
            isMobile: profile.mobile, hasTouch: profile.mobile,
        });
        try {
            if (profile.font === 20) {
                await gotoAdmin(page);
                await page.evaluate(() => {
                    const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
                    const state = JSON.parse(localStorage.getItem(key) || '{}');
                    localStorage.setItem(key, JSON.stringify({ ...state, version: 1, prefs: { ...state.prefs, fontSize: 20, density: 'loose' } }));
                });
            }
            await gotoAdmin(page, profile.route);
            const select = page.locator('.fi-pagination select.fi-select-input:visible').first();
            await expect(select).toBeVisible();
            await page.evaluate(() => document.fonts.ready);
            await select.scrollIntoViewIfNeeded();
            const wrapper = select.locator('xpath=ancestor::*[contains(concat(" ", normalize-space(@class), " "), " fi-input-wrp ")][1]');
            const style = () => wrapper.evaluate(el => {
                const computed = window.getComputedStyle(el);
                const rect = el.getBoundingClientRect();
                return { color: computed.outlineColor, width: computed.outlineWidth, box: [rect.x, rect.y, rect.width, rect.height] };
            });
            await select.blur();
            const resting = await style();
            await select.focus();
            await page.keyboard.press('Tab');
            await page.keyboard.press('Shift+Tab');
            await expect(select).toBeFocused();
            expect(await select.evaluate(el => el.matches(':focus-visible'))).toBe(true);
            const focused = await style();
            expect(focused.width).toBe('2px');
            expect(focused.color).not.toBe(resting.color);
            expect(focused.box.every((value, index) => Math.abs(value - resting.box[index]) <= .5)).toBe(true);
            await wrapper.screenshot({ path: testInfo.outputPath(`pager-${profile.width}-keyboard-focus.png`) });
            if (!profile.mobile) {
                await select.selectOption('5');
                await expect(page.locator('tr.fi-ta-row')).toHaveCount(5, { timeout: 20000 });
                await select.selectOption('10');
                await expect(page.locator('tr.fi-ta-row')).toHaveCount(10, { timeout: 20000 });
            }
        } finally { await context.close(); }
    }
});


test('native stacked sorting and associated page selection are distinct at both mobile widths', async ({ browser }) => {
    for (const profile of [{ width: 390, height: 844, font: 15 }, { width: 320, height: 720, font: 20 }]) {
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath, viewport: { width: profile.width, height: profile.height }, isMobile: true, hasTouch: true,
        });
        try {
            if (profile.font === 20) {
                await gotoAdmin(page);
                await page.evaluate(() => {
                    const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
                    const state = JSON.parse(localStorage.getItem(key) || '{}');
                    localStorage.setItem(key, JSON.stringify({ ...state, version: 1, prefs: { ...state.prefs, fontSize: 20, density: 'loose' } }));
                });
            }
            await gotoAdmin(page, '/admin/affiliate-accounts');
            const sort = page.locator('.fi-ta-table-stacked-sorting select:visible').first();
            const label = page.locator('.admin-table-select-all-label').first();
            const checkbox = page.locator('main .fi-ta-page-checkbox').first();
            await expect(sort).toBeVisible();
            await expect(label).toBeVisible();
            const sortBox = await sort.boundingBox(), labelBox = await label.boundingBox();
            expect(sortBox.y + sortBox.height).toBeLessThanOrEqual(labelBox.y + 1);
            expect(labelBox.height).toBeGreaterThanOrEqual(profile.font === 20 ? 55 : 44);
            expect(await sort.evaluate(el => {
                const r = el.getBoundingClientRect();
                return [r.left + 1, r.left + r.width / 2, r.right - 1].every(x =>
                    [r.top + 1, r.top + r.height / 2, r.bottom - 1].every(y => el.contains(document.elementFromPoint(x, y))));
            })).toBe(true);
            await expect(checkbox).not.toBeChecked();
            await page.touchscreen.tap(sortBox.x + sortBox.width / 2, sortBox.y + sortBox.height / 2);
            await expect(checkbox).not.toBeChecked();
            await page.keyboard.press('Escape');
            const next = await sort.locator('option').evaluateAll(items => items.find(option => !option.disabled && option.value && option.value !== option.parentElement.value)?.value);
            expect(next).toBeTruthy();
            // The Alpine select value changes before the Livewire sort request.
            // Hold that real request to exercise the native busy protection, then
            // require the committed table's newly rendered checkbox before tapping.
            const previousKey = await checkbox.getAttribute('wire:key');
            const isLivewireUrl = url => url.pathname.startsWith('/livewire');
            const isSortUpdate = request => {
                if (request.method() !== 'POST' || !isLivewireUrl(new URL(request.url()))) return false;
                try {
                    return request.postDataJSON()?.components?.some(component =>
                        typeof component.updates?.tableSort === 'string' &&
                        component.updates.tableSort.startsWith(`${next}:`)) === true;
                } catch { return false; }
            };
            let releaseSort;
            const heldSort = new Promise(resolve => { releaseSort = resolve; });
            const holdSortRoute = async route => {
                if (isSortUpdate(route.request())) await heldSort;
                await route.continue();
            };
            await page.route(isLivewireUrl, holdSortRoute);
            const sortRequest = page.waitForRequest(isSortUpdate, { timeout: 20000 });
            const sortResponse = page.waitForResponse(response => isSortUpdate(response.request()), { timeout: 20000 });
            // If an assertion fails before either await, closing the isolated page
            // must not leave an unhandled rejected network listener.
            sortRequest.catch(() => {});
            sortResponse.catch(() => {});
            try {
                await sort.selectOption(next);
                await expect(sort).toHaveValue(next);
                await sortRequest;
                await expect(checkbox).toBeDisabled({ timeout: 20000 });
                await expect(checkbox).toHaveAttribute('wire:key', previousKey);
                await expect.poll(() => label.evaluate(el =>
                    el.control === document.querySelector('main .fi-ta-page-checkbox') &&
                    el.control?.isConnected && el.control.disabled)).toBe(true);
                await label.scrollIntoViewIfNeeded();
                const disabledRect = await label.boundingBox();
                await page.touchscreen.tap(disabledRect.x + 8, disabledRect.y + disabledRect.height / 2);
                await expect(checkbox).not.toBeChecked();
            } finally { releaseSort(); }
            const response = await sortResponse;
            expect(response.ok()).toBe(true);
            await response.finished();
            await page.unroute(isLivewireUrl, holdSortRoute);
            await expect.poll(() => checkbox.getAttribute('wire:key'), { timeout: 20000 }).not.toBe(previousKey);
            await expect(sort).toHaveValue(next);
            await expect(checkbox).not.toBeChecked();

            const settledSelectionLabel = async () => {
                await expect(checkbox).toBeEnabled({ timeout: 20000 });
                await label.scrollIntoViewIfNeeded();
                await expect.poll(() => label.evaluate((el, minimumHeight) => {
                    const input = el.control;
                    if (!input || input !== document.querySelector('main .fi-ta-page-checkbox') ||
                        !input.isConnected || input.disabled) return false;
                    const r = el.getBoundingClientRect();
                    return r.height >= minimumHeight &&
                        [r.left + 1, r.left + r.width / 2, r.right - 1].every(x =>
                            [r.top + 1, r.top + r.height / 2, r.bottom - 1].every(y => {
                                const hit = document.elementFromPoint(x, y);
                                return el.contains(hit) || hit === input;
                            }));
                }, profile.font === 20 ? 55 : 44)).toBe(true);
                return label.boundingBox();
            };
            const rect = await settledSelectionLabel();
            const sortedGroup = await page.locator('.fi-ta-table-stacked-sorting:visible').first().boundingBox();
            expect(sortedGroup.y + sortedGroup.height).toBeLessThanOrEqual(rect.y + 1);
            await page.touchscreen.tap(rect.x + 8, rect.y + rect.height / 2);
            await expect(checkbox).toBeChecked();
            const selection = page.locator('.fi-ta-selection-indicator:visible').first();
            await expect(selection).toBeVisible();
            // The selected-record controls can move the native selection row.
            // Recheck the current association, full hit area, and bounding box.
            const updated = await settledSelectionLabel();
            await page.touchscreen.tap(updated.x + 8, updated.y + updated.height / 2);
            await expect(checkbox).not.toBeChecked();
            await expect(selection).toBeHidden();
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        } finally { await context.close(); }
    }
});

test('fresh desktop active sidebar and new committed routes reveal the native item once', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath, viewport: { width: 1440, height: 900 },
    });
    try {
        const nav = page.locator('.fi-main-sidebar .fi-sidebar-nav');
        const active = nav.locator('.fi-sidebar-item.fi-active > .fi-sidebar-item-btn').first();
        const activeFits = () => active.evaluate(el => {
            const r = el.getBoundingClientRect(), n = el.closest('.fi-sidebar-nav').getBoundingClientRect();
            return r.top >= n.top - 1 && r.bottom <= n.bottom + 1 &&
                el.contains(document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2));
        });
        await gotoAdmin(page, '/admin/converted-links');
        await expect.poll(activeFits).toBe(true);
        await gotoAdmin(page, '/admin/privacy-requests');
        await expect.poll(activeFits).toBe(true);
        await nav.hover();
        await page.mouse.wheel(0, -1000);
        await expect.poll(() => nav.evaluate(el => el.scrollTop)).toBe(0);
        const search = page.locator('.fi-ta-header-toolbar input[type=search]').first();
        await search.fill('fixture');
        await search.press('Enter');
        await expect(search).toHaveValue('fixture');
        await expect.poll(() => nav.evaluate(el => el.scrollTop)).toBe(0);
        await gotoAdmin(page, '/admin/converted-links');
        await page.evaluate(() => window.Livewire.navigate('/admin/privacy-requests'));
        await expect(page).toHaveURL(/\/admin\/privacy-requests/);
        await expect.poll(activeFits).toBe(true);
    } finally { await context.close(); }
});

test('column chooser keeps the native associated label and explicit Apply target at large text', async ({ browser }) => {
    for (const profile of [{ width: 390, height: 844, font: 15 }, { width: 320, height: 720, font: 20 }]) {
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath, viewport: { width: profile.width, height: profile.height }, isMobile: true, hasTouch: true,
        });
        try {
            if (profile.font === 20) {
                await gotoAdmin(page);
                await page.evaluate(() => {
                    const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
                    const state = JSON.parse(localStorage.getItem(key) || '{}');
                    localStorage.setItem(key, JSON.stringify({ ...state, version: 1, prefs: { ...state.prefs, fontSize: 20, density: 'loose' } }));
                });
            }
            await gotoAdmin(page, '/admin/users');
            const row = page.locator('tr.fi-ta-row').first();
            const optional = row.locator('.fi-ta-cell-referral-code');
            await expect(optional).toBeHidden();
            const label = page.locator('.fi-ta-col-manager-label').filter({ hasText: /^\s*Mã GT\s*$/ }).first();
            const checkbox = label.locator('input[type=checkbox]');
            const apply = page.locator('.fi-ta-col-manager-actions-ctn button:visible').filter({ hasText: 'Áp dụng cột' }).first();
            const open = async () => page.getByRole('button', { name: 'Quản lý cột', exact: true }).click();
            await open();
            await expect(label).toBeVisible();
            await label.scrollIntoViewIfNeeded();
            expect(await label.evaluate(el => el.control === el.querySelector('input[type=checkbox]'))).toBe(true);
            expect((await label.boundingBox()).height).toBeGreaterThanOrEqual(profile.font === 20 ? 55 : 44);
            await expect(checkbox).not.toBeChecked();
            await label.click();
            await expect(checkbox).toBeChecked();
            await expect(apply).toBeVisible();
            expect((await apply.boundingBox()).height).toBeGreaterThanOrEqual(profile.font === 20 ? 55 : 44);
            await apply.click();
            await expect(optional).toBeVisible({ timeout: 20000 });
            await gotoAdmin(page, '/admin/users');
            await expect(optional).toBeVisible({ timeout: 25000 });
            await open();
            await expect(checkbox).toBeChecked();
            await label.click();
            await expect(checkbox).not.toBeChecked();
            await apply.click();
            await expect(optional).toBeHidden({ timeout: 20000 });
        } finally { await context.close(); }
    }
});
