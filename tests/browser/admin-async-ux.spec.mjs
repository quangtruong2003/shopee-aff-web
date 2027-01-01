import { expect, test } from '@playwright/test';
import { join } from 'node:path';

const FIXTURE_PASSWORD = 'browser-fixture-123';

test.use({ permissions: ['clipboard-read', 'clipboard-write'] });

async function signInAdmin(page, origin, email) {
    const adminUrl = (path = '') => new URL('/admin' + path, origin).href;
    await page.goto(adminUrl('/login'));
    await page.getByLabel('Email quản trị').fill(email);
    await page.getByRole('button', { name: 'Tiếp tục' }).click();
    const passwordInput = page.locator('input[autocomplete=current-password]');
    await expect(passwordInput).toBeVisible();
    await passwordInput.fill(FIXTURE_PASSWORD);
    const submitLogin = page.getByRole('button', { name: 'Đăng nhập', exact: true });
    await submitLogin.click();

    // When multiple admin browser specs run back-to-back from 127.0.0.1, respect Filament's per-IP login cooldown.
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

    const nudge = page.locator('.fi-no-notification', { hasText: 'Đăng nhập an toàn hơn với passkey' });
    await expect(nudge).toBeVisible();
    await nudge.getByRole('button', { name: 'Đóng thông báo' }).click();
    await expect(nudge).toHaveCount(0);
}

async function assertNoHorizontalOverflow(page, label) {
    const metrics = await page.evaluate(() => ({
        scrollWidth: document.documentElement.scrollWidth,
        innerWidth: window.innerWidth,
    }));
    expect(metrics.scrollWidth, `${label} horizontal overflow (${metrics.scrollWidth} > ${metrics.innerWidth})`)
        .toBeLessThanOrEqual(metrics.innerWidth);
}

async function assertAndroidCompactControl(input, label) {
    await expect(input).toBeVisible();
    const geometry = () => input.evaluate((el) => {
        const rect = el.getBoundingClientRect();
        return {
            font: Number.parseFloat(window.getComputedStyle(el).fontSize),
            box: [rect.x, rect.y, rect.width, rect.height],
            scale: window.visualViewport?.scale ?? 1,
        };
    });
    await input.scrollIntoViewIfNeeded();
    const idle = await geometry();
    expect(idle.font, `${label}: Android idle form scale`).toBe(14);
    await input.tap();
    await expect(input).toBeFocused();
    const focused = await geometry();
    expect(focused.font, `${label}: Android focused form scale`).toBe(14);
    expect(idle.scale).toBe(1);
    expect(focused.scale).toBe(1);
    for (const [index, value] of focused.box.entries()) {
        expect(Math.abs(value - idle.box[index]), `${label}: focus must keep its geometry`).toBeLessThanOrEqual(1);
    }
    await input.blur();
}

async function captureShot(page, testInfo, filename) {
    const dir = process.env.ADMIN_QA_SCREENSHOT_DIR;
    const path = dir ? join(dir, filename) : testInfo.outputPath(filename);
    await page.screenshot({ path });
}

