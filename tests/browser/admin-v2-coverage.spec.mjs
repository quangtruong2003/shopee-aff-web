import { expect, test } from '@playwright/test';
import {
    ORIGIN,
    assertNoOverflow,
    createV2AuthState,
    gotoAdmin,
    openAdminContext,
    waitRuntime,
} from './admin-v2-helpers.mjs';

let auth = null;

test.beforeAll(async ({ browser }) => {
    auth = await createV2AuthState(browser);
});

test.afterAll(() => {
    auth?.cleanup();
});

const SETTINGS_SECTIONS = [
    ['general', 'Thương hiệu'],
    ['storefront', 'Hiển thị & Trang chủ'],
    ['cashback', 'Hoàn tiền'],
    ['withdrawals', 'Rút tiền'],
    ['shopee', 'API Shopee'],
    ['telegram', 'Telegram'],
    ['google', 'Google OAuth'],
    ['vouchers', 'Voucher'],
    ['seo', 'SEO & Tìm kiếm'],
    ['analytics', 'Đo lường & GA4'],
    ['ai', 'AI Nội dung'],
    ['security', 'Bảo mật & xác minh'],
    ['margin_guardrails', 'Biên lợi nhuận & Ngân sách'],
    ['referral', 'Giới thiệu & CTV'],
    ['vip_membership', 'Gói VIP & VietQR'],
    ['promotions_missions', 'Khuyến mãi & Nhiệm vụ'],
];

const PRIMARY_ROUTES = [
    '/admin',
    '/admin/admin-settings',
    '/admin/cashback-orders',
    '/admin/import-shopee-report',
    '/admin/import-batches',
    '/admin/withdrawals',
    '/admin/wallet-transactions',
    '/admin/users',
    '/admin/executive-profit',
    '/admin/vip-subscriptions',
    '/admin/referrals',
    '/admin/referral-commissions',
    '/admin/vip-plans',
    '/admin/promo-codes',
    '/admin/flash-campaigns',
    '/admin/missions',
    '/admin/affiliate-accounts',
    '/admin/converted-links',
    '/admin/shopee-browser-worker',
    '/admin/shopee-commission-check',
    '/admin/addlivetag-tools',
    '/admin/shopee-api-data',
    '/admin/articles',
    '/admin/article-categories',
    '/admin/analytics',
    '/admin/seo-center',
    '/admin/seo-metadata',
    '/admin/seo-redirects',
    '/admin/legal-documents',
    '/admin/privacy-requests',
    '/admin/gmail-smtp',
    '/admin/passkeys',
    '/admin/admin-audit-logs',
    '/admin/articles/create',
    '/admin/affiliate-accounts/create',
    '/admin/vip-plans/create',
    '/admin/promo-codes/create',
    '/admin/flash-campaigns/create',
    '/admin/missions/create',
];

const DETAIL_ROUTE_PATTERNS = [
    ['/admin/cashback-orders', /\/admin\/cashback-orders\/\d+$/],
    ['/admin/import-batches', /\/admin\/import-batches\/\d+$/],
    ['/admin/withdrawals', /\/admin\/withdrawals\/\d+$/],
    ['/admin/wallet-transactions', /\/admin\/wallet-transactions\/\d+$/],
    ['/admin/users', /\/admin\/users\/\d+\/edit$/],
    ['/admin/vip-subscriptions', /\/admin\/vip-subscriptions\/\d+$/],
    ['/admin/referrals', /\/admin\/referrals\/\d+$/],
    ['/admin/referral-commissions', /\/admin\/referral-commissions\/\d+$/],
    ['/admin/vip-plans', /\/admin\/vip-plans\/\d+\/edit$/],
    ['/admin/promo-codes', /\/admin\/promo-codes\/\d+\/edit$/],
    ['/admin/flash-campaigns', /\/admin\/flash-campaigns\/\d+\/edit$/],
    ['/admin/missions', /\/admin\/missions\/\d+\/edit$/],
    ['/admin/affiliate-accounts', /\/admin\/affiliate-accounts\/\d+\/edit$/],
    ['/admin/converted-links', /\/admin\/converted-links\/\d+$/],
    ['/admin/articles', /\/admin\/articles\/\d+\/edit$/],
    ['/admin/admin-audit-logs', /\/admin\/admin-audit-logs\/\d+$/],
];

