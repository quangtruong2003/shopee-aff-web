import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState } from './admin-v2-helpers.mjs';

// Synthetic fixture only. These tests never confirm a financial action or save settings.
let auth;
test.beforeAll(async ({ browser }) => {
    auth = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE
        ? { statePath: process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE, cleanup() {} }
        : await createV2AuthState(browser);
});
test.afterAll(() => auth?.cleanup());
for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
    test(`table chrome, actions and scrolling at ${viewport.width}`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Exact viewports are exercised explicitly.');
        const context = await browser.newContext({ storageState: auth.statePath, viewport });
        try {
            const page = await context.newPage();
            for (const slug of ['users', 'withdrawals', 'referrals', 'cashback-orders', 'article-categories', 'privacy-requests']) {
                await page.goto(`${ORIGIN}/admin/${slug}`, { waitUntil: 'domcontentloaded' });
                const row = page.locator('.fi-ta-row:visible').first();
                await expect(row).toBeVisible();
                const tools = page.locator('.fi-ta-header-toolbar');
                const filt = tools.locator('.fi-ta-filters-dropdown button:visible').first();
                const cols = tools.locator('.fi-ta-col-manager-dropdown button:visible').first();
                if (await filt.count() && await cols.count()) {
                    const f = await filt.boundingBox(), c = await cols.boundingBox();
                    if (viewport.width > 640) expect(Math.abs(f.y - c.y), slug).toBeLessThanOrEqual(2);
                    expect(c.x + c.width, slug).toBeLessThanOrEqual(viewport.width);
                    if (await filt.getAttribute('data-filter-count') === '0') await expect(filt.locator('.fi-icon-btn-badge-ctn')).toBeHidden();
                }
                const errors = await row.evaluate((r) => {
                    const result = [];
                    for (const link of r.querySelectorAll('.fi-ta-actions .fi-link, .fi-ta-actions .fi-btn')) {
                        const box = link.getBoundingClientRect(), cell = link.closest('td')?.getBoundingClientRect();
                        if (!cell || !box.width) continue;
                        if (box.left < cell.left - 1 || box.right > cell.right + 1) result.push('cell spill');
                        const icon = [...link.querySelectorAll('svg')].find(e => e.getBoundingClientRect().width);
                        const label = link.querySelector('.fi-link-label, .fi-btn-label');
                        if (icon && label) {
                            const i = icon.getBoundingClientRect(), t = label.getBoundingClientRect();
                            if (Math.abs((i.y + i.height / 2) - (t.y + t.height / 2)) > 2) result.push('icon baseline');
                        }
                    }
                    return result;
                });
                expect(errors, slug).toEqual([]);
                const region = page.locator('.fi-ta-content-ctn:visible').first();
                if (await region.evaluate(r => r.scrollWidth > r.clientWidth + 2)) {
                    await expect(page.getByRole('button', { name: /Cột cuối/ }).first()).toBeVisible();
                    await region.focus();
                    await page.keyboard.press('End');
                    await expect.poll(() => region.evaluate(r => r.scrollWidth - r.clientWidth - r.scrollLeft)).toBeLessThanOrEqual(2);
                    await page.keyboard.press('Home');
                    await expect.poll(() => region.evaluate(r => r.scrollLeft)).toBeLessThanOrEqual(1);
                }
            }
        } finally { await context.close(); }
    });
    test(`roving tab focus survives Livewire replacement at ${viewport.width}`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Exact viewports are exercised explicitly.');
        const context = await browser.newContext({ storageState: auth.statePath, viewport });
        try {
            const page = await context.newPage();
            for (const slug of ['shopee-api-data', 'seo-center', 'import-shopee-report']) {
                await page.goto(`${ORIGIN}/admin/${slug}`, { waitUntil: 'domcontentloaded' });
                const tabs = page.getByRole('tablist').first().getByRole('tab');
                await tabs.first().focus();
                const length = await tabs.count();
                for (const [key, index] of [['ArrowRight', 1], ['ArrowRight', 2 % length], ['Home', 0], ['End', length - 1]]) {
                    await page.keyboard.press(key);
                    await expect(tabs.nth(index)).toHaveAttribute('aria-selected', 'true');
                    await expect(tabs.nth(index)).toBeFocused();
                }
            }
        } finally { await context.close(); }
    });
}

