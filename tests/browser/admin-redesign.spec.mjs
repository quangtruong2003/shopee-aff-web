import { expect, test } from '@playwright/test';

const FIXTURE_PASSWORD = 'browser-fixture-123';
const cachedAdminCookies = new Map();

test.skip(process.env.ADMIN_REDESIGN_FIXTURE !== '1', 'Set ADMIN_REDESIGN_FIXTURE=1 to run the rich admin redesign acceptance suite.');

test.use({ permissions: ['clipboard-read', 'clipboard-write'] });

async function signInAdmin(page, origin, email, projectName) {
    const adminUrl = (path = '') => new URL('/admin' + path, origin).href;
    const cachedCookies = cachedAdminCookies.get(projectName);
    if (cachedCookies) {
        await page.context().addCookies(cachedCookies);
        await page.goto(adminUrl(''));
        await expect(page.getByRole('heading', { name: 'Tổng quan vận hành', exact: true, level: 1 })).toBeVisible();
        const cachedNudge = page.locator('.fi-no-notification', { hasText: 'passkey' });
        if (await cachedNudge.isVisible().catch(() => false)) {
            await cachedNudge.getByRole('button', { name: 'Đóng thông báo' }).click();
        }
        return;
    }
    await page.goto(adminUrl('/login'));
    await page.getByLabel('Email quản trị').fill(email);
    await page.getByRole('button', { name: 'Tiếp tục' }).click();
    const passwordInput = page.locator('input[autocomplete=current-password]');
    await expect(passwordInput).toBeVisible();
    await passwordInput.fill(FIXTURE_PASSWORD);
    const submitLogin = page.getByRole('button', { name: 'Đăng nhập', exact: true });
    await submitLogin.click();
    const rateLimitAlert = page.locator('.fi-no-notification', { hasText: 'Quá nhiều lần đăng nhập' });
    const loginOutcome = await Promise.race([
        page.waitForURL(adminUrl(''), { timeout: 10_000 }).then(() => 'ok'),
        rateLimitAlert.waitFor({ state: 'visible', timeout: 10_000 }).then(() => 'throttled'),
    ]);
    if (loginOutcome === 'throttled') {
        const alertText = (await rateLimitAlert.textContent()) || '';
        const match = alertText.match(/(\d+)\s*giây/i);
        const waitSeconds = Math.min(Math.max(Number(match?.[1] || 10), 1), 65);
        await page.waitForTimeout((waitSeconds + 1) * 1000);
        await submitLogin.click();
    }
    await expect(page).toHaveURL(adminUrl(''));
    await expect(page.getByRole('heading', { name: 'Tổng quan vận hành', exact: true, level: 1 })).toBeVisible();
    const nudge = page.locator('.fi-no-notification', { hasText: 'passkey' });
    if (await nudge.isVisible().catch(() => false)) {
        await nudge.getByRole('button', { name: 'Đóng thông báo' }).click();
    }
    cachedAdminCookies.set(projectName, await page.context().cookies());
}

async function assertNoDocumentOverflow(page, label) {
    const metrics = await page.evaluate(() => ({
        documentWidth: document.documentElement.scrollWidth,
        viewportWidth: document.documentElement.clientWidth,
    }));
    expect(metrics.documentWidth, `${label} horizontal overflow`).toBeLessThanOrEqual(metrics.viewportWidth + 1);
}

async function assertActionsInViewport(page, label) {
    const offscreen = await page.evaluate(() => {
        const viewportWidth = document.documentElement.clientWidth;
        return [...document.querySelectorAll('main .fi-ta-actions button, main .fi-ta-actions a')]
            .filter((el) => {
                const box = el.getBoundingClientRect();
                return box.width > 0 && box.height > 0 && (box.right > viewportWidth + 1 || box.left < -1);
            })
            .map((el) => (el.textContent || '').trim().slice(0, 24));
    });
    expect(offscreen, `${label} actions outside viewport`).toEqual([]);
}

