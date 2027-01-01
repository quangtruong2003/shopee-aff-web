import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

const hitCount = element => {
    const rect = element.getBoundingClientRect();
    return [rect.left + 1, rect.left + rect.width / 2, rect.right - 1]
        .flatMap(x => [rect.top + 1, rect.top + rect.height / 2, rect.bottom - 1]
            .map(y => element.contains(document.elementFromPoint(x, y))))
        .filter(Boolean).length;
};

test('desktop link history keeps official status and timestamp on single lines', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'The readable 1440px layout is examined explicitly.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath, viewport: { width: 1440, height: 900 }, reducedMotion: 'reduce',
    });
    try {
        await context.route('**/*', route => new URL(route.request().url()).origin === ORIGIN ? route.continue() : route.abort());
        await gotoAdmin(page, '/admin/converted-links');
        await page.evaluate(() => document.fonts.ready);
        const row = page.locator('main .fi-ta-row').filter({ hasText: 'Chính thức s.shopee.vn' }).first();
        await expect(row).toBeVisible();
        const status = row.locator('.fi-ta-cell-short-link-type').getByText('Chính thức s.shopee.vn', { exact: true });
        const timestamp = row.locator('.fi-ta-cell-created-at .fi-ta-text-item');
        await expect(status).toBeVisible();
        await expect(timestamp).toHaveText(/\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}/);
        for (const value of [status, timestamp]) {
            await expect.poll(() => value.evaluate(element => {
                const range = document.createRange();
                const walker = document.createTreeWalker(element, window.NodeFilter.SHOW_TEXT);
                let text = walker.nextNode();
                while (text && !text.textContent.trim()) text = walker.nextNode();
                if (!text) return { lines: 0, visible: false };
                range.selectNodeContents(text);
                const boxes = [...range.getClientRects()].filter(rect => rect.width > 0 && rect.height > 0);
                const cell = element.closest('td').getBoundingClientRect();
                return {
                    lines: new Set(boxes.map(rect => Math.round(rect.top))).size,
                    visible: boxes.length > 0 && boxes.every(rect => rect.left >= cell.left - 1 && rect.right <= cell.right + 1),
                };
            })).toEqual({ lines: 1, visible: true });
        }
        await expect(row.locator('.fi-ta-cell-short-link-type')).toContainText(/\/go\/(?:v2link\d{6}|fxlink\d{6})/);
        await expect(row.locator('.fi-ta-cell-affiliate-link .fi-copyable')).toBeVisible();
        await expect.poll(() => row.locator('.fi-ta-actions').getByText('Chi tiết link', { exact: true }).locator('xpath=ancestor-or-self::*[self::a or self::button][1]').evaluate(hitCount)).toBe(9);
    } finally {
        await context.close();
        auth.cleanup();
    }
});