test('cancelling browser history keeps the settings draft and URL together, without another history entry', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Single history stack');
    const context = await browser.newContext({ storageState: auth.statePath, viewport: { width: 1440, height: 900 } });
    try {
        const page = await context.newPage();
        await page.goto(`${ORIGIN}/admin/manage-settings/storefront`, { waitUntil: 'domcontentloaded' });
        await page.locator('.fi-page-sub-navigation-sidebar a[href$="/manage-settings/general"]:visible').first().click();
        await expect(page).toHaveURL(/\/manage-settings\/general$/);
        const input = page.locator('input[id$="brand_name"]:visible').first();
        await expect(input).toBeVisible();
        const draft = 'Bản nháp kiểm thử lịch sử';
        await input.fill(draft);
        await expect(page.locator('.shopee-admin-settings__form')).toHaveAttribute('data-unsaved', 'true');
        const count = await page.evaluate(() => window.history.length);
        const dialogs = [];
        let stay = true;
        page.on('dialog', async (d) => {
            dialogs.push(d.type());
            if (stay) await d.dismiss(); else await d.accept();
        });
        await page.evaluate(() => window.history.back());
        await expect.poll(() => dialogs.length).toBe(1);
        await expect(page).toHaveURL(/\/manage-settings\/general$/);
        await expect(input).toHaveValue(draft);
        expect(await page.evaluate(() => window.history.length)).toBe(count);
        stay = false;
        await page.evaluate(() => window.history.back());
        await expect(page).toHaveURL(/\/manage-settings\/storefront$/);
        await expect(page.getByRole('heading', { level: 1 })).not.toHaveText('Thương hiệu');
        expect(dialogs).toEqual(['confirm', 'confirm']);
    } finally { await context.close(); }
});
test('legal reader opens at the beginning of the document and Escape returns to the originating action', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Mobile reading viewport');
    const context = await browser.newContext({ storageState: auth.statePath, viewport: { width: 390, height: 844 } });
    try {
        const page = await context.newPage();
        await page.goto(`${ORIGIN}/admin/legal-documents`, { waitUntil: 'domcontentloaded' });
        const opener = page.getByRole('button', { name: 'Xem nội dung' }).first();
        await opener.click();
        const modal = page.locator('.fi-modal-window:visible').first();
        await expect(modal).toBeVisible();
        const heading = modal.locator('.fi-modal-heading');
        await expect(heading).toBeInViewport();
        expect(await modal.evaluate(m => { const scroller = m.querySelector('.fi-modal-content'); return scroller?.scrollTop || 0; })).toBeLessThanOrEqual(1);
        await page.keyboard.press('Escape');
        await expect(modal).toHaveCount(0);
        await expect(opener).toBeFocused();
    } finally { await context.close(); }
});

test('mobile Overview return link survives a late Analytics wire:init and history', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact mobile viewport');
    const { statePath } = auth;
    const context = await browser.newContext({ storageState: statePath, viewport: { width: 390, height: 844 }, hasTouch: true });
    const page = await context.newPage();
    let markHeld, release;
    const held = new Promise(resolve => { markHeld = resolve; });
    const gate = new Promise(resolve => { release = resolve; });
    let heldOnce = false;
    const holdInit = async route => {
        if (!heldOnce && route.request().method() === 'POST' && route.request().postData()?.includes('loadAnalytics')) {
            heldOnce = true;
            markHeld();
            await gate;
        }
        await route.continue().catch(() => {});
    };
    try {
        await page.goto(`${ORIGIN}/admin`, { waitUntil: 'domcontentloaded' });
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Tổng quan vận hành');
        await page.route('**/livewire*/update', holdInit);
        // Navigate through the real mobile menu, not by directly opening a URL.
        await page.locator('[data-admin-action="open-sidebar"]:visible').first().click();
        const group = page.locator('.fi-sidebar-group[data-group-label="SEO & Tăng trưởng"]');
        const destination = group.locator('a.fi-sidebar-item-btn[href$="/admin/analytics"]');
        if (!(await destination.isVisible())) await group.locator('.fi-sidebar-group-btn:visible').first().click();
        await destination.click();
        await expect(page).toHaveURL(/\/admin\/analytics/);
        await held;
        const back = page.locator('#admin-back-overview-slot a[data-admin-action="back-to-overview"]');
        const heading = page.getByRole('heading', { level: 1 });
        const initialSkeleton = page.locator('[data-analytics-skeleton="initial"]');
        await expect(initialSkeleton).toBeVisible();
        await expect(back).toBeVisible();
        await expect(back).toHaveAttribute('href', /\/admin\/?$/);
        // Deliberately finish after the old 420/900ms refresh timers have expired.
        await page.waitForTimeout(1200);
        const headingBefore = await heading.boundingBox();
        const previousLink = await back.elementHandle();
        await back.focus();
        release();
        await expect(initialSkeleton).toHaveCount(0);
        await expect(back).toBeVisible();
        await expect(back).toBeFocused();
        expect(await back.evaluate((node, old) => node === old, previousLink)).toBe(true);
        const headingAfter = await heading.boundingBox();
        expect(Math.abs(headingAfter.y - headingBefore.y)).toBeLessThanOrEqual(2);

        await page.evaluate(() => window.history.back());
        await expect(page).toHaveURL(/\/admin\/?$/);
        await expect(heading).toHaveText('Tổng quan vận hành');
        await expect(back).toBeHidden();
        await page.evaluate(() => window.history.forward());
        await expect(page).toHaveURL(/\/admin\/analytics/);
        await expect(back).toBeVisible();
        await back.click();
        await expect(page).toHaveURL(/\/admin\/?$/);
        await expect(heading).toHaveText('Tổng quan vận hành');
    } finally {
        release();
        await context.close();
    }

    // A separate tab/session opened directly must not acquire a fake relation to Overview.
    const direct = await browser.newContext({ storageState: statePath, viewport: { width: 390, height: 844 }, hasTouch: true });
    try {
        const directPage = await direct.newPage();
        await directPage.goto(`${ORIGIN}/admin/analytics`, { waitUntil: 'domcontentloaded' });
        await expect(directPage.locator('[data-analytics-skeleton="initial"]')).toHaveCount(0);
        await expect(directPage.locator('#admin-back-overview-slot')).toBeHidden();
        await expect(directPage.locator('#admin-back-overview-slot a')).toHaveCount(0);
    } finally { await direct.close(); }
});