test('T1 dashboard queue-first, units, exact filtered links and SPA return', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(120_000);
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    const isMobile = testInfo.project.name === 'mobile';
    await page.setViewportSize(isMobile ? { width: 390, height: 844 } : { width: 1366, height: 820 });
    await signInAdmin(page, origin, `browser-admin-${testInfo.project.name}@example.test`, testInfo.project.name);

    const queue = page.locator('.admin-queue').first();
    const money = page.locator('.admin-operations__money');
    await expect(queue.getByRole('heading', { name: 'Cần xử lý', exact: true })).toBeVisible();
    if (!isMobile) {
        const queueBox = await queue.boundingBox();
        const moneyBox = await money.boundingBox();
        expect(queueBox.y, 'queue must render before money section').toBeLessThan(moneyBox.y);
    } else {
        const firstQueueItem = queue.locator('.admin-queue__item').first();
        await expect(firstQueueItem).toBeVisible();
        expect((await firstQueueItem.boundingBox()).y).toBeLessThan(844);
    }

    const items = queue.locator('.admin-queue__item');
    const withdrawalItem = items.filter({ hasText: 'Lệnh rút chờ duyệt' }).first();
    await expect(withdrawalItem).toContainText(/\d+\s*lệnh/);
    await expect(withdrawalItem).toHaveAttribute('href', /tab=pending/);
    const readyItem = items.filter({ hasText: 'Chờ xác nhận hoa hồng' }).first();
    await expect(readyItem).toContainText(/\d+\s*nhóm/);
    await expect(readyItem).toHaveAttribute('href', /tab=ready/);
    const privacyItem = items.filter({ hasText: 'Yêu cầu dữ liệu đang mở' }).first();
    await expect(privacyItem).toContainText(/\d+\s*yêu cầu/);
    await expect(privacyItem).toHaveAttribute('href', /tab=open/);
    const clawbackItem = items.filter({ hasText: 'Đơn có truy thu' }).first();
    await expect(clawbackItem).toHaveAttribute('href', /tab=clawback/);
    await expect(queue.locator('.admin-queue__risk')).toContainText(/quá hạn phản hồi/);

    if (!isMobile) {
        const monetization = page.locator('.admin-queue--secondary');
        await expect(monetization.getByRole('heading', { name: 'Kiểm duyệt Giới thiệu & VIP', exact: true })).toBeVisible();
        const referralItem = monetization.locator('.admin-queue__item').filter({ hasText: 'Hồ sơ giới thiệu gắn cờ' }).first();
        await expect(referralItem).toHaveAttribute('href', /needs_review/);
        const vipItem = monetization.locator('.admin-queue__item').filter({ hasText: 'Đơn VIP VietQR chờ xác nhận' }).first();
        await expect(vipItem).toHaveAttribute('href', /payment_method%5D%5Bvalue%5D=vietqr|payment_method\]\[value\]=vietqr/);
    }

    await page.evaluate(() => { window.__redesignSpaSentinel = 'alive'; });
    await withdrawalItem.click();
    await expect(page).toHaveURL(/\/admin\/withdrawals(\?.*)?$/);
    await expect(page.getByRole('heading', { name: /Lệnh rút tiền/i, level: 1 })).toBeVisible();
    await page.goBack();
    await expect(page.getByRole('heading', { name: 'Tổng quan vận hành', exact: true, level: 1 })).toBeVisible();
    expect(await page.evaluate(() => window.__redesignSpaSentinel)).toBe('alive');
    await assertNoDocumentOverflow(page, `${testInfo.project.name} dashboard`);
});

