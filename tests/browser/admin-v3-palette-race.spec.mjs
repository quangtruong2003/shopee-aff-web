import { test, expect } from '@playwright/test';
import { writeFileSync } from 'node:fs';
import { createV2AuthState, openAdminContext, gotoAdmin } from './admin-v2-helpers.mjs';

let auth;
const FIRST = 'WD-FIX-001';
const SECOND = 'WD-FIX-002';
const THIRD = 'WD-FIX-003';

test.beforeAll(async ({ browser }, info) => {
    if (info.project.name === 'desktop') auth = await createV2AuthState(browser);
});
test.afterAll(() => auth?.cleanup());

function promiseGate() {
    let release;
    const promise = new Promise(resolve => { release = resolve; });
    return { promise, release };
}

async function sample(page, info, name) {
    const data = await page.evaluate(() => {
        const dialog = document.querySelector('.admin-command-dialog');
        const input = dialog.querySelector('[role=combobox]');
        return {
            elapsed: Number((performance.now() - (window.__v3PaletteInputAt || performance.now())).toFixed(2)),
            open: dialog.open, query: input.value, focused: document.activeElement === input,
            url: window.location.href, history: window.history.length,
            activeDescendant: input.getAttribute('aria-activedescendant'),
            listHeight: dialog.querySelector('[role=listbox]').getBoundingClientRect().height,
            listMinHeight: window.getComputedStyle(dialog.querySelector('[role=listbox]')).minHeight,
            settledListHeight: window.Alpine.$data(dialog).settledListHeight,
            pendingListHeight: window.Alpine.$data(dialog).pendingListHeight,
            records: [...dialog.querySelectorAll('.admin-command-record')].filter(el => el.getClientRects().length).map(el => el.textContent.trim()),
            skeleton: [...dialog.querySelectorAll('.admin-skeleton-row')].filter(el => el.getClientRects().length).length,
        };
    });
    const path = info.outputPath(name + '.json');
    writeFileSync(path, JSON.stringify(data, null, 2));
    await info.attach(name, { path, contentType: 'application/json' });
    return data;
}

for (const interaction of ['Enter', 'pointer']) {
    test('R4 command palette: stale record cannot navigate via ' + interaction + ' before the 150ms skeleton', async ({ browser }, info) => {
        test.skip(info.project.name !== 'desktop', 'Owns the deterministic browser clock');
        const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
        const secondArrival = promiseGate(), releaseSecond = promiseGate(), secondDone = promiseGate();
        let secondTarget;
        try {
            await page.clock.install();
            await page.route('**/admin/palette-search', async route => {
                const query = route.request().postDataJSON().query;
                if (query !== SECOND) {
                    await route.continue();
                    return;
                }
                const response = await route.fetch();
                const body = await response.json();
                secondTarget = body.results.find(record => record.title === SECOND)?.url;
                secondArrival.release();
                await releaseSecond.promise;
                try { await route.fulfill({ response }); } finally { secondDone.release(); }
            });
            await gotoAdmin(page, '/admin');
            await page.keyboard.press('Control+k');
            const palette = page.getByRole('dialog', { name: 'Tìm kiếm nhanh trong quản trị' });
            await expect(palette).toBeVisible();
            const input = palette.getByRole('combobox');
            await expect(input).toBeFocused();
            await input.fill(FIRST);
            const old = palette.getByRole('option', { name: new RegExp(FIRST) });
            await expect(old).toHaveCount(1);
            await expect(old).toBeVisible();
            const oldBox = await old.boundingBox();
            const before = await sample(page, info, 'first-query');
            expect(before.records).toHaveLength(1);
            await input.evaluate(el => {
                el.addEventListener('input', () => { window.__v3PaletteInputAt = performance.now(); });
            });

            // Freeze only the clock, not Chromium input or network. Advance exactly
            // 100ms to act before the palette's 150ms skeleton and 250ms debounce.
            await page.clock.pauseAt(new Date(await page.evaluate(() => Date.now()) + 100));
            await input.fill(SECOND);
            await page.clock.runFor(100);
            if (interaction === 'Enter') {
                await input.press('Enter');
            } else {
                await page.mouse.click(oldBox.x + oldBox.width / 2, oldBox.y + oldBox.height / 2);
            }
            const immediate = await sample(page, info, 'second-query-early-' + interaction);
            const shot = info.outputPath('early-' + interaction + '.png');
            await page.screenshot({ path: shot, animations: 'allow' });
            await info.attach('early-' + interaction, { path: shot, contentType: 'image/png' });
            expect(immediate.elapsed).toBeLessThan(150);
            expect(immediate.query).toBe(SECOND);
            expect(immediate.open, "Previous record caused navigation in the new query's debounce interval").toBe(true);
            expect(immediate.url).toBe(before.url);
            expect(immediate.history).toBe(before.history);
            expect(immediate.records).toEqual([]);
            expect(immediate.activeDescendant).toBeNull();
            expect(immediate.skeleton).toBe(0);
            expect(immediate.focused).toBe(true);
            expect(Math.abs(immediate.listHeight - before.listHeight)).toBeLessThanOrEqual(1);

            await page.clock.runFor(49);
            const beforeSkeleton = await sample(page, info, 'second-query-before-skeleton');
            expect(beforeSkeleton.elapsed).toBe(149);
            expect(beforeSkeleton.skeleton).toBe(0);
            // Give Alpine one rendering frame after the 150ms threshold.
            await page.clock.runFor(32);
            const loading = await sample(page, info, 'second-query-loading');
            expect(loading.elapsed).toBe(181);
            expect(loading.skeleton).toBe(3);
            expect(loading.records).toEqual([]);
            expect(loading.focused).toBe(true);
            await page.clock.resume();
            await secondArrival.promise;
            expect(secondTarget).toBeTruthy();
            await expect(palette.getByRole('option', { name: new RegExp(FIRST) })).toHaveCount(0);
            await expect(palette.locator('#admin-command-results')).toHaveAttribute('aria-busy', 'true');
            releaseSecond.release();
            await secondDone.promise;
            const current = palette.getByRole('option', { name: new RegExp(SECOND) });
            await expect(current).toBeVisible();
            await expect(palette.getByRole('option', { name: new RegExp(FIRST) })).toHaveCount(0);
            await expect(palette.locator('#admin-command-results')).toHaveAttribute('aria-busy', 'false');
            if (interaction === 'Enter') {
                await expect(input).toBeFocused();
                await input.press('Enter');
            } else {
                await current.click();
            }
            await expect(page).toHaveURL(secondTarget);
            await expect(palette).toBeHidden();
            expect(errors).toEqual([]);
        } finally {
            releaseSecond.release();
            await page.clock.resume().catch(() => {});
            await context.close();
        }
    });
}

