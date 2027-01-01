import { expect, test } from '@playwright/test';
import { createV2AuthState, openAdminContext, ORIGIN } from './admin-v2-helpers.mjs';

async function holdLivewire(page, method) {
    let release;
    let started;
    const gate = new Promise(resolve => { release = resolve; });
    const held = new Promise(resolve => { started = resolve; });
    let seen = false;
    const handler = async route => {
        if (!seen && route.request().method() === 'POST' && route.request().postData()?.includes('"method":"' + method + '"')) {
            seen = true;
            started();
            await gate;
        }
        await route.continue().catch(() => {});
    };
    await page.route('**/livewire*/update', handler);
    return {
        held,
        async complete() {
            const response = page.waitForResponse(result => result.request().method() === 'POST'
                && result.request().postData()?.includes('"method":"' + method + '"'), { timeout: 30_000 });
            release();
            expect((await response).ok()).toBe(true);
        },
        async close() { release(); await page.unroute('**/livewire*/update', handler); },
    };
}

async function reportGeometry(report) {
    return report.evaluate(el => {
        const box = node => {
            const r = node.getBoundingClientRect();
            return { y: r.y + window.scrollY, height: r.height };
        };
        const metrics = el.querySelector('[data-analytics-metrics], .admin-profit-kpis');
        const cards = [...metrics.children].map(card => ({ card: box(card), label: box(card.querySelector('.shopee-admin-analytics__metric-label')) }));
        const swap = el.querySelector('.admin-report-data-swap');
        const heading = swap.closest('.fi-section').querySelector('.fi-section-header-heading');
        return { cards, heading: box(heading), swap: box(swap) };
    });
}

function expectStableReport(before, after, tolerance) {
    expect(after.cards).toHaveLength(before.cards.length);
    for (const [i, item] of before.cards.entries()) {
        expect(Math.abs(after.cards[i].label.y - item.label.y)).toBeLessThanOrEqual(tolerance);
        expect(Math.abs(after.cards[i].card.height - item.card.height)).toBeLessThanOrEqual(tolerance);
    }
    expect(Math.abs(after.heading.y - before.heading.y)).toBeLessThanOrEqual(tolerance);
}