test('T2 cashback orders: 3 owner groups / 6 rows, palette row targets, detail scope and image fallback', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(150_000);
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    const isMobile = testInfo.project.name === 'mobile';
    await page.setViewportSize(isMobile ? { width: 390, height: 844 } : { width: 1366, height: 820 });
    await signInAdmin(page, origin, `browser-admin-${testInfo.project.name}@example.test`, testInfo.project.name);
    await page.route('**/redesign3.jpg', (route) => route.fulfill({
        status: 200,
        contentType: 'image/svg+xml',
        body: '<svg xmlns="http://www.w3.org/2000/svg" width="56" height="56"><rect width="56" height="56" fill="#ee4d2d"/></svg>',
    }));

    // Command palette distinguishes every product row of the shared order code.
    await page.getByRole('button', { name: 'Tìm kiếm nhanh' }).click();
    const dialog = page.getByRole('dialog', { name: 'Tìm kiếm nhanh trong quản trị' });
    const searchBox = dialog.getByRole('combobox');
    await searchBox.fill('ORD-MIX-123');
    const options = dialog.getByRole('option');
    await expect(options.filter({ hasText: 'dòng #' })).toHaveCount(6);
    await expect(dialog.locator('#admin-command-results')).toContainText('Nguyễn Thị Phương Anh');
    await expect(dialog.locator('#admin-command-results')).toContainText('Trần Minh Quân');
    await expect(dialog.locator('#admin-command-results')).toContainText('Lê Hoàng Long');
    await expect(dialog.locator('#admin-command-results')).toContainText('SP #45364504028');

    // Diacritic-insensitive navigation and member search.
    await searchBox.fill('don hoan tien');
    await expect(options.filter({ hasText: 'Đơn hoàn tiền' }).first()).toBeVisible();
    await searchBox.fill('nguyen thi phuong anh');
    await expect(options.filter({ hasText: 'Nguyễn Thị Phương Anh' }).first()).toBeVisible();

    // Open the row for owner 2 (broken image row group) directly from quick search.
    await searchBox.fill('ORD-MIX-123');
    const target = options.filter({ hasText: 'Trần Minh Quân' }).filter({ hasText: 'dòng #' }).first();
    await expect(target).toBeVisible();
    await target.click();
    await expect(page).toHaveURL(/\/admin\/cashback-orders\/\d+$/);
    await expect(page.getByText('Nhóm đơn theo chủ sở hữu + mã đơn')).toBeVisible();
    await expect(page.getByText(/^2 sản phẩm$/).first()).toBeVisible();
    await expect(page.getByText('Dòng đang xem', { exact: true }).first()).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Sản phẩm trong đơn (nhóm)', exact: true })).toBeVisible();
    await expect(page.getByText('Dòng đang xem — Thông tin Shopee', { exact: true })).toBeVisible();
    await expect(page.getByText(/Tổng tiền hoàn cả nhóm/)).toBeVisible();
    await expect(page.locator('.cashback-order-group-items')).toContainText('Nồi chiên không dầu 5 lít có bảng điều khiển số');
    await expect(page.locator('.cashback-order-group-items')).toContainText('Áo thun cotton form rộng unisex');

    // The broken image must switch to its fallback while the alternate row keeps its image.
    const brokenImage = page.locator('.cashback-order-group-item__thumb img[src*="missing-redesign"]');
    await expect(brokenImage).toBeHidden();
    await expect(page.locator('.cashback-order-group-item__thumb-fallback:visible').first()).toBeVisible();
    await expect(page.locator('.cashback-order-group-item__thumb img[src*="redesign3"]').first()).toBeVisible();
    await assertNoDocumentOverflow(page, `${testInfo.project.name} order detail`);

    // Grouped list: 3 groups for the shared code, each with owner + 2 products.
    await page.goto(new URL('/admin/cashback-orders', origin).href, { waitUntil: 'networkidle' });
    const search = page.locator('.fi-ta-search-field input[type="search"]');
    await search.fill('ORD-MIX-123');
    await expect(page.locator('.fi-ta-empty-state')).toHaveCount(0);
    const rows = page.locator('.fi-ta-row');
    await expect(rows).toHaveCount(3);
    await expect(rows.filter({ hasText: 'Nguyễn Thị Phương Anh' })).toHaveCount(1);
    await expect(rows.filter({ hasText: 'Trần Minh Quân' })).toHaveCount(1);
    await expect(rows.filter({ hasText: 'Lê Hoàng Long' })).toHaveCount(1);
    await expect(rows.filter({ hasText: '2 sản phẩm' })).toHaveCount(3);
    await expect(page.getByRole('button', { name: /^Tất cả/ }).first().locator('.fi-badge')).toContainText('nhóm');
    await assertNoDocumentOverflow(page, `${testInfo.project.name} orders list`);
    if (!isMobile) {
        await assertActionsInViewport(page, `${testInfo.project.name} orders list`);
    }
});

