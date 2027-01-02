import { expect, test } from '@playwright/test';
import {
    ORIGIN,
    FIXTURE_PASSWORD,
    assertNoOverflow,
    clickSidebarGroup,
    createV2AuthState,
    expectNear,
    gotoAdmin,
    groupExpanded,
    loginAdmin,
    logoutAdmin,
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

test('T1 overview flow, V1–V3 shell geometry and return state', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(150_000);
    const { context, page, errors } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: { width: 1920, height: 1080 },
    });
    const box = async (selector) => {
        const rect = await page.locator(selector).first().boundingBox();
        expect(rect, `Missing box for ${selector}`).toBeTruthy();
        return rect;
    };

    try {
        await page.goto(`${ORIGIN}/admin`);
        await waitRuntime(page);
        await page.evaluate(() => document.fonts.ready);
        await page.waitForTimeout(650);

        await expect(page.locator('h1.admin-page-title')).toHaveText('Tổng quan vận hành');
        await expect(page.locator('.admin-notice')).toContainText('Phiên Shopee cần đăng nhập lại');
        await expect(page.locator('.admin-notice a')).toHaveAttribute('href', /\/admin\/shopee-browser-worker/);

        const top = await box('.fi-topbar');
        expect(Math.round(top.height)).toBe(52);
        const sidebar = await box('.fi-main-sidebar');
        expect(Math.round(sidebar.width)).toBe(254);
        const pageBox = await box('.fi-page');
        expectNear(pageBox.x, 330.8, 3, 'V1 page x');
        const notice = await box('.admin-notice');
        expectNear(notice.x, 330.8, 3, 'V1 notice x');
        expectNear(notice.y, 166.7, 4, 'V1 notice y');
        expectNear(notice.height, 47, 4, 'V1 notice height');
        const tasks = await box('.admin-tasks');
        expectNear(tasks.y, 275, 4, 'V1 tasks top');
        expectNear(tasks.height, 385.6, 5, 'V1 tasks height');
        // V3 reserves the platform scrollbar gutter even when the document is short.
        // Headless Chromium may report an unadjusted clientWidth, so measure
        // the actual layout box, constrain the gutter, and keep the old tolerances.
        const layoutGutter = await page.evaluate(() => window.innerWidth - document.documentElement.getBoundingClientRect().width);
        expect(layoutGutter).toBeGreaterThanOrEqual(0);
        expect(layoutGutter).toBeLessThanOrEqual(20);
        const rail = await box('.admin-rail');
        expectNear(rail.x, 1467.2 - layoutGutter, 4, 'V1 rail x (usable viewport)');
        expectNear(top.x + top.width - rail.x - rail.width, 76.8, 4, 'V1 trailing gutter');

        const chromeBoxes = async () => {
            const targets = ['.fi-topbar', '.fi-main-sidebar', '.fi-page', '.admin-rail'];
            return Promise.all(targets.map(box));
        };
        const beforeScroll = await chromeBoxes();
        await page.evaluate(() => window.scrollTo(0, 100));
        await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThanOrEqual(80);
        const scrolled = await chromeBoxes();
        const scrollBeforeDialog = await page.evaluate(() => window.scrollY);
        await page.keyboard.press('Control+k');
        const command = page.locator('.admin-command-dialog');
        await expect(command).toBeVisible();
        expect(await command.evaluate(el => el.matches(':modal'))).toBe(true);
        const locked = await chromeBoxes();
        await page.keyboard.press('Escape');
        await expect(command).toBeHidden();
        const restored = await chromeBoxes();
        for (const [label, sample] of [['scrolled', scrolled], ['modal', locked], ['restored', restored]]) {
            sample.forEach((rect, i) => {
                expectNear(rect.x, beforeScroll[i].x, 2, `V3 stable horizontal geometry ${label}/${i} x`);
                expectNear(rect.width, beforeScroll[i].width, 2, `V3 stable horizontal geometry ${label}/${i} width`);
            });
        }
        expectNear(await page.evaluate(() => window.scrollY), scrollBeforeDialog, 4, 'V3 command dismissal restores scroll');
        await page.evaluate(() => window.scrollTo(0, 0));
        expectNear(rail.width, 376, 4, 'V1 rail width');

        const work = page.locator('.admin-tasks');
        await expect(work.locator('.admin-task:not(.admin-task--hdr)')).toHaveCount(7);
        await expect(work).toContainText('Lệnh rút chờ duyệt');
        await expect(work).toContainText('3 lệnh');
        await expect(work).toContainText('1.250.000 ₫ đang giữ');
        await expect(work).toContainText('Chờ xác nhận hoa hồng');
        await expect(work).toContainText('12 đơn');
        await expect(work).toContainText('365.400 ₫ tạm tính');
        await expect(work).toContainText('Đơn cần đối soát');
        await expect(work).toContainText('3 đơn');
        await expect(work).toContainText('Đơn có truy thu');
        await expect(work).toContainText('2 đơn');
        await expect(work).toContainText('Yêu cầu riêng tư');
        await expect(work).toContainText('2 yêu cầu');
        await expect(work).toContainText('1 quá hạn');
        await expect(work).toContainText('Đơn VIP chờ thanh toán');
        await expect(work).toContainText('1 đơn');
        await expect(work).toContainText('99.000 ₫ · VietQR');
        await expect(work).toContainText('Lượt giới thiệu');
        await expect(work).toContainText('1 lượt');
        await expect(work).toContainText('Bị đánh dấu');

        await expect(page.locator('.admin-rail > section > h2')).toHaveText([
            'Trạng thái dịch vụ',
            'Số dư ví thành viên',
            'Truy cập nhanh',
            'Thời hạn phản hồi',
        ]);
        await expect(page.locator('.admin-rail')).toContainText('Cần đăng nhập');
        await expect(page.locator('.admin-rail')).toContainText('09:30 hôm nay');
        await expect(page.locator('.admin-rail')).toContainText('Kiểm tra phiên lúc 09:40');
        await expect(page.locator('.admin-rail')).toContainText('28.685.000 ₫');
        await expect(page.locator('.admin-rail')).toContainText('1.250.000 ₫');

        const oldest = page.locator('details[data-admin-oldest]');
        await expect(oldest).not.toHaveAttribute('open', '');
        await oldest.locator('summary').click();
        await expect(oldest).toHaveAttribute('open', '');
        const oldestLinks = oldest.locator('a.admin-taskdetail');
        await expect(oldestLinks).toHaveCount(3);
        await expect(oldestLinks.first()).toContainText('WD-FIX-001');
        await expect(oldestLinks.nth(1)).toContainText('WD-FIX-002');
        await expect(oldestLinks.nth(2)).toContainText('WD-FIX-003');
        await oldest.locator('summary').click();

        const plot = page.locator('[data-admin-plot]').first();
        const labels = JSON.parse(await plot.getAttribute('data-labels'));
        expect(labels).toHaveLength(30);
        await expect(plot).toHaveAttribute('aria-valuenow', '30');
        await plot.focus();
        await page.keyboard.press('Home');
        await expect(plot).toHaveAttribute('aria-valuenow', '1');
        await expect(plot).toHaveAttribute('aria-valuetext', labels[0]);
        await page.keyboard.press('End');
        await expect(plot).toHaveAttribute('aria-valuenow', '30');
        await expect(plot).toHaveAttribute('aria-valuetext', labels[29]);

        const tasksBeforePeriod = await work.innerText();
        const creditedBefore = await page.locator('.admin-plotbox').first().locator('.admin-metric').innerText();
        await page.locator('.admin-period-segment button', { hasText: '14 ngày' }).click();
        await expect(page).toHaveURL(/[?&]days=14/);
        await expect(page.locator('.admin-period-segment button', { hasText: '14 ngày' })).toHaveAttribute('aria-pressed', 'true');
        await expect(page.locator('.admin-period-segment button', { hasText: '30 ngày' })).toHaveAttribute('aria-pressed', 'false');
        await expect.poll(async () => page.locator('.admin-plotbox').first().locator('.admin-metric').innerText()).not.toBe(creditedBefore);
        expect(await work.innerText()).toBe(tasksBeforePeriod);

        await page.evaluate(() => window.scrollTo(0, 100));
        await page.waitForTimeout(80);
        const savedScroll = await page.evaluate(() => window.scrollY);
        expect(savedScroll).toBeGreaterThanOrEqual(90);
        await page.evaluate(() => { window.__t1Spa = 'alive'; });

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).click();
        await expect(page).toHaveURL(/\/admin\/withdrawals/);
        await expect(page).toHaveURL(/[?&]tab=pending/);
        await expect(page).toHaveURL(/[?&]from=overview/);
        await waitRuntime(page);
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
        await expect(page.locator('.fi-ta-row')).toHaveCount(3);
        const tableText = await page.locator('.fi-ta-ctn').innerText();
        expect(tableText).toContain('WD-FIX-001');
        expect(tableText).toContain('WD-FIX-002');
        expect(tableText).toContain('WD-FIX-003');
        expect(tableText).not.toContain('WD-PAID-001');
        expect(await page.evaluate(() => window.__t1Spa)).toBe('alive');

        const back = page.locator('.admin-back-slot a');
        await expect(back).toBeVisible({ timeout: 5000 });
        await expect(back).toHaveAttribute('aria-label', /kỳ 14 ngày/);
        await back.click();
        await expect(page).toHaveURL(/\/admin\?.*days=14/);
        await waitRuntime(page);
        await expect(page.locator('h1.admin-page-title')).toHaveText('Tổng quan vận hành');
        await expect(page.locator('.admin-period-segment button', { hasText: '14 ngày' })).toHaveAttribute('aria-pressed', 'true');
        await expect.poll(async () => page.evaluate(() => window.scrollY), { timeout: 5000 }).toBeGreaterThanOrEqual(savedScroll - 8);
        expect(await page.evaluate(() => window.__t1Spa)).toBe('alive');

        // V2 dark shell parity.
        await page.locator('[data-admin-action="theme-menu"]').click();
        await page.locator('[data-admin-theme-option="dark"]').click();
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
        expect(await page.evaluate(() => window.getComputedStyle(document.body).backgroundColor)).toBe('rgb(0, 0, 0)');
        expect(Math.round((await box('.fi-main-sidebar')).width)).toBe(254);

        // V3 collapsed sidebar geometry, persistence and re-expand.
        await page.locator('button[data-admin-action="toggle-sidebar"]:visible').first().click();
        await expect(page.locator('html')).toHaveAttribute('data-admin-sidebar', 'collapsed');
        await page.waitForTimeout(450);
        expect(Math.round((await box('.fi-main-sidebar')).width)).toBe(56);
        const collapsedPage = await box('.fi-page');
        expectNear(collapsedPage.x, 178 - layoutGutter / 2, 3, 'V3 page x');
        expectNear(collapsedPage.width, 1620, 3, 'V3 page width');
        const collapsedRail = await box('.admin-rail');
        expectNear(collapsedRail.x, 1422 - layoutGutter / 2, 3, 'V3 rail x');
        await page.reload();
        await waitRuntime(page);
        await expect(page.locator('html')).toHaveAttribute('data-admin-sidebar', 'collapsed');
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
        expect(Math.round((await box('.fi-main-sidebar')).width)).toBe(56);
        await page.locator('button[data-admin-action="toggle-sidebar"]:visible').first().click();
        await expect(page.locator('html')).toHaveAttribute('data-admin-sidebar', 'expanded');
        await assertNoOverflow(page, 'T1 end');
        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('T2 palette, pins, groups, collapsed rail and mobile drawer', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(180_000);
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        await gotoAdmin(page, '/admin');
        await page.evaluate(() => { window.__t2Spa = 'alive'; });

        const groupLabels = await page.evaluate(() => Array.from(
            document.querySelectorAll('.fi-sidebar-group[data-group-label]'),
        ).map((el) => el.dataset.groupLabel).filter(Boolean));
        expect(groupLabels).toEqual([
            'Đơn hàng & Hoàn tiền',
            'Tài chính & Thành viên',
            'Giới thiệu & VIP',
            'Khuyến mãi & Nhiệm vụ',
            'Affiliate',
            'Shopee',
            'Nội dung & Blog',
            'SEO & Tăng trưởng',
            'Pháp lý & Riêng tư',
            'Cài đặt & Hệ thống',
        ]);
        expect(Math.round((await page.locator('.fi-main-sidebar').boundingBox()).width)).toBe(248);

        const pinned = page.locator('.admin-pinned-link');
        await expect(pinned).toHaveCount(2);
        await expect(pinned.nth(0)).toContainText('Lệnh rút tiền');
        await expect(pinned.nth(1)).toContainText('Đơn hoàn tiền');

        const ordersLabel = 'Đơn hàng & Hoàn tiền';
        const financeLabel = 'Tài chính & Thành viên';
        await expect(page.locator(`[data-group-label="${ordersLabel}"]`)).toHaveClass(/admin-has-pending/);
        await expect(page.locator(`[data-group-label="${financeLabel}"]`)).toHaveClass(/admin-has-pending/);
        await expect(page.locator('.fi-sidebar-group[data-group-label]')).toHaveCount(11);
        expect(await groupExpanded(page, ordersLabel)).toBe('false');
        expect(await groupExpanded(page, financeLabel)).toBe('false');

        await clickSidebarGroup(page, financeLabel);
        expect(await groupExpanded(page, financeLabel)).toBe('true');
        const withdrawalLink = page.locator(`[data-group-label="${financeLabel}"]`).getByRole('link', { name: /Lệnh rút tiền/ }).first();
        await expect(withdrawalLink).toBeVisible();
        const withdrawalLabel = (await withdrawalLink.getAttribute('aria-label')) || '';
        expect(withdrawalLabel).toContain('Tổng 4');
        expect(withdrawalLabel).toContain('3 chờ');

        // Command palette via click and keyboard; Escape restores focus.
        const trigger = page.locator('.admin-command-trigger');
        await trigger.click();
        const dialog = page.getByRole('dialog', { name: 'Tìm kiếm nhanh trong quản trị' });
        await expect(dialog).toBeVisible();
        const combobox = dialog.getByRole('combobox');
        await expect(combobox).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(trigger).toBeFocused();

        await page.keyboard.press('Control+k');
        await expect(dialog).toBeVisible();
        await expect(combobox).toBeFocused();
        await combobox.fill('nguoi dung');
        const option = dialog.getByRole('option', { name: /^Thành viên/ }).first();
        await expect(option).toBeVisible({ timeout: 10_000 });
        await expect(option).toHaveAttribute('aria-selected', 'true');
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Home');
        await expect(option).toHaveAttribute('aria-selected', 'true');
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/\/admin\/users$/);
        await waitRuntime(page);
        await expect(page.locator('h1')).toHaveText('Thành viên');
        expect(await page.evaluate(() => window.__t2Spa)).toBe('alive');
        expect(await groupExpanded(page, financeLabel)).toBe('true');
        expect(await groupExpanded(page, ordersLabel)).toBe('false');

        // Pin current page; persists reload; unpin from pinned section.
        const pinButton = page.locator('[data-admin-action="toggle-pin"]');
        await expect(pinButton).toHaveAttribute('aria-pressed', 'false');
        await expect(pinButton).toHaveAttribute('aria-label', /Ghim Thành viên/);
        await pinButton.click();
        await expect(pinButton).toHaveAttribute('aria-pressed', 'true');
        await expect(pinned).toHaveCount(3);
        await expect(pinned.nth(2)).toHaveAttribute('href', /\/admin\/users$/);
        await expect(pinned.nth(2)).toHaveAttribute('aria-current', 'page');
        await page.reload();
        await waitRuntime(page);
        await expect(pinned).toHaveCount(3);
        await expect(pinButton).toHaveAttribute('aria-pressed', 'true');
        await page.locator('.admin-pinned-wrap').hover();
        await page.locator('.admin-pinned-wrap').getByRole('button', { name: /Bỏ ghim Thành viên/ }).click();
        await expect(pinned).toHaveCount(2);
        await expect(pinButton).toHaveAttribute('aria-pressed', 'false');

        // Group memory: collapsed group stays collapsed across navigation and reload.
        await clickSidebarGroup(page, ordersLabel);
        expect(await groupExpanded(page, ordersLabel)).toBe('true');
        await clickSidebarGroup(page, financeLabel);
        expect(await groupExpanded(page, financeLabel)).toBe('false');
        await page.locator('.admin-command-trigger').click();
        await page.getByRole('dialog', { name: 'Tìm kiếm nhanh trong quản trị' }).getByRole('combobox').fill('don hoan tien');
        await page.getByRole('dialog', { name: 'Tìm kiếm nhanh trong quản trị' }).getByRole('option', { name: /^Đơn hoàn tiền/ }).first().click();
        await expect(page).toHaveURL(/\/admin\/cashback-orders$/);
        await waitRuntime(page);
        expect(await groupExpanded(page, ordersLabel)).toBe('true');
        expect(await groupExpanded(page, financeLabel)).toBe('false');
        await page.reload();
        await waitRuntime(page);
        expect(await groupExpanded(page, ordersLabel)).toBe('true');
        expect(await groupExpanded(page, financeLabel)).toBe('false');

        // Stored empty pinned list stays empty after reload.
        for (const name of ['Lệnh rút tiền', 'Đơn hoàn tiền']) {
            await page.locator('.admin-pinned-wrap').hover();
            await page.locator('.admin-pinned-wrap').getByRole('button', { name: new RegExp(`Bỏ ghim ${name}`) }).click();
        }
        await expect(page.locator('.admin-pinned-link')).toHaveCount(0);
        await page.reload();
        await waitRuntime(page);
        await expect(page.locator('.admin-pinned-link')).toHaveCount(0);

        // Collapsed desktop rail: 56px, popover menu works and state persists.
        await page.locator('button[data-admin-action="toggle-sidebar"]:visible').first().click();
        await expect(page.locator('html')).toHaveAttribute('data-admin-sidebar', 'collapsed');
        await page.waitForTimeout(400);
        expect(Math.round((await page.locator('.fi-main-sidebar').boundingBox()).width)).toBe(56);
        await page.reload();
        await waitRuntime(page);
        await expect(page.locator('html')).toHaveAttribute('data-admin-sidebar', 'collapsed');
        const railGroupBtn = page.locator(`[data-group-label="${financeLabel}"] .fi-sidebar-group-dropdown-trigger-btn`);
        await railGroupBtn.click();
        const railItem = page.getByRole('menuitem', { name: /Lệnh rút tiền/ }).last();
        await expect(railItem).toBeVisible();
        await expect(railItem).toContainText('3 chờ');
        await railItem.click();
        await expect(page).toHaveURL(/\/admin\/withdrawals/);
        await waitRuntime(page);
        await page.locator('button[data-admin-action="toggle-sidebar"]:visible').first().click();
        await expect(page.locator('html')).toHaveAttribute('data-admin-sidebar', 'expanded');
        await assertNoOverflow(page, 'T2 desktop');
        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }

    const mobile = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: { width: 390, height: 844 },
        isMobile: true,
        hasTouch: true,
    });
    try {
        await gotoAdmin(mobile.page, '/admin');
        const openBtn = mobile.page.locator('button[data-admin-action="open-sidebar"]:visible').first();
        await expect(openBtn).toBeVisible();
        await openBtn.click();
        await mobile.page.waitForTimeout(400);
        const drawer = mobile.page.locator('.fi-main-sidebar');
        const drawerBox = await drawer.boundingBox();
        expect(Math.round(drawerBox.x)).toBe(0);
        expect(Math.round(drawerBox.width)).toBe(332);
        await expect(mobile.page.locator('.admin-drawer-backdrop')).toBeVisible();
        await drawer.getByRole('link', { name: /Lệnh rút tiền/ }).first().click();
        await expect(mobile.page).toHaveURL(/\/admin\/withdrawals/);
        await waitRuntime(mobile.page);
        await expect(mobile.page.locator('h1')).toHaveText('Lệnh rút tiền');
        expect((await drawer.boundingBox()).x).toBeLessThan(0);
        const openAgain = mobile.page.locator('button[data-admin-action="open-sidebar"]:visible').first();
        await openAgain.click();
        await mobile.page.waitForTimeout(350);
        await expect(mobile.page.locator('.fi-main-sidebar')).toHaveAttribute('class', /fi-sidebar-open/);
        await mobile.page.keyboard.press('Escape');
        await mobile.page.waitForTimeout(350);
        expect((await drawer.boundingBox()).x).toBeLessThan(0);
        await expect(openAgain).toBeFocused();
        await assertNoOverflow(mobile.page, 'T2 mobile');
        expect(mobile.errors).toEqual([]);
    } finally {
        await mobile.context.close();
    }
});

