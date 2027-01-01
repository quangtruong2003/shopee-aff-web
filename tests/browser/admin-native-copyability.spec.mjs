import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

const targets = [
    ['users', 'id'],
    ['promo-codes', 'code'],
    ['converted-links', 'affiliate-link'],
    ['cashback-orders', 'order-id'],
    ['withdrawals', 'transfer-code'],
    ['vip-subscriptions', 'transfer-code'],
    ['referrals', 'referral-code-used'],
];

for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
    test(`existing native list copy controls remain standalone and exact at ${viewport.width}px`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Exact viewports and input types are exercised explicitly.');
        test.setTimeout(240000);
        const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
        const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
        const mobile = viewport.width < 768;
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath,
            viewport,
            isMobile: mobile,
            hasTouch: mobile,
            init: () => {
                window.__qaNativeCopy = [];
                Object.defineProperty(navigator, 'clipboard', {
                    configurable: true,
                    value: { writeText: async value => window.__qaNativeCopy.push(String(value)) },
                });
            },
        });
        try {
            await context.route('**/*', route => new URL(route.request().url()).origin === ORIGIN ? route.continue() : route.abort());
            for (const [route, field] of targets) {
                await gotoAdmin(page, `/admin/${route}`);
                const copy = page.locator(`main .fi-ta-row .fi-ta-cell-${field} .fi-copyable`).first();
                await expect(copy).toBeVisible();
                if (mobile && route === 'converted-links') {
                    const changeAffiliateColumn = async enabled => {
                        await page.getByRole('button', { name: 'Quản lý cột', exact: true }).click();
                        const label = page.locator('.fi-dropdown-panel label').filter({ hasText: 'Link Affiliate' }).first();
                        const checkbox = label.locator('input[type=checkbox]');
                        await expect(checkbox).toBeEnabled();
                        if (await checkbox.isChecked() !== enabled) await label.click();
                        await expect(checkbox).toHaveJSProperty('checked', enabled);
                        await page.getByRole('button', { name: 'Áp dụng cột', exact: true }).click();
                        if (enabled) await expect(copy).toBeVisible({ timeout: 20000 });
                        else await expect(copy).toBeHidden({ timeout: 20000 });
                    };
                    await changeAffiliateColumn(false);
                    await gotoAdmin(page, '/admin/converted-links');
                    await expect(copy).toBeHidden({ timeout: 20000 });
                    await changeAffiliateColumn(true);
                    await gotoAdmin(page, '/admin/converted-links');
                    await expect(copy).toBeVisible({ timeout: 20000 });
                }
                await expect(copy).toHaveAttribute('role', 'button');
                await expect(copy).toHaveAttribute('tabindex', '0');
                await expect(copy).toHaveAttribute('aria-label', /^Sao chép /);
                await expect(copy.locator('svg')).toHaveCount(1);
                expect(await copy.evaluate(el => Boolean(el.parentElement.closest('button, a[href]')))).toBe(false);
                await copy.scrollIntoViewIfNeeded();
                const box = await copy.boundingBox();
                expect(box.width).toBeGreaterThanOrEqual(mobile ? 44 : 24);
                expect(box.height).toBeGreaterThanOrEqual(mobile ? 44 : 24);
                expect(await copy.evaluate(el => {
                    const rect = el.getBoundingClientRect();
                    return [rect.left + 1, rect.left + rect.width / 2, rect.right - 1].every(x =>
                        [rect.top + 1, rect.top + rect.height / 2, rect.bottom - 1].every(y => el.contains(document.elementFromPoint(x, y))));
                })).toBe(true);
                const expected = (await copy.innerText()).trim();
                expect(expected).not.toMatch(/\.\.\.$|…$/);
                const currentUrl = page.url();
                const row = copy.locator('xpath=ancestor::tr[1]');
                await expect(row.locator('.fi-ta-actions :is(a,button)').first()).toBeVisible();
                for (const gesture of ['pointer', 'Enter', 'Space']) {
                    const before = await page.evaluate(() => window.__qaNativeCopy.length);
                    if (gesture === 'pointer') {
                        if (mobile) await copy.tap();
                        else await copy.click();
                    } else {
                        await copy.focus();
                        await page.keyboard.press(gesture);
                    }
                    await expect.poll(() => page.evaluate(() => window.__qaNativeCopy.length)).toBe(before + 1);
                    expect(await page.evaluate(() => window.__qaNativeCopy.at(-1))).toBe(expected);
                    expect(page.url()).toBe(currentUrl);
                    await expect(page.locator('.fi-modal-open')).toHaveCount(0);
                }
            }
        } finally {
            await context.close();
            auth.cleanup();
        }
    });
}