test('T3 withdrawals: decision data before action at 390/820/1366, detail facts, modal confirmation and copy failure', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(150_000);
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    const isMobile = testInfo.project.name === 'mobile';
    await page.setViewportSize(isMobile ? { width: 390, height: 844 } : { width: 1366, height: 820 });
    await signInAdmin(page, origin, `browser-admin-${testInfo.project.name}@example.test`, testInfo.project.name);

    const listUrl = new URL('/admin/withdrawals', origin).href;
    await page.goto(listUrl, { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { name: /Lệnh rút tiền/i, level: 1 })).toBeVisible();
    await expect(page.getByRole('button', { name: /^Chờ duyệt/ }).first().locator('.fi-badge')).toContainText('lệnh');
    await assertNoDocumentOverflow(page, `${testInfo.project.name} withdrawals`);

    const firstRow = page.locator('.fi-ta-row').first();
    await expect(firstRow).toContainText('SBW-RED0003');
    await expect(firstRow).toContainText('245.000đ');
    await expect(firstRow).toContainText('Chờ duyệt');
    await expect(firstRow).not.toContainText('5566778899');

    if (isMobile) {
        const positions = await firstRow.evaluate((row) => {
            const text = (selector) => {
                const el = row.querySelector(selector);
                return el ? el.getBoundingClientRect().top : null;
            };
            return {
                code: text('.fi-ta-cell:nth-child(1)'),
                member: text('.fi-ta-cell:nth-child(2)'),
                amount: text('.fi-ta-cell:nth-child(3)'),
                status: text('.fi-ta-cell:nth-child(4)'),
                action: text('.fi-ta-actions'),
            };
        });
        expect(positions.code).toBeLessThan(positions.member);
        expect(positions.member).toBeLessThan(positions.amount);
        expect(positions.amount).toBeLessThan(positions.status);
        expect(positions.status).toBeLessThan(positions.action);
        const actionButton = firstRow.locator('.fi-ta-actions button').first();
        const box = await actionButton.boundingBox();
        expect(box.height).toBeGreaterThanOrEqual(44);
    } else {
        await assertActionsInViewport(page, `${testInfo.project.name} withdrawals`);
    }

    if (testInfo.project.name === 'tablet') {
        await page.setViewportSize({ width: 820, height: 1024 });
        await page.waitForTimeout(500);
        await assertNoDocumentOverflow(page, 'tablet withdrawals');
        await assertActionsInViewport(page, 'tablet withdrawals');
    }

    // Open the first pending withdrawal detail.
    await firstRow.locator('a[href*="/admin/withdrawals/"]').first().click();
    await expect(page).toHaveURL(/\/admin\/withdrawals\/\d+$/);
    await expect(page.getByRole('heading', { name: 'Kiểm tra trước khi chuyển', exact: true })).toBeVisible();
    await expect(page.locator('main')).toContainText('Thành viên');
    await expect(page.locator('main')).toContainText('Lê Hoàng Long');
    await expect(page.locator('main')).toContainText('250.000đ');
    await expect(page.locator('main')).toContainText('5.000đ');
    await expect(page.locator('main')).toContainText('245.000đ');
    await expect(page.locator('main')).toContainText('5566778899');
    await expect(page.locator('main')).toContainText('LE HOANG LONG TEN RAT DAI');
    await expect(page.locator('main')).toContainText('SBW-RED0003');
    const approve = page.getByRole('button', { name: 'Đánh dấu đã chuyển' }).first();
    await expect(approve).toBeVisible();
    await expect(page.getByRole('button', { name: 'Từ chối & Hoàn tiền' })).toBeVisible();

    // Per-field copy succeeds visibly, then a denied clipboard still shows a visible fallback message.
    await page.getByRole('button', { name: 'Sao chép số tài khoản' }).click();
    await expect(page.locator('.shopee-vietqr__copy-status')).toContainText('Đã sao chép số tài khoản');
    await page.evaluate(() => {
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText: () => Promise.reject(new Error('denied')) },
        });
        Object.defineProperty(document, 'execCommand', { value: () => false, configurable: true });
    });
    await page.getByRole('button', { name: 'Sao chép số tài khoản' }).click();
    await expect(page.locator('.shopee-vietqr__copy-status')).toContainText('Không thể tự sao chép số tài khoản');

    // Open the mark-transferred modal; no mutation without confirmation.
    await approve.click();
    const modal = page.locator('.fi-modal-window').filter({ hasText: 'Đánh dấu đã chuyển' });
    await expect(modal).toBeVisible();
    await expect(modal).toContainText('bên ngoài ngân hàng');
    await expect(modal).toContainText('không tự chuyển tiền');
    await expect(modal.getByRole('button', { name: 'Xác nhận đã chuyển' })).toBeVisible();
    await expect(modal.getByRole('button', { name: /Hủy|Đóng/ }).first()).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(modal).toBeHidden();
    await expect(page.locator('main')).toContainText('Chờ duyệt');
});

