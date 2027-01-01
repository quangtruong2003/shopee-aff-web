import { expect, test } from '@playwright/test';
import { createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

// Detect actual line layout, not the td height (which also includes other cells).
const visibleInk = element => {
    const walker = document.createTreeWalker(element, window.NodeFilter.SHOW_TEXT);
    const bounds = element.closest('td').getBoundingClientRect();
    const lines = [];
    let fits = true;
    let node;
    while ((node = walker.nextNode())) {
        if (!node.textContent.trim() || !node.parentElement.checkVisibility() || node.parentElement.closest('.fi-sr-only,[aria-hidden=true]')) continue;
        const range = document.createRange();
        range.selectNodeContents(node);
        for (const rect of range.getClientRects()) {
            if (!rect.width || !rect.height) continue;
            if (!lines.some(top => Math.abs(top - rect.top) < 2)) lines.push(rect.top);
            if (rect.left < bounds.left - 1 || rect.right > bounds.right + 1) fits = false;
        }
    }
    return { lines: lines.length, fits };
};

test('desktop finance worklists keep fixed dates, risk labels and plan identities readable', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'The single-line desktop budget applies at 1440px.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    const { context, page } = await openAdminContext(browser, { authState: auth.statePath, viewport: { width: 1440, height: 900 } });
    const date = /\d{2}\/\d{2}\/\d{4}\s+\d{2}:\d{2}/;
    try {
        const cases = [
            ['/admin/withdrawals', 'WD-FIX-003', [
                ['.fi-ta-cell-risk-badges .fi-ta-text-item', /Rủi ro/],
                ['.fi-ta-cell-created-at .fi-ta-text-item', date],
            ]],
            ['/admin/vip-subscriptions', 'V2VIP001', [
                ['[class~="fi-ta-cell-plan.name"] .fi-ta-text-item', /VIP 30 ngày/],
            ]],
            ['/admin/referrals', 'SHOPEEV2', [
                ['.fi-ta-cell-created-at .fi-ta-text-item', date],
            ]],
            ['/admin/referral-commissions', '25.000', [
                ['.fi-ta-cell-hold-until .fi-ta-text-item', date],
            ]],
            ['/admin/import-batches', 'bao-cao-shopee-30-12-2026.csv', [
                ['.fi-ta-cell-filename .fi-ta-text-item', 'bao-cao-shopee-30-12-2026.csv'],
                ['.fi-ta-cell-created-at .fi-ta-text-item', date],
            ]],
        ];
        for (const [route, ident, columns] of cases) {
            await gotoAdmin(page, route);
            await page.evaluate(() => document.fonts.ready);
            const row = page.locator('main .fi-ta-table tbody tr.fi-ta-row').filter({ hasText: ident }).first();
            await expect(row).toBeVisible();
            for (const [selector, content] of columns) {
                const value = row.locator(selector).first();
                await expect(value).toHaveText(content);
                await expect.poll(() => value.evaluate(visibleInk), { message: route + ' ' + selector + ' must fit one readable line' }).toEqual({ lines: 1, fits: true });
            }
            expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
        }
    } finally {
        await context.close();
        auth.cleanup();
    }
});
