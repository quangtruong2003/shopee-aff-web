import { expect, test } from '@playwright/test';
import { createV2AuthState, gotoAdmin, openAdminContext, waitRuntime } from './admin-v2-helpers.mjs';

let auth;
test.beforeAll(async ({ browser }) => { auth = await createV2AuthState(browser); });
test.afterAll(() => auth?.cleanup());

const readHistory = (page) => page.evaluate(() => ({
    href: window.location.href,
    length: window.history.length,
    key: window.navigation?.currentEntry?.key || window.history.state?.alpine?.snapshotIdx,
    index: window.navigation?.currentEntry?.index ?? window.history.state?.__shopeeAdminHistoryIndex ?? null,
}));

const traverse = (page, delta) => page.evaluate((step) => window.history.go(step), delta);

for (const [delta, fallback] of [[-1, false], [1, false], [-1, true], [1, true]]) {
    const direction = delta === -1 ? 'Back' : 'Forward';
    test(`dirty settings: native ${direction} ${fallback ? '(History API only)' : '(Navigation API)'} Stay preserves draft and history, Discard reaches the existing entry`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Independent native history acceptance');
        const { context, page, errors } = await openAdminContext(browser, {
            authState: auth.statePath,
            init: fallback ? () => Object.defineProperty(window, 'navigation', { value: undefined, configurable: true }) : null,
        });
        try {
            await gotoAdmin(page, '/admin');
            const overview = await readHistory(page);
            await page.locator('a[href$="/admin/admin-settings"]:visible').first().click();
            await expect(page.locator('h1')).toHaveText('Cài đặt admin');
            await waitRuntime(page);

            await page.locator('.admin-pinned-link').filter({ hasText: 'Lệnh rút tiền' }).first().click();
            await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
            await waitRuntime(page);
            const withdrawals = await readHistory(page);
            await traverse(page, -1);
            await expect(page.locator('h1')).toHaveText('Cài đặt admin');
            await waitRuntime(page);

            const value = page.locator('#admin-font-size-value');
            const increment = page.locator('[data-admin-action="font-inc"]');
            const dialog = page.locator('#admin-leave-dialog');
            const stay = dialog.locator('[data-admin-action="leave-stay"]');
            const discard = dialog.locator('[data-admin-action="leave-discard"]');
            const baseline = await value.textContent();
            await increment.click();
            await increment.focus();
            const draft = await value.textContent();
            expect(draft).not.toBe(baseline);
            const before = await readHistory(page);

            for (let attempt = 0; attempt < 2; attempt++) {
                await traverse(page, delta);
                await expect(dialog, `Unsaved native traversal attempt ${attempt + 1} must prompt before changing committed page`).toBeVisible({ timeout: 3000 });
                await expect(stay).toBeFocused();
                await expect(page).toHaveURL(before.href);
                expect(await readHistory(page)).toEqual(before);
                await expect(page.locator('h1')).toHaveText('Cài đặt admin');
                await expect(value).toHaveText(draft);
                await expect(page.locator('[data-admin-footer-settings]')).toHaveClass(/is-active/);
                await stay.click();
                await expect(dialog).toBeHidden();
                await expect(increment).toBeFocused();
                expect(await readHistory(page)).toEqual(before);
                await expect(value).toHaveText(draft);
            }

            await traverse(page, delta);
            await expect(dialog).toBeVisible();
            await discard.click();
            const target = delta === -1 ? overview : withdrawals;
            await expect(page).toHaveURL(target.href);
            await expect(page.locator('h1')).toHaveText(delta === -1 ? 'Tổng quan vận hành' : 'Lệnh rút tiền');
            const after = await readHistory(page);
            expect(after.length).toBe(before.length);
            // Livewire creates its initial page snapshot on the first push.
            if (target.key !== undefined) expect(after.key).toBe(target.key);
            expect(after.key).toBeTruthy();
            expect(after.index).toBe(target.index);
            await traverse(page, -delta);
            await expect(page.locator('h1')).toHaveText('Cài đặt admin');
            await expect(value).toHaveText(baseline);
            expect(await readHistory(page)).toEqual(before);
            await traverse(page, delta);
            await expect(page).toHaveURL(target.href);
            expect(await readHistory(page)).toEqual(after);
            expect(errors).toEqual([]);
        } finally {
            await context.close();
        }
    });
}

