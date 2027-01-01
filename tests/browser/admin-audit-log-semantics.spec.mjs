import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

const fixtureCode = 'v2.fixture.seeded';
const hitCount = el => {
    const r = el.getBoundingClientRect();
    return [r.left + 1, r.left + r.width / 2, r.right - 1]
        .flatMap(x => [r.top + 1, r.top + r.height / 2, r.bottom - 1]
            .map(y => el.contains(document.elementFromPoint(x, y))))
        .filter(Boolean).length;
};

for (const width of [1440, 390]) {
    test('audit history preserves exact trace and read-only actions at ' + width, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Exact desktop and mobile profiles are exercised explicitly.');
        const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
        const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
        const mobile = width < 640;
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath, viewport: { width, height: mobile ? 844 : 900 },
            isMobile: mobile, hasTouch: mobile, reducedMotion: 'reduce',
            init: () => {
                window.qaAuditClipboard = [];
                Object.defineProperty(navigator, 'clipboard', {
                    configurable: true,
                    value: { writeText: async value => window.qaAuditClipboard.push(String(value)) },
                });
            },
        });
        try {
            await context.route('**/*', route => new URL(route.request().url()).origin === ORIGIN ? route.continue() : route.abort());
            await gotoAdmin(page, '/admin/admin-audit-logs');
            const search = page.locator('.fi-ta-search-field input[type=search]').first();
            await search.fill(fixtureCode);
            const rows = page.locator('main table tbody .fi-ta-row');
            await expect(rows).toHaveCount(1);
            const row = rows.first();
            const event = row.locator('.fi-ta-cell-action');
            await expect(event).toContainText('Sự kiện chưa phân loại');
            await expect(event).toContainText(fixtureCode);
            await expect(row.locator('.fi-ta-cell-subject-type')).toContainText('Withdrawal #1');
            await expect(row.locator('.fi-ta-cell-ip-address')).toContainText('127.0.0.1');
            await expect(row.locator('.fi-ta-cell-diff-preview')).toContainText('status');
            const trace = row.locator('.fi-ta-cell-id .fi-copyable');
            await expect(trace).toHaveText('#1');
            await trace.scrollIntoViewIfNeeded();
            await expect.poll(() => trace.evaluate(hitCount)).toBe(9);
            expect((await trace.boundingBox()).height).toBeGreaterThanOrEqual(mobile ? 44 : 24);
            const before = page.url();
            if (mobile) await trace.tap();
            else await trace.click();
            await expect.poll(() => page.evaluate(() => window.qaAuditClipboard)).toEqual(['1']);
            await trace.focus();
            await page.keyboard.press('Enter');
            await expect.poll(() => page.evaluate(() => window.qaAuditClipboard)).toEqual(['1', '1']);
            expect(page.url()).toBe(before);
            await expect(page.locator('.fi-modal-open')).toHaveCount(0);

            const view = row.locator('.fi-ta-actions :is(a,button)').filter({ hasText: 'Xem chi tiết' });
            await view.scrollIntoViewIfNeeded();
            await expect.poll(() => view.evaluate(hitCount)).toBe(9);
            expect((await view.boundingBox()).height).toBeGreaterThanOrEqual(mobile ? 44 : 30);
            await view.click();
            await expect.poll(() => new URL(page.url()).pathname).toBe('/admin/admin-audit-logs/1');
            await expect(page.getByText('Mã hành động (gốc)', { exact: true })).toBeVisible();
            await expect(page.getByText(fixtureCode, { exact: true }).last()).toBeVisible();
            await expect(page.getByText('Bản ghi nhật ký mẫu cho kiểm thử giao diện.', { exact: true })).toBeVisible();
            await expect(page.getByText('127.0.0.1', { exact: true })).toBeVisible();
            await expect(page.locator('.admin-audit-comparison__table code').filter({ hasText: 'pending_review' })).toHaveText('"pending_review"');
            const rawCopy = page.locator('main .fi-copyable').filter({ hasText: fixtureCode }).first();
            await expect(rawCopy).toBeVisible();
            await rawCopy.click();
            await expect.poll(() => page.evaluate(() => window.qaAuditClipboard.at(-1))).toBe(fixtureCode);

            await gotoAdmin(page, '/admin/admin-audit-logs');
            const filters = page.locator('.fi-ta-filters-dropdown .fi-dropdown-trigger button').first();
            await filters.click();
            const panel = page.locator('.fi-ta-filters-dropdown .fi-dropdown-panel:visible');
            const customSelect = panel.locator('.fi-select-input-btn').first();
            await expect(customSelect).toBeVisible();
            await customSelect.click();
            const option = page.getByText('Sự kiện chưa phân loại · ' + fixtureCode, { exact: true }).last();
            await expect(option).toBeVisible();
            await option.click();
            await panel.getByRole('button', { name: /Áp dụng|Lọc/ }).last().click();
            await expect(filters).toHaveAttribute('data-filter-count', '1');
            await expect(rows).toHaveCount(1);
            await expect(rows.first()).toContainText(fixtureCode);
            const indicator = page.locator('.fi-ta-filter-indicators');
            await expect(indicator).toContainText(fixtureCode);
            await indicator.getByRole('button', { name: 'Xóa bộ lọc', exact: true }).click();
            await expect(filters).toHaveAttribute('data-filter-count', '0');

            if (!mobile) {
                const sort = page.getByRole('columnheader', { name: 'Mã', exact: true }).getByRole('button', { name: 'Mã', exact: true });
                await expect(sort).toBeVisible();
                const oldUrl = page.url();
                const previousIds = (await rows.locator('.fi-ta-cell-id .fi-copyable').allTextContents()).map(value => Number(value.trim().replace('#', '')));
                await sort.focus();
                await page.keyboard.press('Enter');
                await expect.poll(() => page.url()).not.toBe(oldUrl);
                await expect(page).toHaveURL(/[?&]sort=/);
                await expect.poll(async () => (await rows.locator('.fi-ta-cell-id .fi-copyable').allTextContents()).map(value => Number(value.trim().replace('#', '')))).toEqual([...previousIds].sort((a, b) => a - b));
            }
            expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
        } finally { await context.close(); auth.cleanup(); }
    });
}
