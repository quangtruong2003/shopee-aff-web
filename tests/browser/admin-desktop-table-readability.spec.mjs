import { expect, test } from '@playwright/test';
import { createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

// The seeded Flash campaign has two timestamps and the complete spent/cap pair.
// A td's height alone cannot tell us whether the value itself wrapped or clipped.
const renderedValue = element => {
    const range = document.createRange();
    const walker = document.createTreeWalker(element, window.NodeFilter.SHOW_TEXT);
    let text = walker.nextNode();
    while (text && !text.textContent.trim()) text = walker.nextNode();
    if (!text) return { lines: 0, visible: false };
    range.selectNodeContents(text);
    const lines = [...range.getClientRects()].filter(rect => rect.width > 0 && rect.height > 0);
    const cell = element.closest('td').getBoundingClientRect();
    const visible = lines.length > 0 && lines.every(rect => rect.left >= cell.left - 1 && rect.right <= cell.right + 1);
    return { lines: new Set(lines.map(rect => Math.round(rect.top))).size, visible };
};

test('desktop campaign table displays complete dates and budget without broken lines', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'The width contract applies to a 1440px desktop.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    const { context, page } = await openAdminContext(browser, { authState: auth.statePath, viewport: { width: 1440, height: 900 } });
    try {
        await gotoAdmin(page, '/admin/flash-campaigns');
        await page.evaluate(() => document.fonts.ready);
        const row = page.locator('main .fi-ta-table tbody tr.fi-ta-row').filter({ hasText: 'Flash hoàn tiền Tết' }).first();
        await expect(row).toBeVisible();
        for (const [column, pattern] of [
            ['starts-at', /\d{2}\/\d{2}\/\d{4}\s+\d{2}:\d{2}/],
            ['ends-at', /\d{2}\/\d{2}\/\d{4}\s+\d{2}:\d{2}/],
            ['budget-spent-vnd', /120\.000đ\s*\/\s*2\.000\.000đ/],
        ]) {
            const value = row.locator('.fi-ta-cell-' + column + ' .fi-ta-text-item').first();
            await expect(value).toHaveText(pattern);
            await expect.poll(() => value.evaluate(renderedValue), { message: column + ' must remain fully visible on one line' }).toEqual({ lines: 1, visible: true });
        }
        expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
    } finally {
        await context.close();
        auth.cleanup();
    }
});