test('admin SPA, async UX, skeleton/empty/error states, URL history, and responsive layout', async ({ page, baseURL }, testInfo) => {
    test.skip(testInfo.project.name === 'tablet', 'Covered by desktop 1440x900 and mobile 390x844');
    test.setTimeout(120_000);

    const isMobile = testInfo.project.name === 'mobile';
    await page.emulateMedia({ colorScheme: isMobile ? 'light' : 'dark' });
    await page.setViewportSize(isMobile ? { width: 390, height: 844 } : { width: 1440, height: 900 });

    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    const email = `browser-admin-${testInfo.project.name}@example.test`;

    const pageErrors = [];
    const consoleErrors = [];
    let allowServerErrorLogs = false;
    page.on('pageerror', (error) => pageErrors.push(error.message));
    page.on('console', (message) => {
        if (message.type() === 'error' && !allowServerErrorLogs) {
            consoleErrors.push(message.text());
        }
    });

    // Visit a public page once so /admin/analytics renders its interactive SVG chart (regression guard for SVG/Alpine errors).
    await page.goto(new URL('/login', origin).href);

    await page.evaluate(() => localStorage.setItem('filament:sidebar:collapsed_groups', '[]'));
    await signInAdmin(page, origin, email);

    const mainSidebar = page.locator('.fi-main-sidebar');
    const ordersGroup = mainSidebar.locator('[data-group-label="Đơn hàng & Hoàn tiền"]');
    const financeGroup = mainSidebar.locator('[data-group-label="Tài chính & Thành viên"]');
    if (isMobile) {
        await page.getByRole('button', { name: 'Mở rộng thanh bên' }).first().click();
    }
    await expect(ordersGroup.locator('.fi-sidebar-group-collapse-btn')).toHaveAttribute('aria-expanded', 'true');
    await expect(financeGroup.locator('.fi-sidebar-group-collapse-btn')).toHaveAttribute('aria-expanded', 'true');
    await expect(ordersGroup.getByRole('link', { name: /Đơn hoàn tiền/ }).locator('.fi-badge')).toHaveText('3');
    await expect(ordersGroup.getByRole('link', { name: /Lịch sử Import/ }).locator('.fi-badge')).toHaveText('0');
    await captureShot(page, testInfo, `${testInfo.project.name}-sidebar.png`);
    await financeGroup.locator('.fi-sidebar-group-btn').click();
    await expect(financeGroup.locator('.fi-sidebar-group-collapse-btn')).toHaveAttribute('aria-expanded', 'false');
    await financeGroup.locator('.fi-sidebar-group-collapse-btn').press('Enter');
    await expect(financeGroup.locator('.fi-sidebar-group-collapse-btn')).toHaveAttribute('aria-expanded', 'true');
    if (isMobile) {
        await page.keyboard.press('Escape');
        await expect(mainSidebar).not.toBeInViewport();
    }

    // 1. Set SPA sentinel & verify dashboard renders cleanly with zero overflow.
    await page.evaluate(() => {
        window.__spaSentinel = 'alive';
    });
    const assertSpaAlive = async (contextLabel) => {
        const sentinel = await page.evaluate(() => window.__spaSentinel);
        expect(sentinel, `Unexpected full page reload at: ${contextLabel}`).toBe('alive');
    };

    const historyBack = () => page.evaluate(() => window.history.back());
    const historyForward = () => page.evaluate(() => window.history.forward());

    await assertNoHorizontalOverflow(page, `${testInfo.project.name} dashboard`);
    await captureShot(page, testInfo, isMobile ? 'mobile-390x844-dashboard.png' : 'desktop-1440x900-dashboard.png');

    // Dashboard range URL sync + Back/Forward without reload.
    const rangeButton = (label) => page.locator('.admin-period-segment button', { hasText: label }).first();
    if (isMobile) {
        const rangeMetrics = await rangeButton('30 ngày').evaluate((el) => {
            const rect = el.getBoundingClientRect();
            return { height: rect.height };
        });
        expect(rangeMetrics.height).toBeGreaterThanOrEqual(44);
    }
    await expect(rangeButton('30 ngày')).toHaveAttribute('aria-pressed', 'true');
    await rangeButton('90 ngày').click();
    await expect(page).toHaveURL(/[?&]days=90/);
    await expect(rangeButton('90 ngày')).toHaveAttribute('aria-pressed', 'true');
    await rangeButton('7 ngày').click();
    await expect(page).toHaveURL(/[?&]days=7/);
    await expect(rangeButton('7 ngày')).toHaveAttribute('aria-pressed', 'true');
    await historyBack();
    await expect(page).toHaveURL(/[?&]days=90/);
    await expect(rangeButton('90 ngày')).toHaveAttribute('aria-pressed', 'true');
    await historyForward();
    await expect(page).toHaveURL(/[?&]days=7/);
    await expect(rangeButton('7 ngày')).toHaveAttribute('aria-pressed', 'true');
    await assertSpaAlive('dashboard range history');

    // 2. Command Palette async UX: Ctrl+K, skeleton + stable height, race safety, cache hit, empty CTA, error + Retry.
    if (isMobile) {
        await page.getByRole('button', { name: 'Mở rộng thanh bên' }).first().click();
        await expect(mainSidebar).toHaveAttribute('class', /fi-sidebar-open/);
    }
    const paletteTrigger = page.getByRole('button', { name: 'Tìm kiếm nhanh' });
    if (isMobile) {
        const triggerBox = await paletteTrigger.boundingBox();
        expect(triggerBox.height).toBeGreaterThanOrEqual(44);
        expect(triggerBox.width).toBeGreaterThanOrEqual(44);
    } else {
        await page.keyboard.press('Control+k');
        const shortcutDialog = page.getByRole('dialog', { name: 'Tìm kiếm nhanh trong quản trị' });
        await expect(shortcutDialog).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(shortcutDialog).toBeHidden();
    }

    const openPalette = async () => {
        if (isMobile) {
            const isOpen = await mainSidebar.evaluate((element) => element.classList.contains('fi-sidebar-open'));
            if (!isOpen) {
                await page.getByRole('button', { name: 'Mở rộng thanh bên' }).first().click();
                await expect(mainSidebar).toHaveAttribute('class', /fi-sidebar-open/);
            }
        }
        await paletteTrigger.click();
        const dialog = page.getByRole('dialog', { name: 'Tìm kiếm nhanh trong quản trị' });
        await expect(dialog).toBeVisible();
        return dialog;
    };

    let searchHits = 0;
    let searchMode = 'normal';
    await page.route('**/admin/palette-search', async (route) => {
        searchHits++;
        const payload = route.request().postDataJSON() || {};
        if (searchMode === 'slow') {
            await new Promise((resolve) => setTimeout(resolve, 450));
            await route.continue();
            return;
        }
        if (searchMode === 'race') {
            const delay = payload.query === 'browser-google-desktop@example' ? 40 : 450;
            await new Promise((resolve) => setTimeout(resolve, delay));
            await route.continue();
            return;
        }
        if (searchMode === 'error500') {
            await route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: 'Server Error' }) });
            return;
        }
        if (searchMode === 'error429') {
            await route.fulfill({ status: 429, contentType: 'application/json', body: JSON.stringify({ message: 'Too Many Requests' }) });
            return;
        }
        await route.continue();
    });

    const palette = await openPalette();
    const searchBox = palette.getByRole('combobox');
    const resultsList = palette.locator('#admin-command-results');

    if (isMobile) {
        const closeButton = palette.getByRole('button', { name: 'Đóng tìm kiếm' });
        const closeBox = await closeButton.boundingBox();
        expect(closeBox.width).toBeGreaterThanOrEqual(44);
        expect(closeBox.height).toBeGreaterThanOrEqual(44);

        // This project is Android Chromium. The 16px focus floor is reserved
        // for iOS to prevent automatic zoom; Android keeps the 14px form scale.
        const searchGeometry = () => searchBox.evaluate((el) => {
            const rect = el.getBoundingClientRect();
            return {
                font: Number.parseFloat(window.getComputedStyle(el).fontSize),
                box: [rect.x, rect.y, rect.width, rect.height],
                scale: window.visualViewport?.scale ?? 1,
            };
        });
        await expect(searchBox).toBeFocused();
        const initial = await searchGeometry();
        expect(initial.font).toBe(14);
        await closeButton.focus();
        await expect(searchBox).not.toBeFocused();
        const idle = await searchGeometry();
        expect(idle.font).toBe(14);
        await searchBox.tap();
        await expect(searchBox).toBeFocused();
        const focused = await searchGeometry();
        expect(focused.font).toBe(14);
        expect(idle.scale).toBe(1);
        expect(focused.scale).toBe(1);
        for (const [index, value] of focused.box.entries()) {
            expect(Math.abs(value - idle.box[index]), 'Command input focus must keep its geometry').toBeLessThanOrEqual(1);
        }
    }

    // Delayed response -> layout-matched 3-row skeleton + aria-busy="true" with stable height.
    searchMode = 'slow';
    await searchBox.fill('ORD-001');
    await expect(resultsList).toHaveAttribute('aria-busy', 'true');
    const skeletonRows = palette.locator('.admin-skeleton-row');
    await expect(skeletonRows).toHaveCount(3);
    await expect(skeletonRows.first()).toBeVisible();
    const skeletonRowBox = await skeletonRows.first().boundingBox();
    const skeletonListBox = await resultsList.boundingBox();
    expect(skeletonRowBox.height).toBeGreaterThanOrEqual(40);
    expect(skeletonListBox.height).toBeGreaterThanOrEqual(100);
    await expect(palette.getByRole('option', { name: /ORD-001/ }).first()).toBeVisible();
    await expect(resultsList).toHaveAttribute('aria-busy', 'false');
    const loadedListBox = await resultsList.boundingBox();
    expect(loadedListBox.height).toBeGreaterThan(0);

    // Client cache hit: re-typing same query hits 0 additional server requests.
    const hitsBeforeCache = searchHits;
    searchMode = 'normal';
    await searchBox.fill('');
    await searchBox.fill('ORD-001');
    await expect(palette.getByRole('option', { name: /ORD-001/ }).first()).toBeVisible();
    await page.waitForTimeout(350);
    expect(searchHits).toBe(hitsBeforeCache);

    // Race-condition safety: two uncached queries (slow first, fast second) — only final query renders.
    searchMode = 'race';
    await searchBox.fill('browser-desktop@example');
    await page.waitForTimeout(280);
    await searchBox.fill('browser-google-desktop@example');
    await expect(palette.getByRole('option', { name: /browser-google-desktop@example\.test/ }).first()).toBeVisible();
    await page.waitForTimeout(500);
    await expect(palette.getByRole('option', { name: /browser-google-desktop@example\.test/ }).first()).toBeVisible();
    await expect(palette.getByRole('option', { name: /browser-desktop@example\.test/ })).toHaveCount(0);

    // Empty state + Xóa từ khóa CTA.
    searchMode = 'normal';
    await searchBox.fill('khong-ton-tai-xyz999');
    await expect(palette.getByText('Không tìm thấy kết quả.')).toBeVisible();
    await palette.getByRole('button', { name: 'Xóa từ khóa' }).click();
    await expect(searchBox).toHaveValue('');

    // 500 error banner (role="alert") + working Retry button.
    allowServerErrorLogs = true;
    searchMode = 'error500';
    await searchBox.fill('browser-mobile@');
    const paletteAlert = palette.locator('.admin-error-banner[role="alert"]');
    await expect(paletteAlert).toBeVisible();
    searchMode = 'normal';
    await paletteAlert.getByRole('button', { name: 'Thử lại' }).click();
    await expect(paletteAlert).toBeHidden();
    await expect(palette.getByRole('option', { name: /browser-mobile@example\.test/ }).first()).toBeVisible();

    // 429 rate-limit error banner.
    searchMode = 'error429';
    await searchBox.fill('browser-tablet@');
    await expect(paletteAlert).toBeVisible();
    await expect(paletteAlert).toContainText('quá nhanh');
    allowServerErrorLogs = false;
    searchMode = 'normal';

    if (!isMobile) {
        await searchBox.fill('ORD-001');
        await expect(palette.getByRole('option', { name: /ORD-001/ }).first()).toBeVisible();
        await captureShot(page, testInfo, 'desktop-1440x900-palette.png');
    }

    // Navigate via Command Palette (SPA, no full reload) to Cashback Orders.
    await searchBox.fill('don hoan tien');
    await expect(palette.getByRole('option', { name: /Đơn hoàn tiền/ }).first()).toBeVisible();
    await expect(palette.getByRole('option', { name: /Đơn hoàn tiền/ }).first().locator('.admin-command-badge')).toHaveText('3');
    await palette.getByRole('option', { name: /Đơn hoàn tiền/ }).first().click();
    await expect(page).toHaveURL(/\/admin\/cashback-orders$/);
    await expect(page.getByRole('heading', { name: 'Đơn hoàn tiền', level: 1 })).toBeVisible();
    await assertSpaAlive('palette -> cashback-orders');
    await expect(ordersGroup.locator('.fi-sidebar-group-collapse-btn')).toHaveAttribute('aria-expanded', 'true');
    await assertNoHorizontalOverflow(page, `${testInfo.project.name} cashback-orders`);

    if (isMobile) {
        await expect(page.locator('.fi-ta-table-stacked-on-mobile')).toBeVisible();
        await captureShot(page, testInfo, 'mobile-390x844-stacked-table.png');
    } else {
        await captureShot(page, testInfo, 'desktop-1440x900-cashback-orders.png');
    }

    // 3. Tables: URL history Back/Forward on tabs & filters + filtered empty state + Xóa bộ lọc.
    const allTab = page.locator('.fi-tabs-item').filter({ hasText: 'Tất cả' }).first();
    const readyTab = page.locator('.fi-tabs-item[data-tab-key="ready"]').first();
    await expect(readyTab).toHaveAttribute('aria-label', /^Chờ xác nhận hoa hồng/);
    await expect(readyTab).toContainText('Chờ xác nhận');
    await readyTab.click();
    await expect(page).toHaveURL(/[?&]tab=ready/);
    await expect(readyTab).toHaveClass(/fi-active/);
    await historyBack();
    await expect(page).not.toHaveURL(/[?&]tab=ready/);
    await expect(allTab).toHaveClass(/fi-active/);
    await historyForward();
    await expect(page).toHaveURL(/[?&]tab=ready/);
    await expect(readyTab).toHaveClass(/fi-active/);
    await assertSpaAlive('cashback-orders tab history');

    // Return to default 'all' tab and verify filter URL sync (filters[payout_status][value]=pending) + Back/Forward.
    await historyBack();
    await expect(page).not.toHaveURL(/[?&]tab=ready/);
    await expect(allTab).toHaveClass(/fi-active/);
    const filterTrigger = page.getByRole('button', { name: /^Lọc/ }).first();
    await filterTrigger.click();
    const payoutStatusFilter = page.locator('select[id="tableFiltersForm.payout_status.value"]');
    await expect(payoutStatusFilter).toBeVisible();
    await payoutStatusFilter.selectOption('pending');
    await expect(page).toHaveURL(/[?&]filters(\[|%5B)payout_status(\]|%5D)(\[|%5B)value(\]|%5D)=pending/);
    await expect(filterTrigger).toContainText('1');
    await page.keyboard.press('Escape');
    await historyBack();
    await expect(page).not.toHaveURL(/[?&]filters/);
    await expect(filterTrigger).toContainText('0');
    await historyForward();
    await expect(page).toHaveURL(/[?&]filters(\[|%5B)payout_status(\]|%5D)(\[|%5B)value(\]|%5D)=pending/);
    await expect(filterTrigger).toContainText('1');
    await assertSpaAlive('cashback-orders filter history');
    await historyBack();
    await expect(page).not.toHaveURL(/[?&]filters/);
    await expect(filterTrigger).toContainText('0');

    // Filtered empty state -> Xóa bộ lọc restores rows.
    const tableSearch = page.locator('.fi-ta-search-field input[type="search"]');
    await tableSearch.fill('KHONG-CO-DON-NAO-99999');
    await expect(page.getByText('Không tìm thấy kết quả phù hợp')).toBeVisible();
    await page.locator('.fi-ta-empty-state').getByRole('button', { name: 'Xóa bộ lọc' }).click();
    await expect(page.getByText('Không tìm thấy kết quả phù hợp')).toBeHidden();
    await expect(page.getByText('ORD-001').first()).toBeVisible();

    // Order detail: thumbnail renders, and browser Back from cached detail removes the SPA skeleton cleanly.
    const orderDetailLink = page.locator('.fi-ta-row a[href*="/admin/cashback-orders/"]').first();
    await expect(orderDetailLink).toBeVisible();
    await orderDetailLink.click();
    await expect(page).toHaveURL(/\/admin\/cashback-orders\/\d+$/);
    await expect(page.getByRole('heading', { name: /^Đơn hoàn tiền · /, level: 1 })).toBeVisible();
    const detailImage = page.locator('.cashback-order-group-item img').first();
    await expect(detailImage).toBeVisible();
    await expect(detailImage).toHaveAttribute('src', 'https://cf.shopee.vn/file/browserimage123');
    await assertSpaAlive('cashback-orders -> detail');

    await page.goBack();
    await expect(page).toHaveURL(/\/admin\/cashback-orders$/);
    await expect(page.getByRole('heading', { name: 'Đơn hoàn tiền', level: 1 })).toBeVisible();
    await expect(page.locator('#admin-spa-skeleton-portal, #admin-navigation-status')).toHaveCount(0);
    await expect(page.locator('.fi-ta-content-loading')).toHaveCount(0);
    await expect(page.locator('.fi-ta-row').first()).toBeVisible();
    await expect(page.getByText('ORD-001').first()).toBeVisible();
    await assertSpaAlive('detail -> cashback-orders back');

    // Navigate via Sidebar links (SPA, no full reload) to Withdrawals & Users and check responsive layout + overflow.
    const navigateViaSidebar = async (groupName, linkRegex, urlRegex, headingText) => {
        if (isMobile) {
            const sidebarToggle = page.getByRole('button', { name: 'Mở rộng thanh bên' }).first();
            const toggleBox = await sidebarToggle.boundingBox();
            expect(toggleBox.width, 'mobile sidebar toggle width >= 44px').toBeGreaterThanOrEqual(44);
            expect(toggleBox.height, 'mobile sidebar toggle height >= 44px').toBeGreaterThanOrEqual(44);
            await sidebarToggle.click();
        }
        const sidebar = page.locator('.fi-sidebar');
        const sidebarLink = sidebar.getByRole('link', { name: linkRegex }).first();
        if (!await sidebarLink.isVisible().catch(() => false)) {
            await sidebar.getByRole('button', { name: groupName, exact: true }).click();
        }
        await expect(sidebarLink).toBeVisible();
        await sidebarLink.click();
        await expect(page).toHaveURL(urlRegex);
        await expect(page.getByRole('heading', { name: headingText, level: 1 })).toBeVisible();
        await expect(sidebar.locator(`[data-group-label="${groupName}"] .fi-sidebar-group-collapse-btn`)).toHaveAttribute('aria-expanded', 'true');
        await assertSpaAlive(`sidebar -> ${headingText}`);
    };

    const navigateViaPalette = async (query, optionRegex, urlRegex, headingText) => {
        const dlg = await openPalette();
        const input = dlg.getByRole('combobox');
        await input.fill(query);
        const option = dlg.getByRole('option', { name: optionRegex }).first();
        await expect(option).toBeVisible();
        await option.click();
        await expect(page).toHaveURL(urlRegex);
        if (headingText) {
            await expect(page.getByRole('heading', { name: headingText, level: 1 })).toBeVisible();
        }
        await assertSpaAlive(`palette -> ${query}`);
    };

    await navigateViaSidebar('Tài chính & Thành viên', /Lệnh rút tiền/, /\/admin\/withdrawals$/, 'Lệnh rút tiền');
    await assertNoHorizontalOverflow(page, `${testInfo.project.name} withdrawals`);

    await navigateViaSidebar('Tài chính & Thành viên', /Thành viên/, /\/admin\/users$/, 'Thành viên');
    await assertNoHorizontalOverflow(page, `${testInfo.project.name} users`);

    // Cached Back must also clear the skeleton outside Cashback Orders (global SPA behavior).
    const userEditLink = page.locator('.fi-ta-row a[href*="/admin/users/"]').first();
    await expect(userEditLink).toBeVisible();
    await userEditLink.click();
    await expect(page).toHaveURL(/\/admin\/users\/\d+\/edit$/);
    await expect(page.getByRole('heading', { name: /Chỉnh sửa Thành Viên/i })).toBeVisible();
    await page.goBack();
    await expect(page).toHaveURL(/\/admin\/users$/);
    await expect(page.getByRole('heading', { name: /Thành Viên/i, level: 1 })).toBeVisible();
    await expect(page.locator('#admin-spa-skeleton-portal, #admin-navigation-status')).toHaveCount(0);
    await expect(page.locator('.fi-ta-content-loading')).toHaveCount(0);
    await expect(page.locator('.fi-ta-row').first()).toBeVisible();
    await assertSpaAlive('users edit -> users back');

    // Android keeps the documented compact scale without zoom or geometry changes.
    if (isMobile) {
        await assertAndroidCompactControl(page.locator('.fi-ta-search-field input[type="search"]'), 'Users search');
    }

    // 4. Custom Pages Async UX: Analytics, SEO Center (ARIA + ArrowRight + URL), Manage Settings (wire:target).
    await navigateViaPalette('thong ke tang truong', /Thống kê tăng trưởng/, /\/admin\/analytics/, 'Thống kê tăng trưởng');
    await assertNoHorizontalOverflow(page, `${testInfo.project.name} analytics`);
    await page.getByRole('button', { name: '30 ngày', exact: true }).click();
    await expect(page).toHaveURL(/[?&]preset=30/);
    await historyBack();
    await expect(page).not.toHaveURL(/[?&]preset=30/);
    await historyForward();
    await expect(page).toHaveURL(/[?&]preset=30/);
    await assertSpaAlive('analytics preset history');

    await navigateViaPalette('trung tam seo', /Trung tâm SEO/, /\/admin\/seo-center/, 'Trung tâm SEO');
    await assertNoHorizontalOverflow(page, `${testInfo.project.name} seo-center`);
    const seoOverviewTab = page.getByRole('tab', { name: 'Tổng quan & Tích hợp' });
    const seoGoogleTab = page.getByRole('tab', { name: 'Google GSC / GA4' });
    const seoAuditTab = page.getByRole('tab', { name: 'Kiểm toán & Sitemap' });
    await expect(seoOverviewTab).toHaveAttribute('aria-selected', 'true');
    await seoOverviewTab.focus();
    await page.keyboard.press('ArrowRight');
    await expect(seoGoogleTab).toHaveAttribute('aria-selected', 'true');
    await expect(page).toHaveURL(/[?&]tab=google/);
    await expect(page.locator('#seo-tabpanel[role="tabpanel"]')).toHaveAttribute('aria-labelledby', 'seo-tab-google');
    await seoAuditTab.click();
    await expect(seoAuditTab).toHaveAttribute('aria-selected', 'true');
    await expect(page).toHaveURL(/[?&]tab=audit/);
    await historyBack();
    await expect(page).toHaveURL(/[?&]tab=google/);
    await expect(seoGoogleTab).toHaveAttribute('aria-selected', 'true');
    await assertSpaAlive('seo-center tab history');

    // Manage Settings: wire:target isolation + mobile input size check.
    await navigateViaPalette('google oauth', /Google OAuth/, /\/admin\/manage-settings\/google$/, null);
    await assertNoHorizontalOverflow(page, `${testInfo.project.name} manage-settings`);

    if (isMobile) {
        await assertAndroidCompactControl(page.getByLabel('Google Client Secret', { exact: true }), 'Google Client Secret');
    }

    // V3 disables pristine saves. Edit a reversible fixture-only draft first
    // to prove an unrelated loading target does not disable a legitimately enabled Save.
    const saveBtn = page.getByRole('button', { name: 'Lưu cài đặt' });
    await expect(saveBtn).toBeDisabled();
    const clientId = page.getByLabel('Google Client ID', { exact: true });
    const originalClientId = await clientId.inputValue();
    await clientId.fill('v3-async-fixture.apps.googleusercontent.com');
    await expect(saveBtn).toBeEnabled();

    // Intercept the reset request: unrelated Save stays enabled while confirmation is pending.
    let releaseReset;
    const resetGate = new Promise((resolve) => {
        releaseReset = resolve;
    });
    let interceptResetOnce = true;
    const resetHandler = async (route) => {
        if (interceptResetOnce && route.request().postData()?.includes('resetSectionDefaults')) {
            interceptResetOnce = false;
            await resetGate;
            // Deliberately deliver the confirmation later than the old fixed 500ms waits.
            await new Promise((resolve) => setTimeout(resolve, 1800));
        }
        await route.continue();
    };
    await page.route('**/livewire*/update', resetHandler);

    const resetBtn = page.getByRole('button', { name: 'Khôi phục mặc định mục này' });
    const resetDialog = page.getByRole('alertdialog', { name: 'Khôi phục mặc định mục này?', exact: true });
    const resetWindow = resetDialog.locator('.fi-modal-window-ctn:visible');
    try {
        await resetBtn.click();
        await expect.poll(() => interceptResetOnce).toBe(false);
        await expect(resetWindow).toHaveCount(0);
        await expect(saveBtn).toBeEnabled();
        await expect(saveBtn.locator('.admin-btn-inline')).not.toHaveAttribute('aria-busy', 'true');
    } finally {
        releaseReset();
    }

    // Dismiss the actual server-confirmed modal, not an arbitrary timer or a repeated Escape.
    // This never confirms the reset or changes a persisted setting.
    await expect(resetWindow).toBeVisible();
    await expect(resetDialog).toHaveAttribute('aria-modal', 'true');
    await expect(resetWindow.getByLabel('Mật khẩu quản trị hiện tại')).toBeFocused();
    await resetWindow.getByRole('button', { name: 'Huỷ thao tác', exact: true }).click();
    await expect(resetWindow).toHaveCount(0);
    await expect(page.locator('.fi-modal-window-ctn:visible')).toHaveCount(0);
    await expect(resetBtn).toBeFocused();
    await expect(clientId).toHaveValue('v3-async-fixture.apps.googleusercontent.com');
    await expect(saveBtn).toBeEnabled();
    await page.unroute('**/livewire*/update', resetHandler);

    await clientId.fill(originalClientId);
    await expect(clientId).toHaveValue(originalClientId);
    await expect(saveBtn).toBeDisabled();

    // 5. Failed Livewire Request Recovery: intercept /livewire*/update with 500 -> toast renders -> stuck loading clears -> Thử lại recovers.
    await navigateViaPalette('trung tam seo', /Trung tâm SEO/, /\/admin\/seo-center/, 'Trung tâm SEO');
    allowServerErrorLogs = true;
    let failLivewireOnce = true;
    const failHandler = async (route) => {
        if (failLivewireOnce && route.request().postData()?.includes('setTab')) {
            failLivewireOnce = false;
            await route.fulfill({ status: 500, contentType: 'text/html', body: 'Server Error' });
            return;
        }
        await route.continue();
    };
    await page.route('**/livewire*/update', failHandler);

    const seoContentTab = page.getByRole('tab', { name: 'Nội dung & Từ khóa' });
    await seoContentTab.click();
    const errorToast = page.locator('#admin-livewire-error-toast.admin-livewire-error-toast[role="alert"]');
    await expect(errorToast).toBeVisible();
    await expect(errorToast).toContainText('Không thể kết nối máy chủ');
    await expect(page.locator('.fi-panel-admin [aria-busy="true"]')).toHaveCount(0);
    await expect(page.locator('.fi-panel-admin .fi-ta-content-loading')).toHaveCount(0);

    // Unroute and click Thử lại -> toast hides, SPA navigation settles, and page recovers cleanly.
    await page.unroute('**/livewire*/update', failHandler);
    allowServerErrorLogs = false;
    const retryNavigated = page.evaluate(() => new Promise((resolve) => {
        document.addEventListener('livewire:navigated', () => resolve(true), { once: true });
    }));
    await errorToast.getByRole('button', { name: 'Thử lại' }).click();
    await retryNavigated;
    await expect(errorToast).toBeHidden();
    await expect(page.getByRole('heading', { name: 'Trung tâm SEO', level: 1 })).toBeVisible();
    await page.getByRole('tab', { name: 'Nội dung & Từ khóa' }).click();
    await expect(page.getByRole('tab', { name: 'Nội dung & Từ khóa' })).toHaveAttribute('aria-selected', 'true');
    await expect(page).toHaveURL(/[?&]tab=content/);

    // Unroute palette interceptor cleanly before finish.
    await page.unroute('**/admin/palette-search');

    expect(pageErrors, `Uncaught page errors: ${pageErrors.join('; ')}`).toEqual([]);
    expect(consoleErrors, `Unexpected console errors: ${consoleErrors.join('; ')}`).toEqual([]);
});