for (const fallback of [false, true]) {
    test(`dirty Filament resource: native Back ${fallback ? '(History API only)' : '(Navigation API)'} Stay preserves URL, existing history, unsaved field and focus`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Independent native history acceptance');
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath,
            init: fallback ? () => Object.defineProperty(window, 'navigation', { value: undefined, configurable: true }) : null,
        });
        try {
            await gotoAdmin(page, '/admin/articles');
            const list = await readHistory(page);
            await page.locator('.fi-ta-row a[href*="/admin/articles/1/edit"]').first().click();
            await expect(page).toHaveURL(/\/admin\/articles\/1\/edit$/);
            await waitRuntime(page);
            const title = page.getByLabel('Tiêu đề bài viết');
            const original = await title.inputValue();
            const revised = 'Bài viết fixture chưa lưu (kiểm tra Back)';
            await title.fill(revised);
            await title.focus();
            const before = await readHistory(page);

            // Count every native prompt, including any accidental prompt from
            // the history-restoration traversal. Automatically dismiss extras.
            const prompts = [];
            let acceptNext = false;
            page.on('dialog', async (dialog) => {
                prompts.push({ type: dialog.type(), text: dialog.message() });
                const accept = acceptNext;
                acceptNext = false;
                if (accept) await dialog.accept();
                else await dialog.dismiss();
            });
            for (let attempt = 1; attempt <= 2; attempt++) {
                await traverse(page, -1);
                await expect.poll(() => prompts.length).toBe(attempt);
                expect(prompts.at(-1).text).toMatch(/thay đổi chưa lưu|unsaved changes/i);
                expect(prompts.at(-1).type).toBe('confirm');
                await expect(page).toHaveURL(before.href, { timeout: 3000 });
                expect(await readHistory(page)).toEqual(before);
                await expect(title).toHaveValue(revised);
                await expect(title).toBeFocused();
                expect(prompts.length).toBe(attempt);
            }

            acceptNext = true;
            await traverse(page, -1);
            await expect.poll(() => prompts.length).toBe(3);
            expect(prompts.at(-1).text).toMatch(/thay đổi chưa lưu|unsaved changes/i);
            await expect(page).toHaveURL(list.href);
            await expect(page.locator('h1')).toHaveText('Bài viết');
            const after = await readHistory(page);
            expect(after.length).toBe(before.length);
            if (list.key !== undefined) expect(after.key).toBe(list.key);
            expect(after.key).toBeTruthy();
            expect(after.index).toBe(list.index);
            await traverse(page, 1);
            await expect(page).toHaveURL(before.href);
            await expect(title).toHaveValue(original);
            expect(await readHistory(page)).toEqual(before);
            await traverse(page, -1);
            await expect(page).toHaveURL(list.href);
            expect(await readHistory(page)).toEqual(after);
            expect(prompts.length).toBe(3);
            // Fresh server read: the unsaved article title was never persisted.
            await gotoAdmin(page, '/admin/articles/1/edit');
            await expect(page.getByLabel('Tiêu đề bài viết')).toHaveValue(original);
            expect(prompts.length).toBe(3);
        } finally {
            await context.close();
        }
    });
}