test('T3 overview counts match target lists and period scope', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(180_000);
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    const backToOverview = async () => {
        const back = page.locator('.admin-back-slot a');
        await expect(back).toBeVisible({ timeout: 5000 });
        await back.click();
        await expect(page).toHaveURL(/\/admin\/?(?:\?.*)?$/);
        await waitRuntime(page);
        await expect(page.locator('h1.admin-page-title')).toHaveText('Tổng quan vận hành');
    };
    try {
        await gotoAdmin(page, '/admin');
        const readyRow = page.locator('.admin-task').filter({ hasText: 'Chờ xác nhận hoa hồng' });
        await expect(readyRow).toContainText('12 đơn');
        await expect(readyRow).toContainText('365.400 ₫ tạm tính');
        await readyRow.click();
        await expect(page).toHaveURL(/\/admin\/cashback-orders/);
        await expect(page).toHaveURL(/[?&]tab=ready/);
        await waitRuntime(page);
        await expect(page.locator('.fi-tabs-item.fi-active')).toHaveAttribute('aria-label', /^Chờ xác nhận hoa hồng/);
        await expect(page.locator('.fi-tabs-item.fi-active')).toContainText('Chờ xác nhận');
        await expect(page.locator('.fi-tabs-item.fi-active .fi-badge')).toHaveText('12');
        await expect(page.locator('.fi-ta-row').first()).toBeVisible({ timeout: 15_000 });
        await backToOverview();

        const reviewRow = page.locator('.admin-task').filter({ hasText: 'Đơn cần đối soát' });
        await expect(reviewRow).toContainText('3 đơn');
        await reviewRow.click();
        await expect(page).toHaveURL(/[?&]tab=review/);
        await waitRuntime(page);
        await expect(page.locator('.fi-tabs-item.fi-active')).toContainText('Cần đối soát');
        await expect(page.locator('.fi-tabs-item.fi-active .fi-badge')).toHaveText('3');
        await backToOverview();

        const clawbackRow = page.locator('.admin-task').filter({ hasText: 'Đơn có truy thu' });
        await expect(clawbackRow).toContainText('2 đơn');
        await clawbackRow.click();
        await expect(page).toHaveURL(/[?&]tab=clawback/);
        await waitRuntime(page);
        await expect(page.locator('.fi-tabs-item.fi-active')).toContainText('Có truy thu');
        await expect(page.locator('.fi-tabs-item.fi-active .fi-badge')).toHaveText('2');
        await backToOverview();

        const privacyRow = page.locator('.admin-task--overlay');
        await expect(privacyRow).toContainText('2 yêu cầu');
        await expect(privacyRow).toContainText('1 quá hạn');
        await privacyRow.locator('.admin-task__overlay-link').click();
        await expect(page).toHaveURL(/\/admin\/privacy-requests/);
        await expect(page).toHaveURL(/[?&]tab=open/);
        await waitRuntime(page);
        await expect(page.locator('.fi-tabs-item.fi-active')).toContainText('Đang mở');
        await expect(page.locator('.fi-tabs-item.fi-active .fi-badge')).toHaveText('2');
        await backToOverview();
        await page.locator('.admin-task__sublink').click();
        await expect(page).toHaveURL(/\/admin\/privacy-requests/);
        await expect(page).toHaveURL(/[?&]tab=overdue/);
        await waitRuntime(page);
        await expect(page.locator('.fi-tabs-item.fi-active')).toContainText('Quá hạn');
        await expect(page.locator('.fi-tabs-item.fi-active .fi-badge')).toHaveText('1');
        await expect(page.locator('.fi-ta-row')).toHaveCount(1);
        await backToOverview();

        const vipRow = page.locator('.admin-task').filter({ hasText: 'Đơn VIP chờ thanh toán' });
        await expect(vipRow).toContainText('1 đơn');
        await expect(vipRow).toContainText('99.000 ₫ · VietQR');
        await vipRow.click();
        await expect(page).toHaveURL(/\/admin\/vip-subscriptions/);
        await expect(page).toHaveURL(/[?&]tab=pending_vietqr/);
        await waitRuntime(page);
        await expect(page.locator('.fi-tabs-item.fi-active')).toContainText('Chờ thanh toán VietQR');
        await expect(page.locator('.fi-tabs-item.fi-active .fi-badge')).toHaveText('1');
        const vipText = await page.locator('.fi-ta-ctn').innerText();
        expect(vipText).toContain('V2VIP001');
        expect(vipText).not.toContain('V2VIP002');
        await backToOverview();

        const referralRow = page.locator('.admin-task').filter({ hasText: 'Lượt giới thiệu' });
        await expect(referralRow).toContainText('1 lượt');
        await expect(referralRow).toContainText('Bị đánh dấu');
        await referralRow.click();
        await expect(page).toHaveURL(/\/admin\/referrals/);
        await expect(page).toHaveURL(/[?&]tab=flagged_any/);
        await waitRuntime(page);
        await expect(page.locator('.fi-tabs-item.fi-active')).toContainText('Bị đánh dấu');
        await expect(page.locator('.fi-tabs-item.fi-active .fi-badge')).toHaveText('1');
        await expect(page.locator('.fi-ta-row')).toHaveCount(1);
        await backToOverview();

        // Period changes only period metrics and chart span.
        const tasksBefore = await page.locator('.admin-tasks').innerText();
        const metricBefore = await page.locator('.admin-plotbox').first().locator('.admin-metric').innerText();
        await page.locator('.admin-period-segment button', { hasText: '7 ngày' }).click();
        await expect(page).toHaveURL(/[?&]days=7/);
        await expect(page.locator('.admin-period-segment button', { hasText: '7 ngày' })).toHaveAttribute('aria-pressed', 'true');
        expect(await page.locator('.admin-tasks').innerText()).toBe(tasksBefore);
        expect(await page.locator('.admin-plotbox').first().locator('.admin-metric').innerText()).not.toBe(metricBefore);
        expect(JSON.parse(await page.locator('[data-admin-plot]').first().getAttribute('data-labels'))).toHaveLength(7);
        await page.locator('.admin-period-segment button', { hasText: '90 ngày' }).click();
        await expect(page).toHaveURL(/[?&]days=90/);
        expect(JSON.parse(await page.locator('[data-admin-plot]').first().getAttribute('data-labels'))).toHaveLength(90);
        expect(await page.locator('.admin-tasks').innerText()).toBe(tasksBefore);
        await assertNoOverflow(page, 'T3');
        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('T4 admin settings lifecycle, cross-surface preferences and restore defaults', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(210_000);
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    const rootState = async () => page.evaluate(() => ({
        theme: document.documentElement.dataset.theme,
        font: document.documentElement.dataset.font,
        density: document.documentElement.dataset.density,
        accent: document.documentElement.dataset.accent,
        sidebar: document.documentElement.dataset.adminSidebar,
        fontSize: window.getComputedStyle(document.documentElement).fontSize,
        bodyFont: window.getComputedStyle(document.body).fontFamily,
        stored: JSON.parse(localStorage.getItem(window.__ADMIN_PREFS_RUNTIME.config.storageKey) || '{}'),
    }));
    const clickDensity = async (value) => page.locator(`[data-admin-setting="density"][data-value="${value}"]`).click();
    const clickAccent = async (value) => page.locator(`[data-admin-setting="accent"][data-value="${value}"]`).click();
    const clickMode = async (value) => page.locator(`[data-admin-setting="mode"][data-value="${value}"]`).click();
    const clickSidebarPref = async (value) => page.locator(`[data-admin-setting="sidebarDesktop"][data-value="${value}"]`).click();
    const clickGroupPref = async (value) => page.locator(`[data-admin-setting="groupBehavior"][data-value="${value}"]`).click();

    try {
        await gotoAdmin(page, '/admin');
        await page.locator('.fi-user-menu-trigger').click();
        await page.locator('.fi-dropdown-panel a:visible').filter({ hasText: 'Cài đặt admin' }).click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await waitRuntime(page);
        await expect(page.locator('h1.admin-page-title')).toHaveText('Cài đặt admin');
        await expect(page.locator('.admin-page-meta')).toContainText('Chỉ áp dụng trên trình duyệt này.');
        await expect(page.locator('[data-settings-section]')).toHaveCount(3);
        await expect(page.locator('[data-settings-section] h2')).toHaveText(['Giao diện', 'Điều hướng', 'Bảng dữ liệu']);
        await expect(page.locator('.admin-previewbox')).toContainText('RT-0837');
        await expect(page.locator('#admin-font-size-value')).toHaveText('15 px');
        await expect(page.locator('[data-admin-setting="fontFamily"]')).toHaveValue('inter');
        await expect(page.locator('#admin-setting-start-page')).toHaveValue('overview');
        await expect(page.locator('[data-admin-setting="pageSize"]')).toHaveValue('10');
        await expect(page.locator('[data-admin-action="save-settings"]')).toBeDisabled();
        await expect(page.locator('[data-admin-action="cancel-settings"]')).toBeDisabled();

        // Preview sample dialog opens, explains it is a local example, closes.
        await page.locator('[data-admin-action="open-example-dialog"]').click();
        const exampleDialog = page.locator('#admin-example-dialog');
        await expect(exampleDialog).toBeVisible();
        await expect(exampleDialog).toContainText('Đây là ví dụ minh họa trong khối Xem trước');
        await exampleDialog.locator('.admin-dialog__foot [data-admin-action="close-example-dialog"]').click();
        await expect(exampleDialog).toBeHidden();

        // Draft applies immediately, does not persist until save.
        for (let i = 0; i < 5; i += 1) await page.locator('[data-admin-action="font-inc"]').click();
        await page.locator('[data-admin-setting="fontFamily"]').selectOption('vn');
        await clickDensity('loose');
        await clickAccent('indigo');
        await clickMode('dark');
        await clickSidebarPref('collapsed');
        await clickGroupPref('expand_all');
        await page.locator('#admin-setting-start-page').selectOption('users');
        await page.locator('[data-admin-setting="pageSize"]').selectOption('25');
        await expect(page.locator('#admin-font-size-value')).toHaveText('20 px');
        await expect(page.locator('[data-admin-action="save-settings"]')).toBeEnabled();
        await expect(page.locator('[data-admin-action="cancel-settings"]')).toBeEnabled();
        let state = await rootState();
        expect(state.theme).toBe('dark');
        expect(state.font).toBe('vn');
        expect(state.density).toBe('loose');
        expect(state.accent).toBe('indigo');
        expect(state.sidebar).toBe('collapsed');
        expect(state.fontSize).toBe('20px');
        expect(state.stored.prefs.fontSize).toBe(15);
        expect(state.stored.prefs.theme).toBeUndefined();
        expect(state.stored.prefs.mode ?? 'system').toBe('system');

        // Cancel restores exact saved prefs.
        await page.locator('[data-admin-action="cancel-settings"]').click();
        await expect(page.locator('#admin-toast-region')).toContainText('Đã hủy thay đổi');
        state = await rootState();
        expect(state.theme).toBe('light');
        expect(state.font).toBe('inter');
        expect(state.density).toBe('standard');
        expect(state.accent).toBe('blue');
        expect(state.sidebar).toBe('expanded');
        expect(state.fontSize).toBe('15px');
        await expect(page.locator('[data-admin-action="save-settings"]')).toBeDisabled();

        // Dirty leave guard protects back-link SPA navigation; stay then discard.
        for (let i = 0; i < 3; i += 1) await page.locator('[data-admin-action="font-inc"]').click();
        await expect(page.locator('#admin-font-size-value')).toHaveText('18 px');
        await page.locator('.admin-settings-head .admin-back-link').click();
        const leaveDialog = page.locator('#admin-leave-dialog');
        await expect(leaveDialog).toBeVisible();
        await expect(leaveDialog).toContainText('Bỏ thay đổi chưa lưu?');
        await leaveDialog.locator('[data-admin-action="leave-stay"]').click();
        await expect(leaveDialog).toBeHidden();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await expect(page.locator('#admin-font-size-value')).toHaveText('18 px');
        await page.locator('.admin-settings-head .admin-back-link').click();
        await expect(leaveDialog).toBeVisible();
        await leaveDialog.locator('[data-admin-action="leave-discard"]').click();
        await expect(page).toHaveURL(/\/admin\/?(?:\?.*)?$/);
        await waitRuntime(page);
        await expect(page.locator('h1.admin-page-title')).toHaveText('Tổng quan vận hành');
        await expect(page.locator('#admin-leave-dialog')).toHaveCount(0);
        expect((await rootState()).fontSize).toBe('15px');

        // Open via topbar gear, set values, save, reload and verify network/table/form apply.
        await page.locator('.admin-topbar-gear').click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await waitRuntime(page);
        for (let i = 0; i < 5; i += 1) await page.locator('[data-admin-action="font-inc"]').click();
        await page.locator('[data-admin-setting="fontFamily"]').selectOption('vn');
        await clickDensity('loose');
        await clickAccent('indigo');
        await clickMode('dark');
        await clickSidebarPref('expanded');
        await clickGroupPref('expand_all');
        await page.locator('#admin-setting-start-page').selectOption('users');
        await page.locator('[data-admin-setting="pageSize"]').selectOption('25');
        await page.locator('[data-admin-action="save-settings"]').click();
        await expect(page.locator('#admin-toast-region')).toContainText('Đã lưu thiết lập trên trình duyệt này.');
        await expect(page.locator('[data-admin-action="save-settings"]')).toBeDisabled();
        state = await rootState();
        expect(state.stored.prefs).toMatchObject({
            fontSize: 20,
            fontFamily: 'vn',
            density: 'loose',
            mode: 'dark',
            accent: 'indigo',
            sidebarDesktop: 'expanded',
            groupBehavior: 'expand_all',
            startPage: 'users',
            pageSize: 25,
        });
        const savedSnapshot = JSON.stringify(state.stored.prefs);

        await page.reload();
        await waitRuntime(page);
        await expect(page.locator('#admin-font-size-value')).toHaveText('20 px');
        await expect(page.locator('[data-admin-setting="fontFamily"]')).toHaveValue('vn');
        await expect(page.locator('#admin-setting-start-page')).toHaveValue('users');
        await expect(page.locator('[data-admin-setting="pageSize"]')).toHaveValue('25');
        await page.evaluate(() => document.fonts.ready);
        state = await rootState();
        expect(state.fontSize).toBe('20px');
        expect(state.bodyFont).toContain('Be Vietnam Pro');
        expect(JSON.stringify(state.stored.prefs)).toBe(savedSnapshot);

        await page.goto(`${ORIGIN}/admin/users`);
        await waitRuntime(page);
        await expect(page.locator('.fi-ta-row').first()).toBeVisible({ timeout: 15_000 });
        const tableStyle = await page.evaluate(() => {
            const cell = document.querySelector('.fi-ta-row .fi-ta-cell');
            const row = document.querySelector('.fi-ta-row');
            return {
                theme: document.documentElement.dataset.theme,
                font: document.documentElement.dataset.font,
                density: document.documentElement.dataset.density,
                accent: document.documentElement.dataset.accent,
                cellFont: cell ? parseFloat(window.getComputedStyle(cell).fontSize) : 0,
                rowHeight: row ? row.getBoundingClientRect().height : 0,
                bodyBg: window.getComputedStyle(document.body).backgroundColor,
                bodyFont: window.getComputedStyle(document.body).fontFamily,
            };
        });
        expect(tableStyle.theme).toBe('dark');
        expect(tableStyle.font).toBe('vn');
        expect(tableStyle.density).toBe('loose');
        expect(tableStyle.accent).toBe('indigo');
        expect(tableStyle.cellFont).toBeGreaterThanOrEqual(17.5);
        expect(tableStyle.rowHeight).toBeGreaterThanOrEqual(50);
        expect(tableStyle.bodyBg).toBe('rgb(0, 0, 0)');
        expect(tableStyle.bodyFont).toContain('Be Vietnam Pro');

        await page.goto(`${ORIGIN}/admin/users/39/edit`);
        await waitRuntime(page);
        await expect(page.locator('.fi-fo-field').first()).toBeVisible();
        const formStyle = await page.evaluate(() => {
            const input = document.querySelector('.fi-main input:not([type="hidden"]), .fi-main select, .fi-main textarea');
            const field = document.querySelector('.fi-fo-field');
            return {
                inputFont: input ? parseFloat(window.getComputedStyle(input).fontSize) : 0,
                fieldGap: field ? parseFloat(window.getComputedStyle(field).rowGap || window.getComputedStyle(field).paddingTop) : 0,
                rootFont: parseFloat(window.getComputedStyle(document.documentElement).fontSize),
                bodyFont: window.getComputedStyle(document.body).fontFamily,
            };
        });
        expect(formStyle.rootFont).toBe(20);
        expect(formStyle.inputFont).toBeGreaterThanOrEqual(16);
        expect(formStyle.bodyFont).toContain('Be Vietnam Pro');
        expect(formStyle.fieldGap).toBeGreaterThanOrEqual(0);

        // Logout and login again: same browser profile keeps preferences and start page.
        await logoutAdmin(page);
        await loginAdmin(page, 'browser-admin-desktop@example.test', FIXTURE_PASSWORD);
        await expect(page).toHaveURL(/\/admin\/users$/, { timeout: 15_000 });
        await waitRuntime(page);
        state = await rootState();
        expect(state.theme).toBe('dark');
        expect(state.fontSize).toBe('20px');
        expect(state.stored.prefs.startPage).toBe('users');

        // Restore defaults only creates a draft; cancel then confirm and save.
        await gotoAdmin(page, '/admin/admin-settings');
        const restore = page.locator('#admin-restore-dialog');
        await page.locator('[data-admin-action="open-restore"]').click();
        await expect(restore).toBeVisible();
        await expect(restore).toContainText('Giữ nguyên: trang đã ghim');
        await restore.locator('[data-admin-action="cancel-restore"]').click();
        await expect(restore).toBeHidden();
        await expect(page.locator('#admin-font-size-value')).toHaveText('20 px');
        await page.locator('[data-admin-action="open-restore"]').click();
        await restore.locator('[data-admin-action="confirm-restore"]').click();
        await expect(restore).toBeHidden();
        await expect(page.locator('#admin-font-size-value')).toHaveText('15 px');
        await expect(page.locator('[data-admin-setting="fontFamily"]')).toHaveValue('inter');
        await expect(page.locator('#admin-setting-start-page')).toHaveValue('overview');
        await expect(page.locator('[data-admin-setting="pageSize"]')).toHaveValue('10');
        await expect(page.locator('[data-admin-action="save-settings"]')).toBeEnabled();
        state = await rootState();
        expect(state.stored.prefs.fontSize).toBe(20);
        expect(state.fontSize).toBe('15px');
        await page.locator('[data-admin-action="save-settings"]').click();
        await expect(page.locator('#admin-toast-region')).toContainText('Đã lưu thiết lập trên trình duyệt này.');
        await page.reload();
        await waitRuntime(page);
        state = await rootState();
        expect(state.stored.prefs).toMatchObject({
            fontSize: 15,
            fontFamily: 'inter',
            density: 'standard',
            mode: 'system',
            accent: 'blue',
            sidebarDesktop: 'expanded',
            groupBehavior: 'remember',
            startPage: 'overview',
            pageSize: 10,
        });
        await expect(page.locator('.admin-pinned-link')).toHaveCount(2);
        await assertNoOverflow(page, 'T4');
        expect(errors).toEqual([]);
        await context.storageState({ path: auth.statePath });
    } finally {
        await context.close();
    }
});

test('T5 table page size, column preferences, second browser, blocked and corrupt storage', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(210_000);
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        await gotoAdmin(page, '/admin/admin-settings');
        await page.locator('[data-admin-setting="pageSize"]').selectOption('25');
        await page.locator('[data-admin-action="save-settings"]').click();
        await expect(page.locator('#admin-toast-region')).toContainText('Đã lưu thiết lập');
        const pageSizeCookie = (await context.cookies()).find((cookie) => cookie.name === 'shopee_admin_page_size');
        expect(pageSizeCookie?.value).toBe('25');

        await page.goto(`${ORIGIN}/admin/users`);
        await waitRuntime(page);
        await expect(page.locator('.fi-ta-row')).toHaveCount(25, { timeout: 15_000 });
        await expect(page.locator('.fi-pagination')).toContainText('Đang hiện từ 1 đến 25 của 26 kết quả');
        await page.getByRole('button', { name: 'Đi tới trang 2' }).click();
        await expect(page).toHaveURL(/[?&]page=2/);
        await expect(page.locator('.fi-ta-row')).toHaveCount(1);
        await expect(page.locator('.fi-pagination')).toContainText('Đang hiện từ 26 đến 26 của 26 kết quả');
        await page.getByRole('button', { name: 'Đi tới trang 1' }).click();
        await expect(page).toHaveURL((url) => !url.searchParams.has('page') || url.searchParams.get('page') === '1');
        await expect(page.locator('.fi-ta-row')).toHaveCount(25);

        const headers = async () => (await page.locator('.fi-ta-header-cell').allInnerTexts()).map((text) => text.replace(/\s+/g, ' ').trim());
        expect(await headers()).toContain('Email');
        await page.locator('[aria-label="Quản lý cột"]').first().click();
        const emailToggle = page.locator('.fi-dropdown-panel label').filter({ hasText: 'Email' }).locator('input[type=checkbox]').first();
        await expect(emailToggle).toBeChecked();
        await emailToggle.uncheck({ force: true });
        await page.getByRole('button', { name: 'Áp dụng cột' }).click();
        await expect.poll(async () => (await headers()).includes('Email'), { timeout: 10_000 }).toBe(false);
        await expect.poll(async () => page.evaluate(() => {
            const raw = localStorage.getItem(window.__ADMIN_PREFS_RUNTIME.config.storageKey);
            if (!raw) return [];
            try {
                return JSON.parse(raw).tablePrefs?.users?.hiddenColumns ?? [];
            } catch {
                return [];
            }
        }), { timeout: 10_000 }).toContain('email');
        const storedTablePrefs = await page.evaluate(() => JSON.parse(localStorage.getItem(window.__ADMIN_PREFS_RUNTIME.config.storageKey)).tablePrefs);
        expect(storedTablePrefs.users.hiddenColumns).toContain('email');

        await page.reload();
        await waitRuntime(page);
        await expect(page.locator('.fi-ta-row')).toHaveCount(25);
        await expect.poll(async () => (await headers()).includes('Email'), { timeout: 10_000 }).toBe(false);
        await page.goto(`${ORIGIN}/admin/withdrawals`);
        await waitRuntime(page);
        await expect(page.locator('.fi-ta-row').first()).toBeVisible({ timeout: 15_000 });
        expect(await headers()).toContain('Mã CK');
        await page.goto(`${ORIGIN}/admin/users`);
        await waitRuntime(page);
        await expect(page.locator('.fi-ta-row')).toHaveCount(25);
        await expect.poll(async () => page.evaluate(() => {
            const raw = localStorage.getItem(window.__ADMIN_PREFS_RUNTIME.config.storageKey);
            if (!raw) return [];
            try {
                return JSON.parse(raw).tablePrefs?.users?.hiddenColumns ?? [];
            } catch {
                return [];
            }
        }), { timeout: 10_000 }).toContain('email');
        try {
            await expect.poll(async () => (await headers()).includes('Email'), { timeout: 10_000 }).toBe(false);
        } catch (error) {
            const debugState = await page.evaluate(() => {
                const raw = localStorage.getItem(window.__ADMIN_PREFS_RUNTIME.config.storageKey);
                const stored = (() => {
                    try {
                        return JSON.parse(raw).tablePrefs?.users ?? null;
                    } catch {
                        return 'invalid';
                    }
                })();
                return {
                    path: window.location.pathname,
                    stored,
                    headers: [...document.querySelectorAll('.fi-ta-header-cell')].map((cell) => (cell.textContent || '').trim()),
                };
            });
            console.log('T5 column preference debug:', JSON.stringify(debugState));
            throw error;
        }

        // Reset only current table's columns.
        await page.locator('[aria-label="Quản lý cột"]').first().click();
        await page.locator('.fi-ta-col-manager button', { hasText: 'Đặt lại' }).click();
        await page.getByRole('button', { name: 'Áp dụng cột' }).click();
        await expect.poll(async () => (await headers()).includes('Email'), { timeout: 10_000 }).toBe(true);

        await assertNoOverflow(page, 'T5 main');
        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }

    // Second browser context with the same account still sees defaults.
    const second = await openAdminContext(browser, { authState: auth.statePath });
    try {
        await second.page.goto(`${ORIGIN}/admin/users`);
        await waitRuntime(second.page);
        await expect(second.page.locator('.fi-ta-row')).toHaveCount(10);
        const secondHeaders = (await second.page.locator('.fi-ta-header-cell').allInnerTexts()).map((text) => text.replace(/\s+/g, ' ').trim());
        expect(secondHeaders).toContain('Email');
        await expect(second.page.locator('.fi-pagination')).toContainText('Đang hiện từ 1 đến 10 của 26 kết quả');
    } finally {
        await second.context.close();
    }

    // Blocked storage: app stays usable, temporary save warning, no persistence.
    const blockedInit = () => {
        const fail = () => { throw new DOMException('blocked', 'SecurityError'); };
        Storage.prototype.setItem = fail;
        Storage.prototype.getItem = fail;
        Storage.prototype.removeItem = fail;
    };
    const blocked = await openAdminContext(browser, { authState: auth.statePath, init: blockedInit });
    try {
        await blocked.page.goto(`${ORIGIN}/admin`);
        await waitRuntime(blocked.page);
        await expect(blocked.page.locator('#admin-prefs-notice-slot')).toContainText('Trình duyệt đang chặn lưu. Tùy chọn chỉ có hiệu lực tạm thời.');
        await expect(blocked.page.locator('h1.admin-page-title')).toHaveText('Tổng quan vận hành');
        await gotoAdmin(blocked.page, '/admin/admin-settings');
        await blocked.page.locator('[data-admin-action="font-inc"]').click();
        await expect(blocked.page.locator('#admin-font-size-value')).toHaveText('16 px');
        await blocked.page.locator('[data-admin-action="save-settings"]').click();
        await expect(blocked.page.locator('#admin-toast-region')).toContainText('trình duyệt đang chặn lưu trữ');
        expect(await blocked.page.evaluate(() => parseFloat(window.getComputedStyle(document.documentElement).fontSize))).toBe(16);
    } finally {
        await blocked.context.close();
    }

    // Corrupt and legacy storage are repaired safely with visible notices.
    const corruptInit = () => {
        try {
            if (window.location.pathname.startsWith('/admin')) {
                localStorage.setItem('shopeeAdminPrefs:v1:admin:1', '{bad json');
            }
        } catch { /* ignore */ }
    };
    const corrupt = await openAdminContext(browser, { authState: auth.statePath, init: corruptInit });
    try {
        await corrupt.page.goto(`${ORIGIN}/admin`);
        await waitRuntime(corrupt.page);
        await expect(corrupt.page.locator('#admin-prefs-notice-slot')).toContainText('Dữ liệu thiết lập cục bộ bị hỏng đã được đưa về mặc định an toàn.');
        await expect(corrupt.page.locator('h1.admin-page-title')).toHaveText('Tổng quan vận hành');
        const repaired = await corrupt.page.evaluate(() => JSON.parse(localStorage.getItem('shopeeAdminPrefs:v1:admin:1')));
        expect(repaired.prefs.fontSize).toBe(15);
        expect(repaired.prefs.pageSize).toBe(10);
        expect(corrupt.errors).toEqual([]);
    } finally {
        await corrupt.context.close();
    }

    const legacyInit = () => {
        try {
            if (window.location.pathname.startsWith('/admin')) {
                localStorage.setItem('shopeeAdminPrefs:v1:admin:1', JSON.stringify({
                    prefs: { theme: 'dark', fontFamily: 'bevietnam', density: 'spacious', accent: 'ochre', fontSize: 18, startPage: 'removed-page' },
                    pinned: ['withdrawals', 'bad-key', 'withdrawals'],
                }));
            }
        } catch { /* ignore */ }
    };
    const legacy = await openAdminContext(browser, { authState: auth.statePath, init: legacyInit });
    try {
        await legacy.page.goto(`${ORIGIN}/admin`);
        await waitRuntime(legacy.page);
        const state = await legacy.page.evaluate(() => ({
            saved: window.__ADMIN_PREFS_RUNTIME.getSaved(),
            startNotice: window.__ADMIN_PREFS_RUNTIME.startPageRepairNotice,
            repairedNotice: window.__ADMIN_PREFS_RUNTIME.repairedNotice,
            dataset: { ...document.documentElement.dataset },
        }));
        expect(state.startNotice).toContain('Trang mở đầu');
        expect(state.repairedNotice).toContain('Dữ liệu thiết lập cục bộ');
        expect(state.saved).toMatchObject({ mode: 'dark', fontFamily: 'vn', density: 'loose', accent: 'clay', fontSize: 18, startPage: 'overview' });
        expect(state.dataset.theme).toBe('dark');
        await expect(legacy.page.locator('#admin-prefs-notice-slot')).toContainText('Trang mở đầu');
        await expect(legacy.page.locator('.admin-pinned-link')).toHaveCount(1);
    } finally {
        await legacy.context.close();
    }
});