test('native report and tool loading keeps known labels and committed layout visible', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name === 'tablet', 'Desktop and phone acceptance');
    const mobile = testInfo.project.name === 'mobile';
    const auth = await createV2AuthState(browser);
    const { context, page, errors } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 },
        isMobile: mobile,
        hasTouch: mobile,
        reducedMotion: 'reduce',
    });
    let hold;
    try {
        hold = await holdLivewire(page, 'loadAnalytics');
        await page.goto(ORIGIN + '/admin/analytics', { waitUntil: 'domcontentloaded' });
        await hold.held;
        const metrics = page.locator('[data-analytics-metrics]');
        const trend = page.getByText('Xu hướng truy cập', { exact: true }).first();
        const initial = page.locator('[data-analytics-skeleton="initial"]');
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Thống kê tăng trưởng');
        await expect(metrics.locator('.shopee-admin-analytics__metric-label')).toHaveCount(7);
        await expect(metrics.getByText('Lượt xem công khai', { exact: true })).toBeVisible();
        await expect(metrics.getByText('Kỳ trước:', { exact: true }).first()).toBeVisible();
        await expect(metrics.locator('.shopee-admin-analytics__metric-value .admin-shimmer')).toHaveCount(7);
        await expect(trend).toBeVisible();
        await expect(initial).toBeVisible();
        const label = metrics.locator('.shopee-admin-analytics__metric-label').first();
        await page.evaluate(() => document.fonts.ready);
        const initialGeometry = await reportGeometry(page.locator('[data-analytics-report]'));
        const before = await label.boundingBox();
        expect((await trend.boundingBox()).y).toBeGreaterThan(before.y);
        await page.screenshot({ path: testInfo.outputPath('analytics-real-inline-loading.png') });
        await hold.complete();
        await expect(initial).toHaveCount(0);
        await expect(metrics.locator('.shopee-admin-analytics__metric-value').first()).toContainText(/\d/);
        const loadedGeometry = await reportGeometry(page.locator('[data-analytics-report]'));
        expectStableReport(initialGeometry, loadedGeometry, mobile ? 4 : 2);
        const after = await label.boundingBox();
        expect(Math.abs(before.x - after.x)).toBeLessThanOrEqual(2);
        expect(Math.abs(before.y - after.y)).toBeLessThanOrEqual(2);
        await page.screenshot({ path: testInfo.outputPath('analytics-real-loaded.png') });
        await hold.close();
        hold = await holdLivewire(page, 'preset');
        await page.locator('[data-analytics-report]').getByRole('button', { name: '30 ngày', exact: true }).click();
        await hold.held;
        await expect(page.locator('[data-analytics-skeleton="updating"]')).toBeVisible();
        const refreshingGeometry = await reportGeometry(page.locator('[data-analytics-report]'));
        expectStableReport(loadedGeometry, refreshingGeometry, mobile ? 4 : 2);
        await expect(page.locator('[data-analytics-skeleton="updating"]').getByText('Đỉnh ngày:', { exact: true })).toBeVisible();
        await hold.complete();
        await expect(page.locator('[data-analytics-skeleton="updating"]')).toBeHidden();
        await hold.close();

        await page.goto(ORIGIN + '/admin/executive-profit');
        const profit = page.locator('[data-profit-report]');
        const rangeStatus = page.getByText('Đang cập nhật — các cảnh báo và bảng đối soát hiện tại thuộc kỳ đang hiển thị.', { exact: true });
        await expect(rangeStatus).toHaveCSS('display', 'none');
        const cards = profit.locator('.admin-profit-kpis .shopee-admin-analytics__metric');
        await expect(cards.first().locator('.shopee-admin-analytics__metric-label')).toHaveText('Lợi nhuận Ròng & % Biên LN');
        const plotHeading = profit.getByText('Xu hướng tài chính theo ngày', { exact: true }).first();
        expect((await plotHeading.boundingBox()).y).toBeGreaterThan((await cards.first().boundingBox()).y);
        await page.evaluate(() => document.fonts.ready);
        const profitGeometry = await reportGeometry(profit);
        hold = await holdLivewire(page, 'preset');
        await profit.locator('button[aria-pressed="false"]').first().click();
        await hold.held;
        await expect(cards.first().locator('.shopee-admin-analytics__metric-label')).toBeVisible();
        await expect(cards.first().locator('.admin-report-value-loading').first()).toBeVisible();
        await expect(cards.first().locator('.admin-report-value-loading > span').first()).toHaveCSS('visibility', 'hidden');
        await expect(plotHeading).toBeVisible();
        expectStableReport(profitGeometry, await reportGeometry(profit), mobile ? 4 : 2);
        await expect(profit.locator('.admin-loading-overlay')).toHaveCount(0);
        await expect(rangeStatus).not.toHaveCSS('display', 'none');
        await page.screenshot({ path: testInfo.outputPath('profit-real-inline-loading.png') });
        await hold.complete();
        await expect(profit.locator('.admin-report-value-loading')).toHaveCount(0);
        await expect(rangeStatus).toHaveCSS('display', 'none');
        await expect(cards.first().locator('.shopee-admin-analytics__metric-value')).toContainText(/\d/);
        await hold.close();
        await page.screenshot({ path: testInfo.outputPath('profit-real-loaded.png') });

        await page.goto(ORIGIN + '/admin/addlivetag-tools');
        const panel = page.getByRole('tabpanel');
        const current = page.getByRole('tab', { selected: true });
        const next = page.getByRole('tab', { selected: false }).first();
        await expect(current).toBeVisible();
        const currentName = await current.innerText();
        const nextName = await next.innerText();
        const marketAdvanced = panel.locator('details.admin-tool-advanced');
        await expect(marketAdvanced).toHaveJSProperty('open', false);
        await expect(panel.getByRole('button', { name: 'Phân tích thị trường', exact: true })).toBeVisible();
        hold = await holdLivewire(page, 'setTab');
        await next.click();
        await hold.held;
        await expect(page.getByRole('tab', { selected: true })).toContainText(currentName.trim());
        await expect(panel).toBeVisible();
        await expect(panel.locator('.alt-tools-page')).toHaveAttribute('inert', /^(?:true|)$/);
        await expect(next.locator('.admin-btn-inline__label')).toHaveCSS('visibility', 'visible');
        await expect(next.locator('.admin-btn-inline__label')).toHaveCSS('opacity', '1');
        await expect(panel.locator('.admin-loading-overlay')).toHaveCount(0);
        await hold.complete();
        await expect(page.getByRole('tab', { selected: true })).toContainText(nextName.trim());
        await expect(panel.locator('.alt-tools-page')).not.toHaveAttribute('inert', /^(?:true|)$/);
        await expect(panel).toBeVisible();
        await hold.close();
        const liveAdvanced = panel.locator('details.admin-tool-advanced');
        await expect(liveAdvanced).toHaveJSProperty('open', false);
        await liveAdvanced.locator('summary').click();
        await expect(liveAdvanced).toHaveJSProperty('open', true);
        await panel.getByLabel('Giá tối thiểu (VNĐ)', { exact: true }).fill('25000');
        await page.getByRole('tab', { name: currentName.trim(), exact: true }).click();
        await expect(page.getByRole('tab', { selected: true })).toContainText(currentName.trim());
        await page.getByRole('tab', { name: nextName.trim(), exact: true }).click();
        await expect(page.getByRole('tab', { selected: true })).toContainText(nextName.trim());
        await expect(liveAdvanced).toHaveJSProperty('open', true);
        await expect(panel.getByLabel('Giá tối thiểu (VNĐ)', { exact: true })).toHaveValue('25000');

        // These tab changes only render local report/form views; no provider calls or import writes.
        await page.goto(ORIGIN + '/admin/seo-center');
        await expect(page.locator('[data-seo-initial-skeleton]')).toHaveCount(0);
        const seoPanel = page.getByRole('tabpanel');
        const seoNext = page.getByRole('tab', { selected: false }).first();
        const seoCurrent = await page.getByRole('tab', { selected: true }).innerText();
        hold = await holdLivewire(page, 'setTab');
        await seoNext.click();
        await hold.held;
        await expect(page.getByRole('tab', { selected: true })).toContainText(seoCurrent.trim());
        await expect(seoPanel.getByText('Trạng thái SEO tổng quan', { exact: true })).toBeVisible();
        await expect(page.locator('[data-seo-tab-skeleton]')).toHaveCount(0);
        await expect(seoNext.locator('.admin-btn-inline__label')).toHaveCSS('visibility', 'visible');
        await hold.complete();
        await expect(page.getByRole('tab', { selected: true })).toHaveAttribute('id', 'seo-tab-google');
        await expect(page.getByRole('tab', { selected: true })).toHaveAccessibleName('Google GSC / GA4');
        await hold.close();

        await page.goto(ORIGIN + '/admin/import-shopee-report');
        const importPanel = page.getByRole('tabpanel');
        const oldMode = await page.getByRole('tab', { selected: true }).innerText();
        hold = await holdLivewire(page, 'setImportMode');
        await page.getByRole('tab', { selected: false }).first().click();
        await hold.held;
        await expect(page.getByRole('tab', { selected: true })).toContainText(oldMode.trim());
        await expect(importPanel).toBeVisible();
        await expect(importPanel.locator('.admin-loading-overlay')).toHaveCount(0);
        await hold.complete();
        await expect(page.getByRole('tab', { selected: true })).toContainText('API');
        await hold.close();
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
        expect(errors.filter(error => error.startsWith('pageerror:'))).toEqual([]);
    } finally {
        await hold?.close();
        await context.close();
        auth.cleanup();
    }
});