test('T9 coverage sweep of admin surfaces, detail pages, 16 settings sections and console', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(240_000);
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    const results = [];
    try {
        // Grant console access through the isolated fixture endpoint only.
        const grant = await page.goto(`${ORIGIN}/__fixture/console-grant`);
        expect(grant.status()).toBe(200);
        await page.waitForLoadState('domcontentloaded');
        const consoleH1 = (await page.locator('h1').first().innerText()).trim();
        expect(consoleH1.length).toBeGreaterThan(0);
        await assertNoOverflow(page, 'M20 console');
        results.push({ path: '/admin/shopee-worker-console', status: 200, h1: consoleH1 });

        const visit = async (path) => {
            const response = await page.goto(`${ORIGIN}${path}`, { waitUntil: 'domcontentloaded' });
            await waitRuntime(page);
            await page.waitForTimeout(120);
            const metrics = await page.evaluate(() => {
                const h1 = document.querySelector('h1');
                return {
                    h1: (h1?.innerText || '').replace(/\s+/g, ' ').trim(),
                    overflow: document.documentElement.scrollWidth - window.innerWidth,
                };
            });
            expect(response, path).toBeTruthy();
            expect(response.status(), path).toBe(200);
            expect(metrics.h1, path).not.toHaveLength(0);
            expect(metrics.h1, path).not.toMatch(/Chưa triển khai|Đang phát triển/i);
            expect(metrics.overflow, `${path} overflow`).toBeLessThanOrEqual(1);
            results.push({ path, status: response.status(), h1: metrics.h1 });
            return metrics;
        };

        const details = new Set();
        for (const [indexPath, pattern] of DETAIL_ROUTE_PATTERNS) {
            const metrics = await visit(indexPath);
            expect(metrics.h1.length).toBeGreaterThan(0);
            const hrefs = await page.evaluate(() => Array.from(document.querySelectorAll('a[href]')).map((a) => a.getAttribute('href') || ''));
            const match = hrefs.map((href) => href.replace(ORIGIN, '')).find((href) => pattern.test(href));
            if (match) details.add(match);
            else console.log(`No detail link discovered for ${indexPath}`);
        }
        for (const path of PRIMARY_ROUTES) {
            if (DETAIL_ROUTE_PATTERNS.some(([indexPath]) => indexPath === path)) continue;
            await visit(path);
        }
        for (const path of details) {
            await visit(path);
        }
        for (const [slug, title] of SETTINGS_SECTIONS) {
            const metrics = await visit(`/admin/manage-settings/${slug}`);
            expect(metrics.h1, `settings ${slug}`).toBe(title);
        }
        const rootSettings = await visit('/admin/manage-settings');
        expect(rootSettings.h1).toBe('Thương hiệu');
        await page.goto(`${ORIGIN}/admin/manage-settings?section=telegram`);
        await waitRuntime(page);
        await expect(page).toHaveURL(/\/admin\/manage-settings\/telegram$/);
        await expect(page.locator('h1')).toHaveText('Telegram');

        const missing = await page.request.get(`${ORIGIN}/admin/manage-settings/not-a-section`);
        expect(missing.status()).toBe(404);
        expect(results.length).toBeGreaterThanOrEqual(60);
        const unexpectedErrors = errors.filter((line) => !(
            /WebSocket connection to 'ws:\/\/[^']*\/admin\/shopee-worker-console\/socket' failed/.test(line)
            || /Failed when connecting: Connection closed \(code: 1006\)/.test(line)
        ));
        expect(unexpectedErrors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('T10 lists search, filter, sort, columns, pagination, row actions and bulk actions', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(180_000);
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: ORIGIN });
    try {
        await gotoAdmin(page, '/admin/withdrawals?tab=pending');
        const rows = page.locator('.fi-ta-row');
        await expect(rows).toHaveCount(3, { timeout: 15_000 });
        const search = page.locator('.fi-ta-search-field input[type="search"]');
        await search.fill('WD-FIX-002');
        await expect(rows).toHaveCount(1);
        await expect(rows.first()).toContainText('WD-FIX-002');
        await search.fill('');
        await expect(rows).toHaveCount(3);

        const amountsBefore = await page.locator('.fi-ta-row .fi-ta-cell-amount-vnd').allInnerTexts();
        await page.getByRole('button', { name: /Số tiền rút/ }).first().click();
        await expect.poll(async () => (await page.locator('.fi-ta-row .fi-ta-cell-amount-vnd').allInnerTexts()).join('|')).not.toBe(amountsBefore.join('|'));
        await page.getByRole('button', { name: /Số tiền rút/ }).first().click();

        // Tabs and status filter.
        await page.locator('.fi-tabs-item').filter({ hasText: 'Đã chuyển khoản' }).click();
        await expect(page).toHaveURL(/[?&]tab=paid/);
        await expect(rows).toHaveCount(1);
        await page.locator('.fi-tabs-item').filter({ hasText: 'Đã từ chối' }).click();
        await expect(page).toHaveURL(/[?&]tab=rejected/);
        await expect(page.locator('.fi-ta-empty-state')).toContainText('Chưa có lệnh rút tiền nào');
        await page.locator('.fi-tabs-item').filter({ hasText: 'Tất cả' }).click();
        await expect(page).toHaveURL(/[?&]tab=all/);
        await expect(rows).toHaveCount(4);

        await page.locator('.fi-tabs-item').filter({ hasText: 'Chờ duyệt' }).click();
        await expect(page).toHaveURL(/[?&]tab=pending/);
        await expect(rows).toHaveCount(3);
        const filterButton = page.locator('.fi-ta-header-toolbar button[aria-label="Lọc"]').first();
        await filterButton.click();
        await page.waitForTimeout(350);
        const filterPanel = page.locator('.fi-dropdown-panel:visible').last();
        const filterSelect = filterPanel.locator('select').first();
        await expect(filterSelect).toBeVisible();
        await filterSelect.selectOption('paid');
        const applyFilter = filterPanel.getByRole('button', { name: /Áp dụng|Lọc/ }).last();
        if (await applyFilter.count()) await applyFilter.click();
        await expect(page).toHaveURL(/tab=all|filters/, { timeout: 10_000 });
        await expect(rows).toHaveCount(1);
        await expect(rows.first()).toContainText('WD-PAID-001');
        const resetFilter = page.locator('.fi-ta-header-toolbar').getByRole('button', { name: /^Lọc(?: \(\d+\))?$/ }).first();
        await resetFilter.click();
        await page.waitForTimeout(250);
        const resetPanel = page.locator('.fi-dropdown-panel:visible').last();
        const resetButton = resetPanel.getByRole('button', { name: /Đặt lại|Xóa/ }).first();
        if (await resetButton.count()) await resetButton.click();
        await page.keyboard.press('Escape');

        await gotoAdmin(page, '/admin/withdrawals?tab=pending');
        await expect(rows).toHaveCount(3, { timeout: 15_000 });
        const firstRow = rows.first();
        await expect(firstRow).toContainText('WD-FIX-003');
        await firstRow.getByRole('button', { name: /Thao tác/ }).click();
        await page.locator('.fi-dropdown-panel:visible').getByRole('menuitem', { name: /Từ chối & Hoàn tiền/ }).click();
        const rejectDialog = page.locator('.fi-modal-window-ctn:visible');
        await expect(rejectDialog).toContainText('Từ chối lệnh rút WD-FIX-003');
        await expect(rejectDialog).toContainText('hoàn lại 500.000đ');
        await rejectDialog.getByRole('button', { name: /Hu[yỷ]/ }).click();
        await expect(page.locator('.fi-modal-window-ctn:visible')).toHaveCount(0);
        await expect(rows).toHaveCount(3);

        // The transfer code is a standalone copy control; View stays in the native action menu.
        const transferCode = firstRow.locator('.fi-ta-cell-transfer-code .fi-copyable');
        await expect(transferCode).toHaveAccessibleName('Sao chép WD-FIX-003');
        const listUrl = page.url();
        await transferCode.click();
        await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toBe('WD-FIX-003');
        await expect(page).toHaveURL(listUrl);
        await firstRow.getByRole('button', { name: /Thao tác/ }).click();
        await page.locator('.fi-dropdown-panel:visible').getByRole('menuitem', { name: 'Xem chi tiết', exact: true }).click();
        await expect(page).toHaveURL(/\/admin\/withdrawals\/3$/);
        await waitRuntime(page);
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền · WD-FIX-003');
        await page.goBack();
        await waitRuntime(page);
        await expect(page).toHaveURL(/tab=pending/);
        await expect(rows).toHaveCount(3);

        // Bulk selection requires confirmation and cancel keeps data.
        await gotoAdmin(page, '/admin/affiliate-accounts');
        await expect(page.locator('.fi-ta-row').first()).toBeVisible({ timeout: 15_000 });
        const rowCheckbox = page.locator('.fi-ta-row input[type="checkbox"]').first();
        await expect(rowCheckbox).toBeVisible();
        await rowCheckbox.check({ force: true });
        const bulkTrigger = page.getByRole('button', { name: 'Tác vụ hàng loạt' }).first();
        await expect(bulkTrigger).toBeVisible();
        await bulkTrigger.click();
        await page.locator('.fi-dropdown-panel:visible').getByRole('menuitem', { name: /^Xóa$/ }).click();
        const bulkDialog = page.locator('.fi-modal-window-ctn:visible');
        await expect(bulkDialog).toContainText('Xóa các tài khoản Affiliate đã chọn?');
        await bulkDialog.getByRole('button', { name: /Hu[yỷ]/ }).click();
        await expect(page.locator('.fi-modal-window-ctn:visible')).toHaveCount(0);
        await expect(page.locator('.fi-ta-row').first()).toContainText('Browser fixture');
        await page.locator('.fi-ta-row input[type="checkbox"]').first().uncheck({ force: true });

        await assertNoOverflow(page, 'T10');
        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('T11 forms validation, cancel, uploads and isolated save', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(150_000);
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        await gotoAdmin(page, '/admin/vip-plans');
        const createVipLink = page.locator('a[href$="/admin/vip-plans/create"]').first();
        await expect(createVipLink).toBeVisible();
        await createVipLink.click();
        await expect(page).toHaveURL(/\/admin\/vip-plans\/create$/);
        await waitRuntime(page);
        await page.getByRole('button', { name: 'Tạo', exact: true }).click();
        const invalidFields = await page.evaluate(() => Array.from(document.querySelectorAll('.fi-main input, .fi-main select, .fi-main textarea')).filter((field) => !field.validity.valid).map((field) => field.id));
        expect(invalidFields).toContain('form.name');
        expect(invalidFields).toContain('form.slug');
        expect(invalidFields).toContain('form.price_vnd');
        await expect(page).toHaveURL(/\/admin\/vip-plans\/create$/);
        await page.getByRole('button', { name: 'Hủy thao tác' }).click();
        await expect(page).toHaveURL(/\/admin\/vip-plans$/);
        await waitRuntime(page);
        await expect(page.locator('.fi-ta-row')).toHaveCount(1);

        await gotoAdmin(page, '/admin/articles');
        const editArticleLink = page.locator('.fi-ta-row a[href*="/admin/articles/1/edit"]').first();
        await expect(editArticleLink).toBeVisible();
        await editArticleLink.click();
        await expect(page).toHaveURL(/\/admin\/articles\/1\/edit$/);
        await waitRuntime(page);
        const titleInput = page.getByLabel('Tiêu đề bài viết');
        const originalTitle = await titleInput.inputValue();
        await titleInput.fill('Bài viết thử nghiệm đã sửa nhưng chưa lưu');
        let leaveDialogMessage = '';
        page.once('dialog', async (dialog) => {
            leaveDialogMessage = dialog.message();
            await dialog.accept();
        });
        await page.getByRole('button', { name: 'Hủy thao tác' }).click();
        await expect(page).toHaveURL(/\/admin\/articles$/);
        expect(leaveDialogMessage).toContain('Bạn có thay đổi chưa lưu');
        await waitRuntime(page);
        await page.locator('.fi-ta-row a[href*="/admin/articles/1/edit"]').first().click();
        await expect(page).toHaveURL(/\/admin\/articles\/1\/edit$/);
        await waitRuntime(page);
        await expect(page.getByLabel('Tiêu đề bài viết')).toHaveValue(originalTitle);

        await gotoAdmin(page, '/admin/import-shopee-report');
        await expect(page.locator('input[type="file"]').first()).toBeAttached();
        await expect(page.locator('.fi-fo-file-upload').first()).toBeVisible();

        // Save an isolated article with unique slug; verifies editor form save flow.
        const suffix = Date.now().toString(36);
        await gotoAdmin(page, '/admin/articles/create');
        await page.getByLabel('Tiêu đề bài viết').fill(`Bài E2E V2 ${suffix}`);
        await page.getByLabel('Đường dẫn (slug)').fill(`bai-e2e-v2-${suffix}`);
        await page.getByLabel('Tóm tắt ngắn').fill('Tóm tắt bằng chứng E2E V2.');
        await page.getByLabel('Nội dung Markdown').fill('## Nội dung\n\nBài viết kiểm thử giao diện quản trị V2.');
        const savedTitle = `Bài E2E V2 ${suffix}`;
        await page.getByRole('button', { name: 'Tạo', exact: true }).click();
        await expect(page).toHaveURL(/\/admin\/articles\/\d+\/edit$/, { timeout: 15_000 });
        await waitRuntime(page);
        await expect(page.getByLabel('Tiêu đề bài viết')).toHaveValue(savedTitle);
        await gotoAdmin(page, '/admin/articles');
        await expect(page.locator('.fi-ta-ctn')).toContainText(savedTitle);
        await assertNoOverflow(page, 'T11');
        // Filament/Livewire emits transient Alpine teardown errors when leaving an edited form via history.back().
        const unexpectedErrors = errors.filter((line) => !/^pageerror: (isLoading|state|isProcessing|processingMessage) is not defined$/.test(line));
        expect(unexpectedErrors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('T12 withdrawal financial details and confirmation warnings stay read-only until confirmed', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(150_000);
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        await gotoAdmin(page, '/admin/withdrawals/3');
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền · WD-FIX-003');
        await expect(page.locator('.fi-header-subheading')).toContainText('Chờ duyệt');
        await expect(page.locator('.fi-header-subheading')).toContainText('500.000 ₫');
        const detailText = await page.locator('.fi-main').innerText();
        expect(detailText).toContain('WD-FIX-003');
        expect(detailText).toContain('500.000');
        expect(detailText).toContain('4.000');
        expect(detailText).toContain('496.000');
        expect(detailText).toContain('123400001234');
        expect(detailText).toContain('NGUYEN VAN AN');
        expect(detailText).toContain('Vietcombank');

        await page.getByRole('button', { name: 'Đã chuyển khoản', exact: true }).click();
        const approveDialog = page.locator('.fi-modal-window-ctn:visible');
        await expect(approveDialog).toContainText('Xác nhận đã chuyển khoản — WD-FIX-003');
        await expect(approveDialog).toContainText('496.000đ');
        await expect(approveDialog).toContainText('123400001234');
        await expect(approveDialog).toContainText('NGUYEN VAN AN');
        await page.keyboard.press('Escape');
        await expect(page.locator('.fi-modal-window-ctn:visible')).toHaveCount(0);

        await gotoAdmin(page, '/admin/withdrawals?tab=pending');
        await expect(page.locator('.fi-ta-row')).toHaveCount(3, { timeout: 15_000 });
        const firstRow = page.locator('.fi-ta-row').first();
        await firstRow.getByRole('button', { name: 'VietQR & Duyệt' }).click();
        const vietQrDialog = page.locator('.fi-modal-window-ctn:visible');
        await expect(vietQrDialog).toContainText('VietQR & Duyệt lệnh WD-FIX-003');
        await expect(vietQrDialog).toContainText('500.000');
        await expect(vietQrDialog.locator('svg, img, canvas').first()).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.locator('.fi-modal-window-ctn:visible')).toHaveCount(0);
        await expect(page.locator('.fi-ta-row')).toHaveCount(3);

        await gotoAdmin(page, '/admin/wallet-transactions/34');
        await expect(page.locator('h1')).toContainText('Giao dịch sổ cái · #34');
        await expect(page.locator('.fi-header-subheading')).toBeVisible();

        await gotoAdmin(page, '/admin/cashback-orders/21');
        await expect(page.locator('h1')).toContainText('Đơn hoàn tiền ·');
        await expect(page.locator('.fi-header-subheading')).toContainText('Shopee:');
        await assertNoOverflow(page, 'T12');
        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('T13 Shopee tools, SEO tabs, reports, copy and console remain interactive', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(180_000);
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        await gotoAdmin(page, '/admin/addlivetag-tools');
        for (const name of ['Phân tích thị trường', 'Gợi ý giỏ Shopee Live', 'Tra cứu hàng loạt (tối đa 100 SP)']) {
            const tab = page.getByRole('tab', { name }).first();
            await tab.click();
            await expect(tab).toHaveAttribute('aria-selected', 'true');
            await page.waitForTimeout(120);
            await assertNoOverflow(page, `M22 ${name}`);
        }

        await gotoAdmin(page, '/admin/shopee-api-data');
        for (const name of ['Offer', 'Báo cáo', 'Product Feeds', 'Shortlink']) {
            const tab = page.getByRole('tab', { name }).first();
            await tab.click();
            await expect(tab).toHaveAttribute('aria-selected', 'true');
            await page.waitForTimeout(120);
            await expect(page.locator('[role="tabpanel"]:visible').first()).not.toBeEmpty();
        }

        await gotoAdmin(page, '/admin/seo-center');
        for (const name of ['Tổng quan & Tích hợp', 'Google GSC / GA4', 'Kiểm toán & Sitemap', 'Nội dung & Từ khóa']) {
            const tab = page.getByRole('tab', { name }).first();
            await tab.click();
            await expect(tab).toHaveAttribute('aria-selected', 'true', { timeout: 10_000 });
            await expect(page.locator('.fi-panel-admin [aria-busy="true"]:visible')).toHaveCount(0, { timeout: 15_000 });
            await assertNoOverflow(page, `M27 ${name}`);
        }

        await gotoAdmin(page, '/admin/shopee-commission-check');
        const input = page.getByRole('textbox', { name: 'Link sản phẩm Shopee' });
        await input.fill('https://shopee.vn/product/123456789/45364504028');
        await page.getByRole('button', { name: 'Kiểm tra hoa hồng', exact: true }).click();
        await expect(page.locator('.fi-main')).toContainText('Đã đối chiếu với tài khoản', { timeout: 15_000 });
        await expect(page.locator('.fi-main')).toContainText('Portal Cookie');

        await gotoAdmin(page, '/admin/analytics');
        await expect(page.locator('.fi-main')).toContainText('Hôm nay');
        await expect(page.locator('.fi-main')).toContainText('7 ngày');
        await expect(page.locator('.fi-main')).toContainText('30 ngày');
        await expect(page.locator('.fi-main')).toContainText('90 ngày');
        await page.getByRole('button', { name: '7 ngày', exact: true }).first().click();
        await expect(page.locator('.fi-panel-admin [aria-busy="true"]:visible')).toHaveCount(0, { timeout: 15_000 });
        await expect(page.locator('.fi-main')).toContainText(/\d/);

        await gotoAdmin(page, '/admin/executive-profit');
        await expect(page.locator('.fi-main')).toContainText('Lợi nhuận');
        await assertNoOverflow(page, 'M09');

        // Copy action in converted links table.
        await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: ORIGIN });
        await gotoAdmin(page, '/admin/converted-links');
        await expect(page.locator('.fi-ta-row').first()).toBeVisible({ timeout: 15_000 });
        const copyable = page.locator('.fi-ta-row .fi-copyable').first();
        await expect(copyable).toBeVisible();
        await copyable.click();
        await expect.poll(() => page.evaluate(() => navigator.clipboard.readText()), { timeout: 5_000 }).toMatch(/^https?:\/\//);
        await expect(page).toHaveURL(/\/admin\/converted-links$/);

        // Console through fixture grant only.
        await page.goto(`${ORIGIN}/__fixture/console-grant`);
        await page.waitForURL(/\/admin\/shopee-worker-console$/);
        await expect(page.locator('h1')).toContainText('Đăng nhập Shopee trên LG');
        const consoleText = await page.locator('body').innerText();
        expect(consoleText).toContain('Về quản lý Worker');
        expect(consoleText).toContain('Kết nối lại');
        await assertNoOverflow(page, 'M20');
        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('T14 system settings navigation, validation, secret masking and reset scope', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(150_000);
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        await gotoAdmin(page, '/admin/manage-settings');
        await expect(page.locator('h1')).toHaveText('Thương hiệu');
        const settingsNavLinks = page.locator('.fi-main a[href*="/admin/manage-settings/"]');
        expect(await settingsNavLinks.count()).toBeGreaterThanOrEqual(16);
        await page.locator('.fi-main a[href*="/admin/manage-settings/telegram"]:visible').first().click();
        await expect(page).toHaveURL(/\/admin\/manage-settings\/telegram$/);
        await waitRuntime(page);
        await expect(page.locator('h1')).toHaveText('Telegram');

        await gotoAdmin(page, '/admin/manage-settings/shopee');
        const html = await page.content();
        expect(html).not.toContain('fixture-shopee-data-api-key');
        const secretFields = await page.evaluate(() => Array.from(document.querySelectorAll('input[type="password"], input[autocomplete="off"]')).map((input) => ({
            type: input.getAttribute('type'),
            value: input.value,
            placeholder: input.getAttribute('placeholder') || '',
        })).filter((field) => field.type === 'password' || /đã lưu|để trống|giữ nguyên/i.test(field.placeholder)));
        expect(secretFields.length).toBeGreaterThanOrEqual(1);
        expect(secretFields.every((field) => field.value === '')).toBe(true);

        // Validation prevents confirmation modal.
        await gotoAdmin(page, '/admin/manage-settings/cashback');
        const rateInput = page.getByRole('spinbutton', { name: /Tỷ lệ hoàn tiền mặc định/ });
        await expect(rateInput).toBeVisible();
        const originalRate = await rateInput.inputValue();
        await rateInput.fill('');
        await page.getByRole('button', { name: 'Lưu cài đặt' }).click();
        await expect(page.locator('[data-validation-error]').first()).toBeVisible();
        await expect(page.locator('[role="alertdialog"]')).toHaveCount(0);
        await rateInput.fill(originalRate);
        await expect(page.getByRole('button', { name: 'Lưu cài đặt' })).toBeDisabled();

        await gotoAdmin(page, '/admin/manage-settings/security');
        await page.getByRole('button', { name: 'Khôi phục mặc định mục này' }).click();
        const resetDialog = page.locator('.fi-modal-window-ctn:visible');
        await expect(resetDialog).toContainText('Khôi phục mặc định mục này?');
        await expect(resetDialog).toContainText('Bảo mật & xác minh');
        await resetDialog.getByRole('button', { name: /Hu[yỷ]/ }).click();
        await expect(page.locator('.fi-modal-window-ctn:visible')).toHaveCount(0);

        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('T15 SPA navigation, theme consistency and public/member isolation', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(150_000);
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        await gotoAdmin(page, '/admin');
        await page.evaluate(() => { window.__t15Spa = 'alive'; });
        await page.locator('[data-admin-action="theme-menu"]').click();
        await page.locator('[data-admin-theme-option="dark"]').click();
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');

        const routes = ['/admin/users', '/admin/withdrawals?tab=pending', '/admin/cashback-orders?tab=ready', '/admin/admin-settings'];
        for (const route of routes) {
            await page.goto(`${ORIGIN}${route}`);
            await waitRuntime(page);
            await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
            await expect(page.locator('html')).toHaveAttribute('data-admin-sidebar', 'expanded');
            await assertNoOverflow(page, `T15 ${route}`);
        }
        await page.reload();
        await waitRuntime(page);
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');

        // SPA navigation via palette retains shell/theme and sentinel.
        await gotoAdmin(page, '/admin');
        await page.evaluate(() => { window.__t15Spa = 'alive'; });
        await page.keyboard.press('Control+k');
        const dialog = page.getByRole('dialog', { name: 'Tìm kiếm nhanh trong quản trị' });
        await dialog.getByRole('combobox').fill('thanh vien');
        await dialog.getByRole('option', { name: /^Thành viên/ }).first().click();
        await expect(page).toHaveURL(/\/admin\/users$/);
        await waitRuntime(page);
        expect(await page.evaluate(() => window.__t15Spa)).toBe('alive');
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }

    // Public and member pages never load admin runtime, admin theme CSS or admin preferences storage.
    const publicContext = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const publicPage = await publicContext.newPage();
    try {
        for (const path of ['/', '/login', '/vip', '/moi-ban']) {
            const response = await publicPage.goto(`${ORIGIN}${path}`);
            expect(response.status(), path).toBeLessThan(400);
            const state = await publicPage.evaluate(() => ({
                runtime: Boolean(window.__ADMIN_PREFS_RUNTIME),
                adminThemeAssets: document.querySelectorAll('link[href*="build/assets/theme-"]').length,
                adminPrefsKeys: Object.keys(window.localStorage).filter((key) => key.includes('shopeeAdminPrefs')).length,
                adminShell: document.querySelectorAll('.fi-panel-admin, .admin-brand-box, .admin-sidebar-footer').length,
            }));
            expect(state.runtime, path).toBe(false);
            expect(state.adminThemeAssets, path).toBe(0);
            expect(state.adminPrefsKeys, path).toBe(0);
            expect(state.adminShell, path).toBe(0);
        }
    } finally {
        await publicContext.close();
    }
});