test('T4 import chooses the source first and keeps sync context secondary', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(90_000);
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    await page.setViewportSize(testInfo.project.name === 'mobile' ? { width: 390, height: 844 } : { width: 1366, height: 820 });
    await signInAdmin(page, origin, `browser-admin-${testInfo.project.name}@example.test`, testInfo.project.name);
    await page.goto(new URL('/admin/import-shopee-report', origin).href, { waitUntil: 'networkidle' });

    const sourceBox = await page.locator('.shopee-admin-import__source-head').boundingBox();
    const tabsBox = await page.locator('.shopee-admin-import__mode-tabs').boundingBox();
    const telemetryBox = await page.locator('.shopee-admin-import__context').boundingBox();
    expect(sourceBox.y).toBeLessThan(tabsBox.y);
    expect(tabsBox.y).toBeLessThan(telemetryBox.y);
    await expect(page.getByRole('heading', { name: 'Chọn nguồn dữ liệu đơn hàng', exact: true })).toBeVisible();
    await expect(page.getByRole('tab', { name: 'Cách 1 · Tải file báo cáo (CSV / XLSX)' })).toHaveAttribute('aria-selected', 'true');

    await page.getByRole('tab', { name: 'Cách 2 · Đồng bộ tự động từ API' }).click();
    await expect(page).toHaveURL(/mode=api/);
    await expect(page.getByRole('heading', { name: 'Chọn nguồn dữ liệu đơn hàng', exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Chọn nguồn dữ liệu đơn hàng', exact: true })).toBeInViewport();
    await assertNoDocumentOverflow(page, `${testInfo.project.name} import`);
});

test('T5 settings: direct links, no repeated title, sticky bar never covers the last field, invalid collapsed group opens and receives focus', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(120_000);
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    await page.setViewportSize(testInfo.project.name === 'mobile' ? { width: 390, height: 844 } : { width: 1366, height: 820 });
    await signInAdmin(page, origin, `browser-admin-${testInfo.project.name}@example.test`, testInfo.project.name);

    await page.goto(new URL('/admin/manage-settings/general', origin).href, { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { name: 'Thương hiệu', exact: true, level: 1 })).toBeVisible();
    await expect(page.locator('.fi-breadcrumbs')).toContainText('Cài đặt hệ thống');
    await expect(page.locator('.fi-breadcrumbs')).not.toContainText('Thương hiệu');

    // Narrow-screen picker / direct section links stay available.
    if (testInfo.project.name === 'mobile') {
        await page.getByRole('button', { name: 'Thương hiệu', exact: true }).first().click();
        await expect(page.getByRole('menuitem', { name: 'API Shopee', exact: true })).toBeVisible();
        await page.keyboard.press('Escape');
    } else {
        await expect(page.locator('.fi-page-sub-navigation-sidebar a[href$="/admin/manage-settings/shopee"]').first()).toBeVisible();
    }

    // Sticky save bar must not cover the last field/actions at desktop.
    if (testInfo.project.name !== 'mobile') {
        await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
        const bar = page.locator('.shopee-admin-settings__actions');
        const lastField = page.getByLabel('Số Zalo hỗ trợ');
        const barBox = await bar.boundingBox();
        const fieldBox = await lastField.boundingBox();
        expect(fieldBox.y + fieldBox.height).toBeLessThanOrEqual(barBox.y + 1);
    }

    // Unsaved state is visible while editing.
    await page.getByLabel('Tên thương hiệu').fill('Thương hiệu thử nghiệm');
    await expect(page.getByText('Có thay đổi chưa lưu', { exact: true })).toBeVisible();

    // Invalid URL inside a collapsed group opens the group and focuses the first invalid control.
    await page.goto(new URL('/admin/manage-settings/shopee', origin).href, { waitUntil: 'networkidle' });
    const advancedSection = page.locator('.fi-section').filter({ hasText: 'Endpoint nâng cao, Thời gian chờ & Bộ nhớ đệm' }).first();
    const advancedToggle = advancedSection.locator('.fi-section-collapse-btn').first();
    await expect(advancedToggle).toBeVisible();
    const collapsedInitially = await advancedToggle.getAttribute('aria-expanded');
    if (collapsedInitially !== 'true') {
        await advancedToggle.click();
    }
    const urlInput = page.getByLabel('URL Product Data API (tùy chọn)');
    await urlInput.fill('khong-phai-url');
    // Collapse it again before saving so the validation must reopen it.
    await advancedToggle.click();
    await expect(advancedToggle).toHaveAttribute('aria-expanded', 'false');
    await page.getByRole('button', { name: 'Lưu cài đặt' }).click();
    await expect(page.locator('[data-validation-error]').first()).toBeVisible();
    await expect(advancedToggle).toHaveAttribute('aria-expanded', 'true');
    await expect(urlInput).toHaveAttribute('aria-invalid', 'true');
    await expect(urlInput).toBeFocused();
    await expect(page.getByRole('alertdialog', { name: 'Xác nhận thao tác quản trị' })).toHaveCount(0);
    await assertNoDocumentOverflow(page, `${testInfo.project.name} settings`);
});

test('T7/T8 worker, reports, audit, and all admin routes stay within 820 and 390 viewports', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(180_000);
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    const isMobile = testInfo.project.name === 'mobile';
    await page.setViewportSize(isMobile ? { width: 390, height: 844 } : { width: 1366, height: 820 });
    await signInAdmin(page, origin, `browser-admin-${testInfo.project.name}@example.test`, testInfo.project.name);

    // Worker: responsive, endpoint explanation collapsed, no false "VPS 24/7" claim.
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(new URL('/admin/shopee-browser-worker', origin).href, { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { name: 'Shopee Browser Worker', exact: true, level: 1 })).toBeVisible();
    await expect(page.getByText('Chế độ link nội bộ, không cần worker')).toBeVisible();
    await expect(page.getByText('VPS 24/7 đang hoạt động')).toHaveCount(0);
    const details = page.locator('.shopee-worker details').filter({ hasText: 'Endpoint API tạo Short Link & Bearer Token' });
    await expect(details).not.toHaveAttribute('open', '');
    const workerOverflow = await page.evaluate(() => {
        const viewportWidth = document.documentElement.clientWidth;
        return [...document.querySelectorAll('.shopee-worker *')]
            .filter((el) => {
                const box = el.getBoundingClientRect();
                return box.width > 0 && (box.right > viewportWidth + 1 || box.left < -1);
            })
            .slice(0, 5)
            .map((el) => el.tagName + '.' + String(el.className).slice(0, 40));
    });
    expect(workerOverflow).toEqual([]);
    await details.locator('summary').click();
    await expect(details).toHaveAttribute('open', '');
    await assertNoDocumentOverflow(page, 'worker 390');

    // Reports: results before interpretation / undefined deltas are not shown as +100%.
    await page.setViewportSize({ width: 1366, height: 820 });
    await page.goto(new URL('/admin/executive-profit', origin).href, { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { name: 'Lợi nhuận & Tăng trưởng', exact: true, level: 1 })).toBeVisible();
    const firstMetric = page.locator('.shopee-admin-analytics__metric').first();
    const marginBanner = page.locator('.shopee-admin-settings__status').first();
    expect((await firstMetric.boundingBox()).y).toBeLessThan((await marginBanner.boundingBox()).y);
    await page.goto(new URL('/admin/analytics', origin).href, { waitUntil: 'networkidle' });
    await expect(page.locator('main')).toContainText('Nguồn: bộ đếm nội bộ');
    await expect(page.getByText('Không áp dụng %').first()).toBeVisible();

    // Audit log: who/what/object/reason before detail, not raw class names.
    await page.goto(new URL('/admin/admin-audit-logs', origin).href, { waitUntil: 'networkidle' });
    const headers = await page.locator('.fi-ta-header-cell').allTextContents();
    const headerText = headers.join(' | ');
    expect(headerText.indexOf('Ai thực hiện')).toBeLessThan(headerText.indexOf('Lý do'));
    expect(headerText.indexOf('Đã làm gì')).toBeLessThan(headerText.indexOf('Lý do'));
    await expect(page.locator('main')).toContainText('Lệnh rút tiền #');
    await expect(page.locator('main')).not.toContainText('Withdrawal #');

    // Key routes at tablet (820) must not require horizontal scrolling for tables/actions.
    await page.setViewportSize({ width: 820, height: 1024 });
    for (const path of ['/admin/cashback-orders', '/admin/withdrawals', '/admin/wallet-transactions', '/admin/users', '/admin/import-batches', '/admin/privacy-requests', '/admin/referrals', '/admin/vip-subscriptions', '/admin/admin-audit-logs']) {
        await page.goto(new URL(path, origin).href, { waitUntil: 'networkidle' });
        await assertNoDocumentOverflow(page, `820 ${path}`);
        await assertActionsInViewport(page, `820 ${path}`);
    }
});