test('T6 start page, intended destination, forged values and member guard', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(240_000);
    const email = 'browser-admin-mobile@example.test';
    const { context, page, errors } = await openAdminContext(browser, { authState: null });
    try {
        await loginAdmin(page, email, FIXTURE_PASSWORD);
        await waitRuntime(page);
        await expect(page).toHaveURL(/\/admin\/?$/);
        await gotoAdmin(page, '/admin/admin-settings');
        await page.locator('#admin-setting-start-page').selectOption('users');
        await page.locator('[data-admin-action="save-settings"]').click();
        await expect(page.locator('#admin-toast-region')).toContainText('Đã lưu thiết lập');

        await logoutAdmin(page);
        await loginAdmin(page, email, FIXTURE_PASSWORD);
        await expect(page).toHaveURL(/\/admin\/users$/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Thành viên');
        await waitRuntime(page);
        await page.waitForTimeout(500);
        await expect(page).toHaveURL(/\/admin\/users$/);
        await page.getByRole('link', { name: /Tổng quan/ }).first().click();
        await expect(page).toHaveURL(/\/admin\/?$/);
        await expect(page.locator('h1.admin-page-title')).toHaveText('Tổng quan vận hành');
        await page.waitForTimeout(500);
        await expect(page).toHaveURL(/\/admin\/?$/);
        await page.reload();
        await waitRuntime(page);
        await expect(page).toHaveURL(/\/admin\/?$/);

        // Intended URL wins over configured start page.
        await logoutAdmin(page);
        await page.goto(`${ORIGIN}/admin/withdrawals?tab=pending`);
        await expect(page).toHaveURL(/\/admin\/login/);
        await loginAdmin(page, email, FIXTURE_PASSWORD);
        await expect(page).toHaveURL(/\/admin\/withdrawals\?tab=pending$/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');

        // Forged start page never redirects outside the panel and falls back safely.
        const prefsKey = await page.evaluate(() => window.__ADMIN_PREFS_RUNTIME.config.storageKey);
        await logoutAdmin(page);
        await page.evaluate((key) => {
            const stored = JSON.parse(localStorage.getItem(key) || '{}');
            stored.prefs = stored.prefs || {};
            stored.prefs.startPage = 'https://evil.test/steal';
            localStorage.setItem(key, JSON.stringify(stored));
        }, prefsKey);
        await loginAdmin(page, email, FIXTURE_PASSWORD);
        await expect(page).toHaveURL(/\/admin\/?$/);
        await waitRuntime(page);
        await expect(page.locator('#admin-prefs-notice-slot')).toContainText('Trang mở đầu');
        await page.waitForTimeout(600);
        expect(new URL(page.url()).origin).toBe(ORIGIN);
        await assertNoOverflow(page, 'T6 forged');
        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }

    // Login validation error state and member guard.
    const memberContext = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const memberPage = await memberContext.newPage();
    try {
        await memberPage.goto(`${ORIGIN}/admin/login`);
        const invalidEmail = memberPage.getByLabel('Email quản trị');
        await invalidEmail.fill('not-an-email');
        await memberPage.getByRole('button', { name: 'Tiếp tục' }).click();
        expect(await invalidEmail.evaluate((input) => input.matches(':invalid') && input.validationMessage.trim().length > 0)).toBe(true);
        await expect(memberPage.locator('input[autocomplete=current-password]')).toHaveCount(0);

        await memberPage.goto(`${ORIGIN}/login`);
        await memberPage.locator('[name=email]').fill('browser-desktop@example.test');
        await memberPage.locator('[name=password]').fill(FIXTURE_PASSWORD);
        await Promise.all([
            memberPage.waitForURL((url) => url.origin === ORIGIN && url.pathname === '/', { timeout: 15_000 }),
            memberPage.getByRole('main').getByRole('button', { name: 'Đăng nhập', exact: true }).click(),
        ]);
        await memberPage.goto(`${ORIGIN}/admin/admin-settings`);
        await expect(memberPage).toHaveURL(/\/admin\/login/);
        await memberPage.goto(`${ORIGIN}/`);
        const publicState = await memberPage.evaluate(() => ({
            adminRuntime: Boolean(window.__ADMIN_PREFS_RUNTIME),
            themeStyle: document.querySelectorAll('link[href*="build/assets/theme-"]').length,
            adminPrefsKey: Object.keys(localStorage).filter((key) => key.includes('shopeeAdminPrefs')).length,
        }));
        expect(publicState.adminRuntime).toBe(false);
        expect(publicState.themeStyle).toBe(0);
        expect(publicState.adminPrefsKey).toBe(0);
    } finally {
        await memberContext.close();
    }
});

test('T7 states, loading, read-only overview and no external side effects', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(120_000);
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    const requests = [];
    page.on('request', (request) => requests.push({ url: request.url(), method: request.method(), postData: request.postData() }));
    try {
        await page.goto(`${ORIGIN}/admin`);
        await waitRuntime(page);
        await page.waitForTimeout(1100);
        const external = requests.filter((request) => {
            try {
                return new URL(request.url).origin !== ORIGIN;
            } catch {
                return false;
            }
        });
        const mutations = requests.filter((request) => !['GET', 'HEAD', 'OPTIONS'].includes(request.method));
        const unexpectedMutations = mutations.filter((request) => {
            if (!request.url.includes('/livewire-') || !request.url.endsWith('/update')) return true;
            try {
                const payload = JSON.parse(request.postData || '{}');
                const calls = (payload.components || []).flatMap((component) => component.calls || []);
                return calls.some((call) => call.method !== '__lazyLoad');
            } catch {
                return true;
            }
        });
        expect(external, `Unexpected external requests: ${external.map((r) => r.url).join(', ')}`).toEqual([]);
        expect(unexpectedMutations, `Unexpected write requests on page load: ${unexpectedMutations.map((r) => `${r.method} ${r.url}`).join(', ')}`).toEqual([]);
        await expect(page.locator('.admin-tasks')).toContainText('3 lệnh');

        const tasksBefore = await page.locator('.admin-tasks').innerText();
        const refresh = page.locator('.admin-refresh-btn');
        await expect(refresh).toHaveAttribute('aria-label', 'Cập nhật dữ liệu');
        await refresh.click();
        await expect(refresh).toBeEnabled({ timeout: 10_000 });
        expect(await page.locator('.admin-tasks').innerText()).toBe(tasksBefore);

        // Observe real Livewire loading state during a delayed period request.
        let heldPeriodUpdates = 0;
        const handler = async (route) => {
            if (route.request().method() === 'POST') {
                try {
                    const payload = JSON.parse(route.request().postData() || '{}');
                    const calls = (payload.components || []).flatMap((component) => component.calls || []);
                    if (calls.some((call) => call.method === 'setDays')) {
                        heldPeriodUpdates += 1;
                        await new Promise((resolve) => setTimeout(resolve, 900));
                    }
                } catch {
                    // Non-JSON or unrelated update passes through.
                }
            }
            await route.continue();
        };
        await page.route('**/livewire-*/update', handler);
        const report = page.locator('#admin-report');
        const seven = page.locator('.admin-period-segment button', { hasText: '7 ngày' });
        await seven.click();
        await expect(seven).toBeDisabled({ timeout: 3000 });
        await expect(report).toHaveAttribute('aria-busy', 'true', { timeout: 3000 });
        await expect(report.locator('.admin-plot').first()).toHaveAttribute('aria-hidden', 'true', { timeout: 3000 });
        await expect.poll(() => report.locator('.admin-plot').first().evaluate((el) => el.inert)).toBe(true);
        await expect(page).toHaveURL(/[?&]days=7/, { timeout: 10_000 });
        await expect(seven).toBeEnabled({ timeout: 10_000 });
        expect(heldPeriodUpdates).toBeGreaterThan(0);
        await page.unroute('**/livewire-*/update', handler);
        await assertNoOverflow(page, 'T7');
        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('T8 responsive, font extremes, zoom, keyboard and reduced motion', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(210_000);

    const profiles = [
        { name: '1920-dark', viewport: { width: 1920, height: 1080 }, colorScheme: 'dark' },
        { name: '1440', viewport: { width: 1440, height: 900 } },
        { name: '1366', viewport: { width: 1366, height: 768 } },
        { name: 'tablet-820', viewport: { width: 820, height: 1024 }, hasTouch: true },
        { name: 'mobile-390', viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true },
        { name: 'mobile-320', viewport: { width: 320, height: 568 }, isMobile: true, hasTouch: true },
        { name: 'zoom-200', viewport: { width: 720, height: 450 } },
    ];

    for (const profile of profiles) {
        const session = await openAdminContext(browser, {
            authState: auth.statePath,
            viewport: profile.viewport,
            colorScheme: profile.colorScheme || 'light',
            isMobile: profile.isMobile || false,
            hasTouch: profile.hasTouch || false,
        });
        try {
            await session.page.goto(`${ORIGIN}/admin`);
            await waitRuntime(session.page);
            await session.page.evaluate(() => document.fonts.ready);
            await assertNoOverflow(session.page, `${profile.name} overview`);
            const boxes = await session.page.evaluate(() => {
                const rect = (selector) => {
                    const el = document.querySelector(selector);
                    if (!el) return null;
                    const r = el.getBoundingClientRect();
                    return { x: r.x, y: r.y, width: r.width, height: r.height, right: r.right, bottom: r.bottom };
                };
                return {
                    main: rect('.admin-ov-main'),
                    rail: rect('.admin-rail'),
                    notice: rect('.admin-notice'),
                    tasks: rect('.admin-tasks'),
                    page: rect('.fi-page'),
                    hdr: window.getComputedStyle(document.querySelector('.admin-task--hdr') || document.createElement('div')).display,
                };
            });
            if (profile.name === '1920-dark') {
                await expect(session.page.locator('html')).toHaveAttribute('data-theme', 'dark');
            }
            if (profile.name === '1366') {
                expect(Math.round((await session.page.locator('.fi-main-sidebar').boundingBox()).width)).toBe(248);
                expect(boxes.rail.x).toBeGreaterThan(boxes.main.x + boxes.main.width - 5);
                expect(boxes.notice.right).toBeLessThanOrEqual(boxes.rail.x);
            }
            if (profile.name === 'tablet-820') {
                expect(boxes.rail.y).toBeGreaterThanOrEqual(boxes.main.y + boxes.main.height - 2);
                expect(boxes.rail.width).toBeGreaterThan(0);
                await expect(session.page.locator('button[data-admin-action="open-sidebar"]:visible').first()).toBeVisible();
                await session.page.locator('button[data-admin-action="open-sidebar"]:visible').first().click();
                await session.page.waitForTimeout(300);
                const drawer = await session.page.locator('.fi-main-sidebar').boundingBox();
                expect(drawer.width).toBeLessThanOrEqual(332);
                await session.page.keyboard.press('Escape');
            }
            if (profile.name === 'mobile-390') {
                expect(boxes.hdr).toBe('none');
                expect(boxes.rail.y).toBeGreaterThan(boxes.tasks.y + boxes.tasks.height - 2);
                expectNear(boxes.page.x, 16, 2, 'mobile page gutter');
                expectNear(boxes.page.width, 358, 2, 'mobile reading width');
                const topbarButtons = await session.page.evaluate(() => Array.from(document.querySelectorAll('.fi-topbar button:not(.fi-user-menu-trigger), .fi-user-menu-trigger')).filter((el) => el.getClientRects().length).map((el) => {
                    const r = el.getBoundingClientRect();
                    return { w: Math.round(r.width), h: Math.round(r.height), label: el.getAttribute('aria-label') || el.className };
                }));
                for (const button of topbarButtons) {
                    if (button.w < 30) continue;
                    expect(button.w, `touch width ${button.label}`).toBeGreaterThanOrEqual(44);
                    expect(button.h, `touch height ${button.label}`).toBeGreaterThanOrEqual(44);
                }
                await session.page.locator('button[data-admin-action="open-sidebar"]:visible').first().click();
                await session.page.waitForTimeout(300);
                const drawer = await session.page.locator('.fi-main-sidebar').boundingBox();
                expect(Math.round(drawer.width)).toBe(332);
                await session.page.locator('.admin-sidebar-footer__btn').filter({ hasText: 'Cài đặt admin' }).click();
                await expect(session.page).toHaveURL(/\/admin\/admin-settings$/);
                await waitRuntime(session.page);
                await expect(session.page.locator('h1.admin-page-title')).toHaveText('Cài đặt admin');
                await assertNoOverflow(session.page, 'mobile-390 settings');
            }
            if (profile.name === 'mobile-320') {
                expectNear(boxes.page.x, 16, 2, '320 page gutter');
                const open = session.page.locator('button[data-admin-action="open-sidebar"]:visible').first();
                await open.click();
                await session.page.waitForTimeout(300);
                const drawer = await session.page.locator('.fi-main-sidebar').boundingBox();
                expect(drawer.width).toBeLessThanOrEqual(Math.floor(320 * 0.88) + 1);
                const footerSettings = session.page.locator('.admin-sidebar-footer__btn').filter({ hasText: 'Cài đặt admin' });
                await expect(footerSettings).toBeVisible();
                const footerBox = await footerSettings.boundingBox();
                expect(Math.round(footerBox.height)).toBeGreaterThanOrEqual(44);
                await footerSettings.click();
                await expect(session.page).toHaveURL(/\/admin\/admin-settings$/);
                await waitRuntime(session.page);
                await assertNoOverflow(session.page, 'mobile-320 settings');
                await session.page.locator('.fi-user-menu-trigger').click();
                await expect(session.page.locator('.fi-dropdown-panel a:visible').filter({ hasText: 'Cài đặt admin' })).toBeVisible();
                await expect(session.page.locator('.fi-dropdown-panel a:visible').filter({ hasText: 'Bảo mật tài khoản' })).toBeVisible();
                await expect(session.page.locator('.fi-dropdown-panel button:visible').filter({ hasText: 'Đăng xuất' })).toBeVisible();
            }
            if (profile.name === 'zoom-200') {
                await expect(session.page.locator('button[data-admin-action="open-sidebar"]:visible').first()).toBeVisible();
                await session.page.locator('button[data-admin-action="open-sidebar"]:visible').first().click();
                await session.page.waitForTimeout(300);
                await session.page.locator('.admin-sidebar-footer__btn').filter({ hasText: 'Cài đặt admin' }).click();
                await expect(session.page).toHaveURL(/\/admin\/admin-settings$/);
                await waitRuntime(session.page);
                await assertNoOverflow(session.page, 'zoom-200 settings');
            }
            expect(session.errors, profile.name).toEqual([]);
        } finally {
            await session.context.close();
        }
    }

    // Font extremes 13/20, boundary buttons, keyboard operability and no overflow after resize.
    const fontSession = await openAdminContext(browser, { authState: auth.statePath });
    try {
        await gotoAdmin(fontSession.page, '/admin/admin-settings');
        const page = fontSession.page;
        const dec = page.locator('[data-admin-action="font-dec"]');
        const inc = page.locator('[data-admin-action="font-inc"]');
        await dec.click();
        await dec.click();
        await expect(page.locator('#admin-font-size-value')).toHaveText('13 px');
        await expect(dec).toBeDisabled();
        await expect(inc).toBeEnabled();
        expect(await page.evaluate(() => parseFloat(window.getComputedStyle(document.documentElement).fontSize))).toBe(13);
        await assertNoOverflow(page, 'font 13 settings');
        await page.setViewportSize({ width: 390, height: 844 });
        await page.waitForTimeout(250);
        await assertNoOverflow(page, 'font 13 mobile settings');
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.waitForTimeout(250);
        for (let i = 0; i < 7; i += 1) await inc.click();
        await expect(page.locator('#admin-font-size-value')).toHaveText('20 px');
        await expect(inc).toBeDisabled();
        await expect(dec).toBeEnabled();
        expect(await page.evaluate(() => parseFloat(window.getComputedStyle(document.documentElement).fontSize))).toBe(20);
        await page.setViewportSize({ width: 390, height: 844 });
        await page.waitForTimeout(250);
        await assertNoOverflow(page, 'font 20 mobile settings');
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.waitForTimeout(250);

        // Keyboard toggles draft controls.
        await dec.focus();
        await page.keyboard.press('Enter');
        await expect(page.locator('#admin-font-size-value')).toHaveText('19 px');
        await inc.focus();
        await page.keyboard.press('Space');
        await expect(page.locator('#admin-font-size-value')).toHaveText('20 px');
        await page.locator('[data-admin-action="cancel-settings"]').click();
        expect(fontSession.errors).toEqual([]);
    } finally {
        await fontSession.context.close();
    }

    // Keyboard focus visibility on overview and dialogs.
    const keySession = await openAdminContext(browser, { authState: auth.statePath });
    try {
        await gotoAdmin(keySession.page, '/admin');
        const focusSamples = [];
        for (let i = 0; i < 8; i += 1) {
            await keySession.page.keyboard.press('Tab');
            const sample = await keySession.page.evaluate(() => {
                const el = document.activeElement;
                if (!(el instanceof window.HTMLElement)) return null;
                const style = window.getComputedStyle(el);
                const rect = el.getBoundingClientRect();
                return {
                    tag: el.tagName,
                    outlined: style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0,
                    shadowed: style.boxShadow !== 'none',
                    inViewport: rect.width > 0 && rect.height > 0 && rect.right <= window.innerWidth + 1 && rect.bottom <= window.innerHeight + 1,
                };
            });
            if (sample) focusSamples.push(sample);
        }
        expect(focusSamples.some((sample) => sample.outlined || sample.shadowed)).toBeTruthy();
        expect(focusSamples.every((sample) => sample.inViewport)).toBeTruthy();
        await gotoAdmin(keySession.page, '/admin/admin-settings');
        await keySession.page.locator('[data-admin-action="open-restore"]').click();
        const restore = keySession.page.locator('#admin-restore-dialog');
        await expect(restore).toBeVisible();
        for (let i = 0; i < 4; i += 1) await keySession.page.keyboard.press('Tab');
        expect(await restore.evaluate((dialog) => dialog.contains(document.activeElement))).toBe(true);
        await restore.locator('[data-admin-action="cancel-restore"]').click();
        expect(keySession.errors).toEqual([]);
    } finally {
        await keySession.context.close();
    }

    // Reduced motion disables animations and transitions.
    const reduced = await openAdminContext(browser, { authState: auth.statePath, reducedMotion: 'reduce' });
    try {
        await gotoAdmin(reduced.page, '/admin');
        const motion = await reduced.page.evaluate(() => {
            const button = document.querySelector('.admin-seg-btn');
            const style = window.getComputedStyle(button);
            return {
                matches: window.matchMedia('(prefers-reduced-motion: reduce)').matches,
                animation: style.animationName,
                transition: style.transitionDuration,
            };
        });
        expect(motion.matches).toBe(true);
        expect(motion.animation).toBe('none');
        expect(parseFloat(motion.transition)).toBeLessThanOrEqual(0.001);
        expect(reduced.errors).toEqual([]);
    } finally {
        await reduced.context.close();
    }
});

test('Overview plots keep exact, distinct signed axes and accessible interactions', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name === 'tablet', 'Desktop and phone acceptance');
    const mobile = testInfo.project.name === 'mobile';
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 },
        isMobile: mobile,
        hasTouch: mobile,
        colorScheme: 'dark',
        reducedMotion: 'reduce',
    });
    try {
        await gotoAdmin(page);
        const plots = page.locator('[data-admin-plot]');
        await expect(plots).toHaveCount(2);
        await page.evaluate(() => document.fonts.ready);
        const initialHeights = await plots.evaluateAll(items => items.map(item => item.getBoundingClientRect().height));
        const profiles = [
            { series: [[0, 0, 0, 0], [0, 21000, 0, 0]], ticks: [[0], [0, 7500, 15000, 22500]] },
            { series: [[0, 1, 0, 0], [0, 100000000, 0, 0]], ticks: [[0, 1], [0, 25000000, 50000000, 75000000, 100000000]] },
            { series: [[0, -20000, 30000, 0], [0, 999999999, 0, 0]], ticks: [[-30000, -15000, 0, 15000, 30000], [0, 250000000, 500000000, 750000000, 1000000000]] },
        ];
        for (const { series, ticks } of profiles) {
            // Inject only synthetic presentation data into this isolated fixture browser.
            // No backend or production records are changed.
            await plots.evaluateAll((items, values) => {
                items.forEach((item, index) => {
                    item.dataset.series = JSON.stringify(values[index]);
                    item.dataset.labels = JSON.stringify(values[index].map((value, day) =>
                        `0${day + 1}/12 · ${value.toLocaleString('vi-VN')}${index === 0 ? ' đ' : ' link'}`));
                    item.dataset.max = String(Math.max(1, ...values[index]));
                });
                window.dispatchEvent(new Event('resize'));
            }, series);
            for (let index = 0; index < series.length; index++) {
                const plot = plots.nth(index);
                const axis = plot.locator('text[data-axis-value]');
                await expect.poll(() => axis.evaluateAll(items => items.map(item => Number(item.dataset.axisValue)))).toEqual(ticks[index]);
                const labels = await axis.allTextContents();
                expect(new Set(labels).size).toBe(labels.length);
                const data = await plot.evaluate(el => {
                    const bounds = el.getBoundingClientRect();
                    const clipped = Array.from(el.querySelectorAll('svg text')).some(text => {
                        const rect = text.getBoundingClientRect();
                        return rect.left < bounds.left - 1 || rect.right > bounds.right + 1;
                    });
                    return { clipped, height: bounds.height, labels: JSON.parse(el.dataset.labels) };
                });
                expect(data.clipped).toBe(false);
                expectNear(data.height, initialHeights[index], 1, 'Overview plot height remains stable');
                const active = plot.locator('.admin-plot__active');
                const tip = plot.locator('.admin-plot__tip');
                await expect(active).toBeHidden();
                await expect(plot.locator('[data-zero-message]')).toHaveCount(series[index].every(value => value === 0) ? 1 : 0);
                await plot.focus();
                await plot.press('Home');
                await plot.press('ArrowRight');
                await expect(active).toBeVisible();
                await expect(tip).toHaveText(data.labels[1]);
                await expect(plot).toHaveAttribute('aria-valuetext', data.labels[1]);
                if (series[index][1] < 0) {
                    const zeroY = Number(await plot.locator('[data-axis-value="0"]').getAttribute('y')) - 3;
                    expect(Number(await active.locator('circle').getAttribute('cy'))).toBeGreaterThan(zeroY);
                }
                const x = await plot.evaluate(el => Number(el.dataset.plotLeft)
                    + (Number(el.dataset.plotRight) - Number(el.dataset.plotLeft)) * 2 / 3);
                if (mobile) await plot.tap({ position: { x, y: 25 } });
                else await plot.hover({ position: { x, y: 25 } });
                await expect(tip).toHaveText(data.labels[2]);
                await expect(plot).toHaveAttribute('aria-valuetext', data.labels[2]);
                const inside = await plot.evaluate(el => {
                    const bounds = el.getBoundingClientRect();
                    const tooltip = el.querySelector('.admin-plot__tip').getBoundingClientRect();
                    return tooltip.left >= bounds.left - 1 && tooltip.right <= bounds.right + 1;
                });
                expect(inside).toBe(true);
                await plot.blur();
                await expect(active).toBeHidden();
                await expect(tip).toBeHidden();
            }
            await assertNoOverflow(page, 'Overview plot');
        }
    } finally {
        await context.close();
    }
});

