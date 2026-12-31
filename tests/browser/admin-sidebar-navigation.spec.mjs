import { expect, test } from '@playwright/test';
import { createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

test('a real SPA route change reveals the selected sidebar item without undoing later manual scrolling', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'The expiring route reveal applies to the expanded desktop sidebar.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: { width: 1440, height: 900 },
        reducedMotion: 'reduce',
    });
    try {
        await gotoAdmin(page, '/admin/seo-redirects');
        const nav = page.locator('.fi-main-sidebar .fi-sidebar-nav');
        await nav.evaluate(el => { el.scrollTop = 0; });
        await expect.poll(() => nav.evaluate(el => el.scrollTop)).toBe(0);

        await page.evaluate(() => window.Livewire.navigate('/admin/privacy-requests'));
        await page.waitForURL('**/admin/privacy-requests');
        const active = nav.locator('.fi-sidebar-item.fi-active > .fi-sidebar-item-btn').first();
        await expect(active).toHaveAttribute('href', /\/admin\/privacy-requests$/);
        await expect.poll(() => active.evaluate(el => {
            const viewport = el.closest('.fi-sidebar-nav').getBoundingClientRect();
            const item = el.getBoundingClientRect();
            return item.top >= viewport.top - 1 && item.bottom <= viewport.bottom + 1;
        })).toBe(true);
        expect(await nav.evaluate(el => el.scrollTop)).toBeGreaterThan(0);
        expect(await page.evaluate(() => window.scrollY)).toBe(0);

        // Scrolling after navigation is intentional; a same-path filter morph must not reveal the item again.
        await nav.hover();
        await page.mouse.wheel(0, -10000);
        await expect.poll(() => nav.evaluate(el => el.scrollTop)).toBe(0);
        const search = page.locator('.fi-ta-search-field input[type=search]').first();
        await expect(search).toBeVisible();
        const update = page.waitForResponse(response => response.request().method() === 'POST' && response.url().includes('/livewire') && response.url().includes('/update'));
        await search.fill('fixture-no-matching-privacy-request');
        await update;
        await page.waitForTimeout(700);
        expect(await nav.evaluate(el => el.scrollTop)).toBe(0);
    } finally {
        await context.close();
        auth.cleanup();
    }
});

test('the path reveal leaves the collapsed desktop sidebar and closed mobile drawer unchanged', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Both sidebar modes are covered explicitly.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    try {
        for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
            const isMobile = viewport.width === 390;
            const { context, page } = await openAdminContext(browser, {
                authState: auth.statePath,
                viewport,
                isMobile,
                hasTouch: isMobile,
                reducedMotion: 'reduce',
            });
            try {
                await gotoAdmin(page, '/admin/seo-redirects');
                if (!isMobile) {
                    await page.locator('[data-admin-action="toggle-sidebar"]').click();
                    await expect(page.locator('html')).toHaveAttribute('data-admin-sidebar', 'collapsed');
                }
                await expect.poll(() => page.evaluate(() => window.Alpine.store('sidebar').isOpen)).toBe(false);
                await page.evaluate(() => window.Livewire.navigate('/admin/privacy-requests'));
                await page.waitForURL('**/admin/privacy-requests');
                await page.waitForTimeout(600);
                expect(await page.evaluate(() => window.Alpine.store('sidebar').isOpen)).toBe(false);
                if (!isMobile) await expect(page.locator('html')).toHaveAttribute('data-admin-sidebar', 'collapsed');
                else await expect(page.locator('body')).not.toHaveClass(/admin-drawer-open/);
            } finally {
                await context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});