for (const width of [390, 1440]) {
    test(`table preferences: page-size change while a new page head is pending belongs to the new visible table at ${width}px`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Independent table ownership acceptance');
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath,
            viewport: { width, height: width === 390 ? 844 : 900 },
            isMobile: width === 390,
            hasTouch: width === 390,
        });
        let releaseHead;
        let headHit;
        const gate = new Promise(resolve => { releaseHead = resolve; });
        const requested = new Promise(resolve => { headHit = resolve; });
        const sizes = () => page.locator('main .fi-ta select:visible').filter({
            has: page.locator('option[value="5"]'),
        }).filter({
            has: page.locator('option[value="25"]'),
        }).first();
        const tableId = (select) => select.evaluate(el => el.closest('[wire\\:id]')?.getAttribute('wire:id'));
        const readPrefs = () => page.evaluate(() => {
            const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
            const prefs = JSON.parse(window.localStorage.getItem(key) || '{}').tablePrefs || {};
            return {
                links: prefs['converted-links']?.pageSize ?? null,
                users: prefs.users?.pageSize ?? null,
            };
        });
        try {
            await gotoAdmin(page, '/admin/converted-links');
            const linksSize = sizes();
            await expect(linksSize).toBeVisible();
            expect(await linksSize.evaluate(el => Array.from(el.attributes).some(a => a.name.startsWith('wire:model') && a.value === 'tableRecordsPerPage'))).toBe(true);
            const linksId = await tableId(linksSize);
            expect(linksId).toBeTruthy();
            await linksSize.selectOption('5');
            await expect.poll(readPrefs).toEqual({ links: 5, users: null });
            await expect(page.locator('main .fi-ta-row')).toHaveCount(5);

            await page.route('**/fixture-v3-table-prefs-delayed-head.js', async (route) => {
                headHit();
                await gate;
                await route.fulfill({ contentType: 'application/javascript', body: 'window.__fixtureTablePrefsHeadLoaded = true;' }).catch(() => {});
            });
            await page.route('**/admin/users', async (route) => {
                const response = await route.fetch();
                const body = (await response.text()).replace('</head>', '<script src="/fixture-v3-table-prefs-delayed-head.js"></script></head>');
                await route.fulfill({ response, body });
            });
            await page.evaluate(() => window.Livewire.navigate('/admin/users'));
            await requested;
            await expect(page).toHaveURL(/\/admin\/users$/);
            const userSize = sizes();
            await expect(userSize).toBeVisible();
            const usersId = await tableId(userSize);
            expect(usersId).toBeTruthy();
            expect(usersId).not.toBe(linksId);
            expect(await page.evaluate(() => Boolean(window.__fixtureTablePrefsHeadLoaded))).toBe(false);

            // The new native select is visible but the old table runtime may
            // still exist until Livewire's delayed navigated notification.
            await userSize.selectOption('25');
            expect(await page.evaluate(() => Boolean(window.__fixtureTablePrefsHeadLoaded))).toBe(false);
            expect(await readPrefs(), 'Visible Users select must never overwrite Converted Links preferences before the head finishes')
                .toEqual({ links: 5, users: 25 });
            releaseHead();
            await page.waitForFunction(() => window.__fixtureTablePrefsHeadLoaded);
            await expect.poll(() => page.evaluate(async id => {
                try {
                    const wire = window.Livewire.find(id);
                    return wire ? Number(await wire.get('tableRecordsPerPage')) : null;
                } catch {
                    return null;
                }
            }, usersId)).toBe(25);
            await expect(userSize).toHaveValue('25');
            expect(await readPrefs()).toEqual({ links: 5, users: 25 });
            await traverse(page, -1);
            await expect(page).toHaveURL(/\/admin\/converted-links$/);
            await expect(sizes()).toHaveValue('5');
            await expect(page.locator('main .fi-ta-row')).toHaveCount(5);
            expect(await readPrefs()).toEqual({ links: 5, users: 25 });
            await traverse(page, 1);
            await expect(page).toHaveURL(/\/admin\/users$/);
            await expect(sizes()).toHaveValue('25');
            expect(await readPrefs()).toEqual({ links: 5, users: 25 });
        } finally {
            releaseHead();
            await context.close();
        }
    });
}