test('late admin analytics response cannot morph or rewrite the current route', async ({ page, baseURL }, testInfo) => {
    test.skip(testInfo.project.name === 'tablet', 'Covered by desktop and mobile');
    test.setTimeout(120_000);
    const isMobile = testInfo.project.name === 'mobile';
    await page.setViewportSize(isMobile ? { width: 390, height: 844 } : { width: 1440, height: 900 });
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    const pageErrors = [];
    const consoleErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    page.on('console', (message) => {
        if (message.type() === 'error' || message.text().includes('Alpine Expression Error')) consoleErrors.push(message.text());
    });

    // A real public fixture visit populates Analytics. The rest uses only the
    // disposable admin fixture; this request is a report preset, not money or settings.
    await page.goto(new URL('/login', origin).href);
    await page.evaluate(() => localStorage.setItem('filament:sidebar:collapsed_groups', '[]'));
    await signInAdmin(page, origin, isMobile ? 'browser-ux-12@example.test' : 'browser-ux-11@example.test');

    const go = async (query, option, url) => {
        const sidebar = page.locator('.fi-main-sidebar');
        if (isMobile && !await sidebar.evaluate((el) => el.classList.contains('fi-sidebar-open'))) {
            await page.getByRole('button', { name: 'Mở rộng thanh bên' }).first().click();
            await expect(sidebar).toHaveAttribute('class', /fi-sidebar-open/);
        }
        await page.getByRole('button', { name: 'Tìm kiếm nhanh' }).click();
        const dialog = page.getByRole('dialog', { name: 'Tìm kiếm nhanh trong quản trị' });
        await dialog.getByRole('combobox').fill(query);
        await dialog.getByRole('option', { name: option }).first().click();
        await expect(page).toHaveURL(url);
        await expect(page.locator('#admin-spa-skeleton-portal, #admin-navigation-status')).toHaveCount(0);
    };

    if (isMobile) {
        await go('thong ke tang truong', /Thống kê tăng trưởng/, /\/admin\/analytics/);
    } else {
        // Cold document initialization must register the guard before query trackers too.
        await page.goto(new URL('/admin/analytics', origin).href);
        await expect(page.getByRole('heading', { name: 'Thống kê tăng trưởng', level: 1 })).toBeVisible();
    }
    await page.getByRole('button', { name: '30 ngày', exact: true }).click();
    await expect(page).toHaveURL(/[?&]preset=30/);
    const chart = page.getByRole('region', { name: /Biểu đồ xu hướng truy cập tương tác/ });
    await expect(chart).toBeVisible();
    const analyticsHref = page.url();
    const oldRoot = await chart.evaluateHandle((el) => el.closest('[wire\\:id]'));
    const componentId = await oldRoot.evaluate((el) => el.getAttribute('wire:id'));

    // The native action must still receive a successful result and finish.
    // This observes the installed Livewire public action hooks, not the guard.
    await page.evaluate((id) => {
        window.__lateAnalyticsLifecycle = { success: 0, finish: 0, cancelled: 0, morph: 0 };
        window.Livewire.interceptAction(({ action, onSuccess, onFinish, onCancel }) => {
            if (action.component.id !== id || action.name !== 'preset') return;
            onSuccess(() => window.__lateAnalyticsLifecycle.success++);
            onFinish(() => window.__lateAnalyticsLifecycle.finish++);
            onCancel(() => window.__lateAnalyticsLifecycle.cancelled++);
        });
        window.Livewire.hook('morphed', ({ el }) => {
            if (el.getAttribute('wire:id') === id) window.__lateAnalyticsLifecycle.morph++;
        });
    }, componentId);

    let release;
    let resolveHeld;
    let rejectHeld;
    const gate = new Promise((resolve) => { release = resolve; });
    const held = new Promise((resolve, reject) => { resolveHeld = resolve; rejectHeld = reject; });
    let intercepted = false;
    const holdPreset = async (route) => {
        if (!intercepted && route.request().postData()?.includes('"method":"preset"')) {
            intercepted = true;
            try {
                // Fetch the actual server response and hold its delivery, not a mocked payload.
                const response = await route.fetch();
                const json = await response.json();
                resolveHeld({ status: response.status(), hasHtml: json.components.some((entry) => Boolean(entry.effects?.html)) });
                await gate;
                await route.fulfill({ response });
            } catch (error) {
                rejectHeld(error);
                throw error;
            }
            return;
        }
        await route.continue();
    };
    await page.route('**/livewire*/update', holdPreset);
    try {
        await page.getByRole('button', { name: '90 ngày', exact: true }).click();
        expect(await held).toEqual({ status: 200, hasHtml: true });
        await expect(page).toHaveURL(/[?&]preset=30/);

        // A new legitimate intent arrives first; the old component is detached.
        await go('trung tam seo', /Trung tâm SEO/, /\/admin\/seo-center$/);
        await expect(page.getByRole('heading', { name: 'Trung tâm SEO', level: 1 })).toBeVisible();
        const seoTab = page.getByRole('tab', { name: 'Tổng quan & Tích hợp' });
        await seoTab.focus();
        await expect(seoTab).toBeFocused();
        expect(await oldRoot.evaluate((el) => el.isConnected)).toBe(false);
        const snapshot = () => page.evaluate(() => ({ href: window.location.href, length: window.history.length, state: window.history.state }));
        const errorToast = page.locator('#admin-livewire-error-toast');
        await expect(errorToast).toBeHidden();
        await expect(errorToast).not.toHaveClass(/is-visible/);
        const activeSidebar = () => page.locator('.fi-main-sidebar a[aria-current="page"]').evaluateAll((links) => ({
            paths: links.map((link) => new window.URL(link.href).pathname).sort(),
            visible: links.filter((link) => {
                const rect = link.getBoundingClientRect();
                return rect.width > 0 && rect.height > 0 && rect.right > 0 && rect.left < window.innerWidth
                    && rect.bottom > 0 && rect.top < window.innerHeight && window.getComputedStyle(link).visibility !== 'hidden';
            }).length,
        }));
        // Both pinned/compact and canonical links may be rendered for one route.
        await expect.poll(async () => (await activeSidebar()).visible).toBe(isMobile ? 0 : 1);
        const currentSidebar = await activeSidebar();
        expect([...new Set(currentSidebar.paths)]).toEqual(['/admin/seo-center']);
        const current = await snapshot();
        release();
        await expect.poll(() => page.evaluate(() => window.__lateAnalyticsLifecycle)).toEqual({
            success: 1, finish: 1, cancelled: 0, morph: 1,
        });
        // URL tracker callbacks run at the next render; drain that real frame.
        await page.evaluate(() => new Promise((resolve) => window.requestAnimationFrame(() => window.requestAnimationFrame(() => window.setTimeout(resolve, 0)))));

        expect(await snapshot()).toEqual(current);
        await expect(seoTab).toBeFocused();
        await expect(page.getByRole('heading', { name: 'Trung tâm SEO', level: 1 })).toBeVisible();
        await expect(page.locator('#admin-spa-skeleton-portal, #admin-navigation-status')).toHaveCount(0);
        await expect(errorToast).toBeHidden();
        await expect(errorToast).not.toHaveClass(/is-visible/);
        expect(await activeSidebar()).toEqual(currentSidebar);
        expect(await oldRoot.evaluate((el) => el.isConnected)).toBe(false);
        expect(pageErrors, `Uncaught stale-render errors: ${pageErrors.join('; ')}`).toEqual([]);
        expect(consoleErrors, `Stale-render console errors: ${consoleErrors.join('; ')}`).toEqual([]);

        // Back/Forward must still traverse the intended entries; no hidden stale query entry.
        await page.evaluate(() => window.history.back());
        await expect(page).toHaveURL(analyticsHref);
        await expect(page.getByRole('heading', { name: 'Thống kê tăng trưởng', level: 1 })).toBeVisible();
        await page.evaluate(() => window.history.forward());
        await expect(page).toHaveURL(current.href);
        await expect(page.getByRole('heading', { name: 'Trung tâm SEO', level: 1 })).toBeVisible();
        await expect(page.locator('#admin-spa-skeleton-portal, #admin-navigation-status')).toHaveCount(0);
    } finally {
        release();
        await page.unroute('**/livewire*/update', holdPreset);
        await oldRoot.dispose();
    }

    // The same chart when connected still updates the URL and its keyboard readout.
    await go('thong ke tang truong', /Thống kê tăng trưởng/, /\/admin\/analytics/);
    await page.getByRole('button', { name: '90 ngày', exact: true }).click();
    await expect(page).toHaveURL(/[?&]preset=90/);
    const connectedChart = page.getByRole('region', { name: /Biểu đồ xu hướng truy cập tương tác/ });
    await expect(connectedChart).toBeVisible();
    await expect.poll(() => connectedChart.evaluate((el) => window.Alpine.$data(el).points.length)).toBe(90);
    const firstLabel = await connectedChart.evaluate((el) => window.Alpine.$data(el).points[0].label);
    await connectedChart.focus();
    await page.keyboard.press('ArrowRight');
    await expect.poll(() => connectedChart.evaluate((el) => window.Alpine.$data(el).activeIdx)).toBe(0);
    await expect(connectedChart.locator('.admin-operations__chart-readout')).toContainText(firstLabel);
    await expect(connectedChart.locator('.admin-operations__chart-readout')).toContainText('Lượt xem:');
    await expect(connectedChart.locator('.admin-operations__chart-readout')).toContainText('Tạo link:');
    expect(pageErrors, `Uncaught page errors: ${pageErrors.join('; ')}`).toEqual([]);
    expect(consoleErrors, `Unexpected console errors: ${consoleErrors.join('; ')}`).toEqual([]);
});