test('R4 command palette: a late obsolete response cannot replace current results or cached valid matches', async ({ browser }, info) => {
    test.skip(info.project.name !== 'desktop', 'Uses isolated V2 fixture');
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    const oldArrival = promiseGate(), releaseOld = promiseGate(), oldDone = promiseGate();
    const requests = [];
    try {
        await page.route('**/admin/palette-search', async route => {
            const query = route.request().postDataJSON().query;
            requests.push(query);
            if (query !== SECOND) {
                await route.continue();
                return;
            }
            const response = await route.fetch();
            const body = await response.json();
            expect(body.results.some(record => record.title === SECOND)).toBe(true);
            oldArrival.release();
            await releaseOld.promise;
            try { await route.fulfill({ response }); } catch {
                // Chromium may discard an aborted obsolete fetch before delivery.
            } finally { oldDone.release(); }
        });
        await gotoAdmin(page, '/admin');
        await page.keyboard.press('Control+k');
        const palette = page.getByRole('dialog', { name: 'Tìm kiếm nhanh trong quản trị' });
        const input = palette.getByRole('combobox');
        await input.fill(SECOND);
        await oldArrival.promise;
        await input.fill(THIRD);
        const current = palette.getByRole('option', { name: new RegExp(THIRD) });
        await expect(current).toBeVisible();
        releaseOld.release();
        await oldDone.promise;
        await expect(current).toBeVisible();
        await expect(palette.getByRole('option', { name: new RegExp(SECOND) })).toHaveCount(0);
        await expect(input).toHaveValue(THIRD);
        await expect(input).toBeFocused();
        await input.fill('don hoan tien');
        await expect(palette.getByRole('option', { name: /Đơn hoàn tiền/ }).first()).toBeVisible();
        await expect(palette.getByRole('option', { name: new RegExp(THIRD) })).toHaveCount(0);
        await input.fill(THIRD);
        await expect(current).toBeVisible();
        expect(requests.filter(query => query === THIRD)).toHaveLength(1);
        await sample(page, info, 'late-response-and-cache');
        expect(errors).toEqual([]);
    } finally {
        releaseOld.release();
        await context.close();
    }
});