test('Overview chart labels stay inside signed gutters and short-range date ticks', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'mobile', 'Narrow phone and large-text chart acceptance');
    const profiles = [
        { width: 430, height: 932, font: 15, series: [0, 10000, 30000, 22000, 5000, 0, 30000], ticks: [0, 7500, 15000, 22500, 30000] },
        { width: 430, height: 932, font: 15, series: [-30000, 10000, -50000, 0, 30000, -8000, 45000], ticks: [-50000, -25000, 0, 25000, 50000] },
        { width: 320, height: 720, font: 20, series: [-2, -5, -11, -2, -3, -4, -1], ticks: [-12, -9, -6, -3, 0] },
    ];
    for (const profile of profiles) {
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath,
            viewport: { width: profile.width, height: profile.height },
            isMobile: true,
            hasTouch: true,
            colorScheme: 'dark',
            reducedMotion: 'reduce',
        });
        try {
            await context.addInitScript(font => {
                const key = 'shopeeAdminPrefs:v1:admin:1';
                const stored = JSON.parse(localStorage.getItem(key) || '{}');
                stored.prefs = { ...stored.prefs, fontSize: font, density: 'standard' };
                localStorage.setItem(key, JSON.stringify(stored));
            }, profile.font);
            await gotoAdmin(page);
            await page.evaluate(() => document.fonts.ready);
            await expect.poll(() => page.evaluate(() => parseFloat(window.getComputedStyle(document.documentElement).fontSize))).toBe(profile.font);
            const plot = page.locator('[data-admin-plot]').first();
            await plot.evaluate((el, series) => {
                el.dataset.series = JSON.stringify(series);
                el.dataset.labels = JSON.stringify(series.map((value, index) =>
                    `${24 + index}/12 · ${value.toLocaleString('vi-VN')} đ`));
                el.dataset.max = String(Math.max(1, ...series));
                window.dispatchEvent(new Event('resize'));
            }, profile.series);
            await expect.poll(() => plot.locator('text[data-axis-value]').evaluateAll(items => items.map(item => Number(item.dataset.axisValue)))).toEqual(profile.ticks);
            await expect(plot.locator('svg text').filter({ hasText: '24/12' })).toBeVisible();
            const m = await plot.evaluate(el => {
                const svg = el.querySelector('svg');
                const bounds = svg.getBoundingClientRect();
                const axis = Array.from(svg.querySelectorAll('text[data-axis-value]'));
                const dates = Array.from(svg.querySelectorAll('text:not([data-axis-value]):not([data-zero-message])'));
                const rects = dates.map(text => text.getBoundingClientRect());
                return {
                    values: axis.map(text => Number(text.dataset.axisValue)),
                    axisLabels: axis.map(text => text.textContent),
                    dateLabels: dates.map(text => text.textContent),
                    clipped: [...axis, ...dates].some(text => {
                        const r = text.getBoundingClientRect();
                        return r.left < bounds.left - .5 || r.right > bounds.right + .5;
                    }),
                    collision: rects.some((r, index) => index > 0 && r.left < rects[index - 1].right + 3),
                    height: bounds.height,
                    bounds: [bounds.left, bounds.right, bounds.width],
                    textBounds: [...axis, ...dates].map(text => {
                        const rect = text.getBoundingClientRect();
                        const style = window.getComputedStyle(text);
                        return {
                            text: text.textContent,
                            left: rect.left,
                            right: rect.right,
                            advance: text.getComputedTextLength(),
                            font: style.font,
                            numeric: style.fontVariantNumeric,
                            anchor: text.getAttribute('text-anchor'),
                        };
                    }),
                };
            });
            const diagnostic = JSON.stringify({ profile, ...m });
            expect(m.clipped, diagnostic).toBe(false);
            expect(m.collision, diagnostic).toBe(false);
            expect(new Set(m.axisLabels).size).toBe(m.axisLabels.length);
            expect(m.values).toContain(0);
            expect(m.dateLabels.at(0)).toBe('24/12');
            expect(m.dateLabels.at(-1)).toBe('30/12');
            expect(m.height).toBe(132);
            await assertNoOverflow(page, 'Overview stress chart');
        } finally {
            await context.close();
        }
    }
});
