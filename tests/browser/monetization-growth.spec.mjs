import { expect, test } from '@playwright/test';
import { join } from 'node:path';

const FIXTURE_PASSWORD = 'browser-fixture-123';

function adminOriginFrom(baseURL) {
    const origin = new URL(baseURL);
    if (origin.hostname === '127.0.0.1') {
        origin.hostname = 'localhost';
    }
    return origin;
}

async function captureShot(page, testInfo, filename) {
    const dir = process.env.MONETIZATION_QA_SCREENSHOT_DIR;
    const path = dir ? join(dir, filename) : testInfo.outputPath(filename);
    await page.screenshot({ path });
}

async function assertNoHorizontalOverflow(page, label) {
    const metrics = await page.evaluate(() => ({
        scrollWidth: document.documentElement.scrollWidth,
        innerWidth: window.innerWidth,
    }));
    expect(
        metrics.scrollWidth,
        `${label} horizontal overflow (${metrics.scrollWidth} > ${metrics.innerWidth})`,
    ).toBeLessThanOrEqual(metrics.innerWidth);
}

async function auditCustomerPage(page, label, { check320 = false } = {}) {
    await expect(page.locator('main h1')).toBeVisible();
    await page.evaluate(() => document.fonts.ready);

    const findings = await page.evaluate(() => {
        const visible = (el) => !!el.getClientRects().length
            && !el.closest('[inert],[aria-hidden="true"]')
            && window.getComputedStyle(el).visibility !== 'hidden';
        const controls = [
            ...document.querySelectorAll(
                'main button:not([disabled]),main a[href],main input:not([type="hidden"]):not([disabled]),main select:not([disabled]),main textarea:not([disabled])',
            ),
        ].filter(visible);
        const unnamed = controls
            .filter((el) => !(
                el.getAttribute('aria-label')
                || el.getAttribute('aria-labelledby')
                || el.labels?.length
                || el.textContent.trim()
                || el.getAttribute('title')
                || el.querySelector('img[alt]:not([alt=""])')
            ))
            .map((el) => ({
                tag: el.tagName,
                id: el.id,
                name: el.getAttribute('name'),
                className: el.className,
            }));
        const ids = [...document.querySelectorAll('[id]')].map((el) => el.id);
        const emptyImgs = [...document.querySelectorAll('img')].filter((img) => {
            const raw = img.getAttribute('src');
            return raw === '' || raw === null;
        }).length;
        return {
            overflow: document.documentElement.scrollWidth > innerWidth,
            headings: document.querySelectorAll('main h1').length,
            duplicateIds: [...new Set(ids.filter((id, i) => ids.indexOf(id) !== i))],
            unnamed,
            emptyImgs,
        };
    });

    expect(findings.overflow, `${label} overflow`).toBe(false);
    expect(findings.headings, `${label} main h1 count`).toBe(1);
    expect(findings.duplicateIds, `${label} duplicate IDs`).toEqual([]);
    expect(findings.unnamed, `${label} unnamed controls`).toEqual([]);
    expect(findings.emptyImgs, `${label} empty <img src="">`).toBe(0);

    if (check320) {
        const original = page.viewportSize();
        await page.setViewportSize({ width: 320, height: 720 });
        await assertNoHorizontalOverflow(page, `${label} @320px`);
        await page.setViewportSize(original);
    }
}

async function signInCustomer(page, email) {
    await page.goto('/login');
    await page.locator('[name=email]').fill(email);
    await page.locator('[name=password]').fill(FIXTURE_PASSWORD);
    await Promise.all([
        page.waitForURL(/\/$/),
        page.getByRole('main').getByRole('button', { name: 'Đăng nhập', exact: true }).click(),
    ]);
}

async function signInAdmin(page, origin, email) {
    const adminUrl = (path = '') => new URL('/admin' + path, origin).href;
    await page.addInitScript(() => {
        if (window.location.pathname.startsWith('/admin/login')) {
            Object.defineProperty(window, 'PublicKeyCredential', {
                value: undefined,
                configurable: true,
            });
        }
    });

    await page.goto(adminUrl('/login'));
    await page.getByLabel('Email quản trị').fill(email);
    await page.getByRole('button', { name: 'Tiếp tục' }).click();

    const passwordInput = page.locator('input[autocomplete=current-password]');
    const tryOtherMethod = page.getByRole('button', { name: 'Thử cách khác' });
    await expect
        .poll(
            async () => {
                if (await passwordInput.isVisible()) {
                    return true;
                }
                if ((await tryOtherMethod.isVisible()) && (await tryOtherMethod.isEnabled())) {
                    await tryOtherMethod.click({ timeout: 1_000 }).catch(() => {});
                }
                return passwordInput.isVisible();
            },
            { timeout: 15_000 },
        )
        .toBe(true);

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

    const nudge = page.locator('.fi-no-notification', { hasText: 'Đăng nhập an toàn hơn với passkey' });
    if (await nudge.isVisible({ timeout: 2_000 }).catch(() => false)) {
        await nudge.getByRole('button', { name: 'Đóng thông báo' }).click();
        await expect(nudge).toHaveCount(0);
    }
}

async function submitFilamentCreateForm(page, urlRegex) {
    const createBtn = page.getByRole('button', { name: 'Tạo', exact: true });
    await expect(createBtn).toBeVisible();
    await createBtn.click();
    await expect(page).toHaveURL(urlRegex, { timeout: 15_000 });
}

async function ensureSwitchState(page, label, desired) {
    const toggle = page.getByRole('switch', { name: label });
    await expect(toggle).toBeVisible();
    const current = (await toggle.getAttribute('aria-checked')) === 'true';
    if (current !== desired) {
        await toggle.click();
        await expect(toggle).toHaveAttribute('aria-checked', desired ? 'true' : 'false');
    }
}

async function saveManageSettingsSection(page, expectedToastText) {
    await page.getByRole('button', { name: 'Lưu cài đặt' }).click();
    const confirmDialog = page.getByRole('alertdialog', { name: 'Xác nhận thao tác quản trị' });
    await expect(confirmDialog.getByRole('heading', { name: 'Xác nhận thao tác quản trị' })).toBeVisible();
    const confirmPw = confirmDialog.getByLabel('Mật khẩu quản trị hiện tại');
    if (await confirmPw.isVisible().catch(() => false)) {
        await confirmPw.fill(FIXTURE_PASSWORD);
    }
    await confirmDialog.getByRole('button', { name: 'Xác nhận', exact: true }).click();
    await expect(page.getByText(expectedToastText, { exact: true })).toBeVisible({ timeout: 15_000 });
}

async function resetManageSettingsSection(page, adminUrl, section, expectedToastPrefix) {
    await page.goto(adminUrl(`/manage-settings/${section}`));
    const resetBtn = page.getByRole('button', { name: 'Khôi phục mặc định mục này' });
    await expect(resetBtn).toBeVisible();
    await resetBtn.click();
    const dialog = page.getByRole('alertdialog', { name: 'Khôi phục mặc định mục này?' });
    await expect(dialog.getByRole('heading', { name: 'Khôi phục mặc định mục này?' })).toBeVisible();
    const pw = dialog.getByLabel('Mật khẩu quản trị hiện tại');
    if (await pw.isVisible().catch(() => false)) {
        await pw.fill(FIXTURE_PASSWORD);
    }
    await dialog.getByRole('button', { name: 'Khôi phục mặc định', exact: true }).click();
    await expect(page.getByText(expectedToastPrefix)).toBeVisible({ timeout: 15_000 });
}

async function enableMonetizationAndSeedViaAdmin(page, origin) {
    const adminUrl = (path = '') => new URL('/admin' + path, origin).href;

    // 1. Enable Referral & Affiliate section
    await page.goto(adminUrl('/manage-settings/referral'));
    await expect(page.getByRole('heading', { name: 'Giới thiệu & CTV', exact: true, level: 1 })).toBeVisible();
    await ensureSwitchState(page, 'Bật chương trình Giới thiệu & Cộng tác viên', true);
    await saveManageSettingsSection(page, 'Đã lưu Giới thiệu & CTV');

    // 2. Enable VIP & configure VietQR receiving bank in ManageSettings
    await page.goto(adminUrl('/manage-settings/vip_membership'));
    await expect(page.getByRole('heading', { name: 'Gói VIP & VietQR', exact: true, level: 1 })).toBeVisible();
    await ensureSwitchState(page, 'Bật tính năng thành viên VIP', true);
    await ensureSwitchState(page, 'Cho phép đổi số dư ví khả dụng sang VIP', true);
    await ensureSwitchState(page, 'Cho phép thanh toán VIP qua chuyển khoản VietQR', true);

    const vipStatusBanner = page.locator('.shopee-admin-settings__status');
    const bankAccountMissing = await page.getByText('Chưa cấu hình số tài khoản ngân hàng nhận thanh toán VIP.').isVisible().catch(() => false);
    const bankUnselected = await page.getByRole('button', { name: 'Ngân hàng nhận thanh toán VIP' }).filter({ hasText: 'Chọn ngân hàng nhận VietQR' }).isVisible().catch(() => false);
    if (bankAccountMissing || bankUnselected) {
        const bankWrapper = page.locator('.fi-fo-field').filter({ hasText: 'Ngân hàng nhận thanh toán VIP' }).first();
        await bankWrapper.locator('[role="combobox"], .fi-select-input-btn, button').first().click();
        const bankSearch = bankWrapper.locator('input[type="search"], input[role="combobox"]').first();
        if (await bankSearch.isVisible({ timeout: 2_000 }).catch(() => false)) {
            await bankSearch.fill('Vietcombank');
        }
        await page.getByRole('option', { name: /VCB|Vietcombank/i }).first().click();

        if (bankAccountMissing) {
            await page.getByLabel('Số tài khoản ngân hàng nhận VIP', { exact: true }).fill('102030405060');
        }
        await page.getByLabel('Tên chủ tài khoản nhận VIP', { exact: true }).fill('CONG TY HOAN TIEN SHOPEE');
    }
    await saveManageSettingsSection(page, 'Đã lưu Gói VIP & VietQR');
    await expect(vipStatusBanner).toContainText('đã cấu hình đầy đủ');
    await expect(page.getByLabel('Số tài khoản ngân hàng nhận VIP', { exact: true })).toHaveValue('');

    // 3. Enable Promo Codes, Flash Deals & Missions
    await page.goto(adminUrl('/manage-settings/promotions_missions'));
    await expect(page.getByRole('heading', { name: 'Khuyến mãi & Nhiệm vụ', exact: true, level: 1 })).toBeVisible();
    await ensureSwitchState(page, 'Bật nhập Mã ưu đãi', true);
    await ensureSwitchState(page, 'Bật chiến dịch Giờ vàng tăng hoàn tiền', true);
    await ensureSwitchState(page, 'Bật Điểm danh & Nhiệm vụ thành viên', true);
    await saveManageSettingsSection(page, 'Đã lưu Khuyến mãi & Nhiệm vụ');

    // 4. Ensure 3 clean VIP plans exist via VipPlanResource CRUD (zero duplicated perks, no fake original price on VIP Tháng).
    await page.goto(adminUrl('/vip-plans'));
    await expect(page.getByRole('heading', { name: 'Gói VIP', exact: true, level: 1 })).toBeVisible();
    const plansToSeed = [
        {
            name: 'VIP Tháng',
            slug: 'vip-thang',
            tagline: 'Khởi đầu linh hoạt cho người mua sắm online thường xuyên',
            badge: 'Trải nghiệm',
            days: '30',
            price: '49000',
            originalPrice: '',
            boost: '5',
            cap: '100000',
            order: '1',
            popular: false,
        },
        {
            name: 'VIP Quý',
            slug: 'vip-quy',
            tagline: 'Tối ưu chi phí & ưu tiên duyệt rút cho khách săn sale đều đặn',
            badge: 'Phổ biến nhất',
            days: '90',
            price: '99000',
            originalPrice: '147000',
            boost: '8',
            cap: '250000',
            order: '2',
            popular: true,
        },
        {
            name: 'VIP Năm',
            slug: 'vip-nam',
            tagline: 'Mức thưởng cao nhất cả năm cho người mua sắm online thường xuyên',
            badge: 'Tiết kiệm nhất',
            days: '365',
            price: '299000',
            originalPrice: '588000',
            boost: '10',
            cap: '500000',
            order: '3',
            popular: false,
        },
    ];
    const existingPlansText = (await page.locator('main').textContent()) || '';
    for (const plan of plansToSeed) {
        if (existingPlansText.includes(plan.name)) continue;
        await page.goto(adminUrl('/vip-plans/create'));
        await page.getByLabel('Tên gói VIP').fill(plan.name);
        await page.getByLabel('Mã định danh (slug)').fill(plan.slug);
        await page.getByLabel('Mô tả ngắn (tagline)').fill(plan.tagline);
        await page.getByLabel('Nhãn nổi bật (badge)').fill(plan.badge);
        await page.getByLabel('Thời hạn gói').fill(plan.days);
        await page.getByLabel('Giá bán (VNĐ)').fill(plan.price);
        if (plan.originalPrice !== '') {
            await page.getByLabel('Giá gốc gạch ngang (tùy chọn)').fill(plan.originalPrice);
        }
        await page.getByLabel('Tăng tỷ lệ hoàn tiền').fill(plan.boost);
        await page.getByLabel('Trần thưởng thêm / tháng').fill(plan.cap);
        await page.getByLabel('Thứ tự hiển thị').fill(plan.order);
        if (plan.popular) {
            await page.getByRole('switch', { name: 'Đánh dấu gói phổ biến' }).click();
        }
        await submitFilamentCreateForm(page, /\/admin\/vip-plans\/\d+\/edit$/);
    }

    // 5. Ensure test promo code QABOOST5 exists via PromoCodeResource CRUD.
    await page.goto(adminUrl('/promo-codes'));
    await expect(page.getByRole('heading', { name: /^Mã khuyến mãi$/i, level: 1 })).toBeVisible();
    const existingPromosText = (await page.locator('main').textContent()) || '';
    if (!existingPromosText.includes('QABOOST5')) {
        await page.goto(adminUrl('/promo-codes/create'));
        const form = page.locator('main');
        await form.getByRole('textbox', { name: 'Mã khuyến mãi', exact: true }).fill('QABOOST5');
        await form.getByRole('textbox', { name: 'Tên chương trình', exact: true }).fill('Ưu đãi kiểm thử tăng hoàn 5%');
        await form.getByRole('textbox', { name: 'Phần trăm tăng hoàn tiền (%)', exact: true }).fill('5');
        await form.getByRole('spinbutton', { name: 'Số lượt tối đa / thành viên', exact: true }).fill('5');
        await submitFilamentCreateForm(page, /\/admin\/promo-codes\/\d+\/edit$/);
    }

    // 6. Ensure missions exist via MissionResource CRUD.
    await page.goto(adminUrl('/missions'));
    await expect(page.getByRole('heading', { name: /^Nhiệm vụ thành viên$/i, level: 1 })).toBeVisible();
    const existingMissionsText = (await page.locator('main').textContent()) || '';
    const missionsToSeed = [
        {
            title: 'Liên kết Bot Telegram',
            key: 'link-telegram',
            description: 'Kết nối tài khoản Telegram để nhận thông báo đơn hàng và nhận ngay vé tăng +5% hoàn tiền.',
            type: 'link_telegram',
            rewardType: 'boost_ticket',
            rewardValue: '5',
            order: '1',
        },
        {
            title: 'Đơn hàng hoàn tiền đầu tiên',
            key: 'first-unlocked-order',
            description: 'Hoàn thành đơn hàng mua sắm đầu tiên được cộng ví để nhận thưởng 3.000đ.',
            type: 'first_unlocked_order',
            rewardType: 'wallet_bonus',
            rewardValue: '3000',
            order: '2',
        },
    ];
    for (const mission of missionsToSeed) {
        if (existingMissionsText.includes(mission.title)) continue;
        await page.goto(adminUrl('/missions/create'));
        const form = page.locator('main');
        await form.getByRole('textbox', { name: 'Tên nhiệm vụ', exact: true }).fill(mission.title);
        await form.getByRole('textbox', { name: 'Khóa định danh (key)', exact: true }).fill(mission.key);
        await form.getByRole('textbox', { name: 'Mô tả điều kiện & phần thưởng', exact: true }).fill(mission.description);
        await form.getByRole('combobox', { name: 'Loại nhiệm vụ', exact: true }).selectOption(mission.type);
        await form.getByRole('spinbutton', { name: 'Thứ tự hiển thị', exact: true }).fill(mission.order);
        await form.getByRole('combobox', { name: 'Loại phần thưởng', exact: true }).selectOption(mission.rewardType);
        const valueLabel = mission.rewardType === 'boost_ticket'
            ? 'Phần trăm tăng hoàn tiền (%)'
            : 'Số tiền thưởng vào ví (VNĐ)';
        await form.getByRole('textbox', { name: valueLabel, exact: true }).fill(mission.rewardValue);
        await submitFilamentCreateForm(page, /\/admin\/missions\/\d+\/edit$/);
    }
}

async function restoreDefaultOffMonetization(page, origin) {
    const adminUrl = (path = '') => new URL('/admin' + path, origin).href;
    await resetManageSettingsSection(page, adminUrl, 'referral', 'Đã khôi phục mặc định mục Giới thiệu & CTV');
    await resetManageSettingsSection(page, adminUrl, 'vip_membership', 'Đã khôi phục mặc định mục Gói VIP & VietQR');
    await resetManageSettingsSection(page, adminUrl, 'promotions_missions', 'Đã khôi phục mặc định mục Khuyến mãi & Nhiệm vụ');
}

function formatDatetimeLocal(date) {
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Asia/Ho_Chi_Minh',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            hourCycle: 'h23',
        })
            .formatToParts(date)
            .map(({ type, value }) => [type, value]),
    );
    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

test.describe.serial('monetization & growth E2E (default OFF + opt-in ON, desktop & mobile)', () => {
    test('default OFF state: clean nav, 3-pillar trust strip, full-flow /san-deal (CLS < 0.05), slim cookie bar, pure /wallet, and 404 on disabled routes', async ({ page }, testInfo) => {
        test.skip(testInfo.project.name === 'tablet', 'Covered by desktop 1440x960 and mobile 390x844/320px');
        test.setTimeout(90_000);

        const isMobile = testInfo.project.name === 'mobile';
        await page.setViewportSize(isMobile ? { width: 390, height: 844 } : { width: 1440, height: 960 });

        const pageErrors = [];
        const consoleErrors = [];
        page.on('pageerror', (error) => pageErrors.push(error.message));
        page.on('console', (message) => {
            if (message.type() === 'error') {
                consoleErrors.push(message.text());
            }
        });

        // 1. Guest homepage /: exact 7-link nav (NO VIP, NO Giới thiệu), 3-pillar trust strip, NO flash banner, slim privacy bar
        const homeResp = await page.goto('/');
        expect(homeResp.status()).toBe(200);
        await auditCustomerPage(page, `${testInfo.project.name} / (default OFF)`, { check320: isMobile });

        const guestNavLinks = page.locator(isMobile ? '#site-menu .site-menu-nav > a' : '.desktop-nav > a');
        await expect(guestNavLinks).toHaveCount(7);
        const guestNavTexts = await guestNavLinks.allTextContents();
        expect(guestNavTexts.join(' | ')).not.toContain('VIP');
        expect(guestNavTexts.join(' | ')).not.toContain('Giới thiệu');

        await expect(page.locator('.sp-trust-strip .sp-trust-item')).toHaveCount(3);
        await expect(page.locator('.sp-trust-strip')).toContainText('Miễn phí 100%, không thu phí ẩn');
        await expect(page.locator('.sp-trust-strip')).toContainText('Rút về ngân hàng 0đ phí');
        await expect(page.locator('.sp-trust-strip')).toContainText('Giữ nguyên giá & voucher mua sắm');
        await expect(page.locator('.growth-flash-banner')).toHaveCount(0);

        await captureShot(page, testInfo, isMobile ? 'mobile-home.png' : 'desktop-home.png');

        // Verify slim privacy consent bar does not obscure mobile viewport (< 15% of 844px = 127px) and has >=44px controls.
        const consentRoutePattern = /http:\/\/127\.0\.0\.1:\d+\/(?:\?.*)?$/;
        await page.route(consentRoutePattern, async (route) => {
            const response = await route.fetch();
            const url = new URL(route.request().url());
            const html = (await response.text()).replace(
                '</head>',
                `<meta data-seo name="analytics-id" content="G-SLIMTEST1"><meta data-seo name="analytics-page" content="${url.origin}/"></head>`,
            );
            await route.fulfill({ response, body: html });
        });
        await page.goto('/');
        const consentBar = page.locator('[data-analytics-consent]');
        await expect(consentBar).toBeVisible();
        const barBox = await consentBar.boundingBox();
        if (isMobile) {
            expect(barBox.height, `Slim cookie bar height (${barBox.height}px) must stay < 15% of 844px viewport`).toBeLessThan(127);
        }
        const consentBtnHeights = await consentBar.locator('button').evaluateAll((els) => els.map((el) => el.getBoundingClientRect().height));
        expect(Math.min(...consentBtnHeights)).toBeGreaterThanOrEqual(44);
        await page.unroute(consentRoutePattern);

        // 2. /san-deal: full-flow layout with NO 598px nested clipping and CLS < 0.05
        await page.addInitScript(() => {
            window.__qaCls = 0;
            if (typeof window.PerformanceObserver === 'function') {
                new window.PerformanceObserver((list) => {
                    for (const entry of list.getEntries()) {
                        if (!entry.hadRecentInput) {
                            window.__qaCls += entry.value;
                        }
                    }
                }).observe({ type: 'layout-shift', buffered: true });
            }
        });
        const dealsResp = await page.goto('/san-deal');
        expect(dealsResp.status()).toBe(200);
        await auditCustomerPage(page, `${testInfo.project.name} /san-deal`, { check320: isMobile });
        const dealsCls = await page.evaluate(() => window.__qaCls ?? 0);
        expect(dealsCls, `${testInfo.project.name} /san-deal CLS`).toBeLessThan(0.05);

        // Verify populated full-flow product catalog: NO 598px nested scroll clipping, natural grid expansion, CLS < 0.05
        const sampleProducts = [
            { name: 'Tai nghe Bluetooth Chống Ồn Chủ Động ANC Pin 40 Giờ', price: '459.000đ', cb: '27.500đ', rating: '4,9', sold: '12,4k', bg: '#f1ebe4', fg: '#7c4a2d', label: 'ANC' },
            { name: 'Bình Giữ Nhiệt Inox 316 Lock&Lock 800ml Nắp Bật', price: '319.000đ', cb: '19.100đ', rating: '4,9', sold: '8,2k', bg: '#e8eff4', fg: '#2f5d7c', label: '316' },
            { name: 'Bàn Phím Cơ Không Dây Layout 75% Hotswap 3 Mode', price: '890.000đ', cb: '44.500đ', rating: '4,8', sold: '3,9k', bg: '#ecebe8', fg: '#3f3b37', label: '75%' },
            { name: 'Kem Chống Nắng Phổ Rộng SPF50+ PA++++ 50ml', price: '285.000đ', cb: '22.800đ', rating: '4,9', sold: '41,2k', bg: '#f5efe6', fg: '#9a5b25', label: 'SPF50' },
            { name: 'Áo Khoác Gió Chống Nắng UV UPF50+ Thoáng Khí', price: '249.000đ', cb: '17.400đ', rating: '4,8', sold: '19,6k', bg: '#e9f0ec', fg: '#2b6a4f', label: 'UPF50' },
            { name: 'Sạc Dự Phòng 20000mAh Sạc Nhanh PD 22.5W Kèm Cáp', price: '369.000đ', cb: '18.400đ', rating: '4,9', sold: '25,1k', bg: '#ede9f2', fg: '#534372', label: '22.5W' },
            { name: 'Nồi Chiên Không Dầu 6L Công Suất 1500W Lòng Chống Dính', price: '1.190.000đ', cb: '59.500đ', rating: '4,9', sold: '6,7k', bg: '#f3ece7', fg: '#7c3c24', label: '6.0L' },
            { name: 'Balo Laptop 15.6 Inch Chống Nước Tối Giản Công Sở', price: '345.000đ', cb: '24.100đ', rating: '4,8', sold: '9,4k', bg: '#eaedf0', fg: '#394b5e', label: '15.6"' },
            { name: 'Đèn Bàn Học LED Chống Cận 3 Chế Độ Ánh Sáng', price: '215.000đ', cb: '15.000đ', rating: '4,9', sold: '14,8k', bg: '#f5f2e6', fg: '#806420', label: 'LED' },
            { name: 'Máy Xay Sinh Tố Cầm Tay 6 Lưỡi Dao Sạc Type-C', price: '279.000đ', cb: '16.700đ', rating: '4,8', sold: '11,3k', bg: '#e8f2ee', fg: '#246652', label: 'USB-C' },
        ];
        const dealCardsHtml = sampleProducts.map((item, idx) => {
            const thumbSvg = encodeURIComponent(
                `<svg xmlns="http://www.w3.org/2000/svg" width="240" height="240" viewBox="0 0 240 240"><rect width="240" height="240" fill="${item.bg}"/><rect x="44" y="44" width="152" height="152" rx="22" fill="#ffffff" fill-opacity="0.72" stroke="${item.fg}" stroke-opacity="0.18" stroke-width="2"/><text x="120" y="128" text-anchor="middle" font-family="system-ui,sans-serif" font-size="28" font-weight="700" fill="${item.fg}">${item.label}</text></svg>`,
            );
            return `<article class="sp-card" data-deal-card data-deal-key="100:${idx + 1}">
                <button type="button" class="sp-card-link" data-deal-preview disabled>
                    <span class="sp-card-media"><img src="data:image/svg+xml,${thumbSvg}" alt="${item.name}" width="240" height="240" class="sp-card-img"></span>
                    <span class="sp-card-body">
                        <span class="sp-card-title">${item.name}</span>
                        <strong class="sp-price num-tabular">${item.price}</strong>
                        <span class="sp-card-tags"><span class="sp-cashback-tag num-tabular">Hoàn ~${item.cb}</span></span>
                        <span class="sp-card-meta"><span class="sp-sold num-tabular">★ ${item.rating} · Đã bán ${item.sold}</span></span>
                    </span>
                </button>
                <div class="sp-card-foot">
                    <a href="https://shopee.vn/product/100/${idx + 1}" target="_blank" rel="noopener noreferrer nofollow sponsored" class="sp-open-btn"><span data-deal-go-label>Mở Shopee</span></a>
                    <button type="button" class="sp-copy-btn" aria-label="Sao chép link ${item.name}"><svg class="ui-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg></button>
                </div>
            </article>`;
        }).join('');
        const dealsPartialPattern = /\/san-deal\?.*partial=1/;
        await page.route(dealsPartialPattern, (route) => route.fulfill({
            contentType: 'text/html; charset=utf-8',
            body: `<form class="sp-search-bar" action="/san-deal" role="search">
                    <div class="sp-search-field"><input type="search" class="sp-search-input" name="q" placeholder="Tìm deal..." aria-label="Tìm kiếm ưu đãi mua sắm"></div>
                    <button class="sp-search-btn" type="submit"><span>Tìm</span></button>
                </form>
                <div class="sp-storefront">
                    <aside class="sp-sidebar" aria-label="Bộ lọc tìm kiếm">
                        <details class="sp-filter-disclosure" open>
                            <summary>Bộ lọc</summary>
                            <div data-deals-filter-home>
                                <form class="sp-price-form sp-deals-filter-form" action="/san-deal">
                                    <div class="sp-filter-group"><label class="sp-filter-title" for="qa-deal-cat">Danh mục</label><select id="qa-deal-cat" class="field-input"><option>Tất cả danh mục</option><option>Điện tử &amp; Phụ kiện</option><option>Nhà cửa &amp; Đời sống</option></select></div>
                                    <fieldset class="sp-filter-group"><legend class="sp-filter-title">Đánh giá</legend><label class="sp-filter-radio"><input type="radio" name="rating_min" checked> Tất cả</label><label class="sp-filter-radio"><input type="radio" name="rating_min" value="4.8"> Từ 4.8 ★</label></fieldset>
                                    <div class="sp-filter-actions"><a href="/san-deal" class="btn btn-secondary">Đặt lại</a><button class="btn btn-primary" type="submit">Áp dụng</button></div>
                                </form>
                            </div>
                        </details>
                    </aside>
                    <div class="sp-main">
                        <div class="sp-sort-bar"><label class="sp-sort-label" for="qa-deal-sort">Sắp xếp</label><select id="qa-deal-sort" class="sp-sort-select"><option>Phổ biến</option><option>Tỷ lệ hoàn cao</option></select><button type="button" class="btn btn-secondary sp-filter-trigger" data-deals-filter-open hidden>Bộ lọc</button></div>
                        <div class="deals-result-region" data-deals-results><div class="sp-grid">${dealCardsHtml}</div></div>
                    </div>
                </div>`,
        }));
        await page.locator('[data-deals-root] [data-ajax-tabs] a[data-deals-tab="products"]').click();
        await expect(page.locator('[data-deal-card]')).toHaveCount(10);
        await auditCustomerPage(page, `${testInfo.project.name} /san-deal (populated grid)`, { check320: isMobile });
        const dealsLayout = await page.evaluate(() => {
            const region = document.querySelector('[data-deals-results]');
            const style = region ? window.getComputedStyle(region) : null;
            return {
                overflowY: style ? style.overflowY : 'visible',
                maxHeight: style ? style.maxHeight : 'none',
                height: region ? Math.round(region.getBoundingClientRect().height) : 0,
            };
        });
        expect(dealsLayout.overflowY).toBe('visible');
        expect(dealsLayout.maxHeight).toBe('none');
        expect(dealsLayout.height, 'Full-flow grid must expand past old 598px clip').toBeGreaterThan(620);
        await captureShot(page, testInfo, isMobile ? 'mobile-deals.png' : 'desktop-deals.png');
        await page.unroute(dealsPartialPattern);

        // 3. /ma-giam-gia clean rendering (stub fixture cf.shopee.vn artwork so CI never hits external DNS)
        const voucherArtworkPattern = 'https://cf.shopee.vn/voucher-artwork-*.png';
        const transparentPng = Buffer.from(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=',
            'base64',
        );
        await page.route(voucherArtworkPattern, (route) => route.fulfill({
            contentType: 'image/png',
            body: transparentPng,
        }));
        const vouchersResp = await page.goto('/ma-giam-gia');
        expect(vouchersResp.status()).toBe(200);
        await auditCustomerPage(page, `${testInfo.project.name} /ma-giam-gia`, { check320: isMobile });
        if (!isMobile) {
            await captureShot(page, testInfo, 'desktop-vouchers.png');
        }
        await page.unroute(voucherArtworkPattern);

        // 4. Guest /register has ZERO unsolicited referral input when referral is OFF
        const regResp = await page.goto('/register');
        expect(regResp.status()).toBe(200);
        await expect(page.locator('#register_referral_code')).toHaveCount(0);
        await expect(page.locator('.auth-ref-disclosure')).toHaveCount(0);

        // 5. Guest gets strict 404 on /vip, /moi-ban, /nhiem-vu when OFF
        for (const disabledPath of ['/vip', '/moi-ban', '/nhiem-vu']) {
            const resp = await page.request.get(disabledPath, { maxRedirects: 0 });
            expect(resp.status(), `Guest ${disabledPath} must return 404 when OFF`).toBe(404);
        }

        // 6. Member: clean 5-link nav (NO VIP, NO Giới thiệu), pure /wallet (NO growth-wallet-strip), 404 on disabled routes
        const memberEmail = `browser-google-${testInfo.project.name}@example.test`;
        await signInCustomer(page, memberEmail);

        const memberNavLinks = page.locator(isMobile ? '#site-menu .site-menu-nav > a' : '.desktop-nav > a');
        await expect(memberNavLinks).toHaveCount(5);
        const memberNavTexts = await memberNavLinks.allTextContents();
        expect(memberNavTexts.join(' | ')).not.toContain('VIP');
        expect(memberNavTexts.join(' | ')).not.toContain('Giới thiệu');

        for (const disabledPath of ['/vip', '/moi-ban', '/nhiem-vu']) {
            const resp = await page.request.get(disabledPath, { maxRedirects: 0 });
            expect(resp.status(), `Member ${disabledPath} must return 404 when OFF`).toBe(404);
        }

        const walletResp = await page.goto('/wallet');
        expect(walletResp.status()).toBe(200);
        await auditCustomerPage(page, `${testInfo.project.name} /wallet (default OFF)`, { check320: isMobile });
        await expect(page.locator('.growth-wallet-strip')).toHaveCount(0);
        await expect(page.locator('#viral-share-card-dialog')).toHaveCount(0);
        if (!isMobile) {
            await captureShot(page, testInfo, 'desktop-wallet.png');
        }

        expect(pageErrors, `Default OFF page errors: ${pageErrors.join('; ')}`).toEqual([]);
        expect(consoleErrors, `Default OFF console errors: ${consoleErrors.join('; ')}`).toEqual([]);
    });

    test('opt-in enabled state: admin executive profit & resources, /moi-ban guest+member, /vip single-CTA pricing & quote, /nhiem-vu, and quiet flash strip', async ({ page, context, browser, baseURL }, testInfo) => {
        test.skip(testInfo.project.name === 'tablet', 'Covered by desktop 1440x960 and mobile 390x844/320px');
        test.setTimeout(240_000);

        const isMobile = testInfo.project.name === 'mobile';
        const viewport = isMobile ? { width: 390, height: 844 } : { width: 1440, height: 960 };
        await page.setViewportSize(viewport);
        await context.grantPermissions(['clipboard-read', 'clipboard-write']);

        const origin = adminOriginFrom(baseURL);
        const adminUrl = (path = '') => new URL('/admin' + path, origin).href;
        const adminEmail = `browser-admin-${testInfo.project.name}@example.test`;
        const memberEmail = `browser-google-${testInfo.project.name}@example.test`;

        const pageErrors = [];
        const consoleErrors = [];
        page.on('pageerror', (error) => pageErrors.push(error.message));
        page.on('console', (message) => {
            if (message.type() === 'error') {
                consoleErrors.push(message.text());
            }
        });

        const adminContext = await browser.newContext({ viewport: { width: 1440, height: 960 }, reducedMotion: 'reduce' });
        const adminPage = await adminContext.newPage();
        const adminPageErrors = [];
        const adminConsoleErrors = [];
        adminPage.on('pageerror', (error) => adminPageErrors.push(`${adminPage.url()} :: ${error.message}`));
        adminPage.on('console', (message) => {
            if (message.type() === 'error') {
                adminConsoleErrors.push(message.text());
            }
        });

        let createdFlashEditUrl = null;
        try {
            // 1. Admin enables monetization flags & seeds plans/promo/missions via real Filament UI
            await signInAdmin(adminPage, origin, adminEmail);
            await assertNoHorizontalOverflow(adminPage, `${testInfo.project.name} /admin`);
            await enableMonetizationAndSeedViaAdmin(adminPage, origin);

            // Verify OperationsDashboard surfaces VIP & referral work rows when monetization is enabled
            await adminPage.goto(adminUrl(''));
            const overviewWork = adminPage.locator('[data-admin-page="overview"]');
            await expect(overviewWork.getByRole('link', { name: /Đơn VIP chờ thanh toán/ })).toBeVisible();
            await expect(overviewWork.getByRole('link', { name: /Lượt giới thiệu/ })).toBeVisible();

            // 2. Executive Profit Dashboard: separated monotone funnels + clean waterfall
            await adminPage.goto(adminUrl('/executive-profit'));
            await expect(adminPage.getByRole('heading', { name: 'Lợi nhuận & Tăng trưởng', exact: true, level: 1 })).toBeVisible();
            await expect(adminPage.locator('.shopee-admin-analytics__metric')).toHaveCount(6);
            await expect(adminPage.getByRole('heading', { name: 'Phễu hoàn tiền cốt lõi', exact: true })).toBeVisible();
            await expect(adminPage.getByRole('heading', { name: 'Phễu giới thiệu', exact: true })).toBeVisible();
            await expect(adminPage.getByRole('heading', { name: 'Kỳ báo cáo & Xuất dữ liệu', exact: true })).toBeVisible();
            await expect(adminPage.getByRole('heading', { name: 'Đối soát thác nước P&L & Rủi ro tăng trưởng', exact: true })).toBeVisible();
            await expect(adminPage.getByText('Truy thu (Clawback) thu hồi:')).toBeVisible();
            await assertNoHorizontalOverflow(adminPage, `${testInfo.project.name} /admin/executive-profit`);

            if (!isMobile) {
                await captureShot(adminPage, testInfo, 'desktop-executive-profit.png');
            }

            // Switch preset and verify URL sync
            await adminPage.getByRole('button', { name: '7 ngày', exact: true }).click();
            await expect(adminPage).toHaveURL(/[?&]preset=7d/);
            await adminPage.getByRole('button', { name: '30 ngày', exact: true }).click();
            await expect(adminPage).not.toHaveURL(/[?&]preset=7d/);

            // All Admin Monetization routes render cleanly with zero overflow
            const adminChecks = [
                ['/manage-settings/margin_guardrails', /^Biên (LN|lợi nhuận) & Ngân sách$/i, '100.000đ'],
                ['/manage-settings/referral', /^Giới thiệu & CTV$/i, 'Hạng Đồng (Bronze)'],
                ['/referrals', /^Lượt giới thiệu$/i, null],
                ['/referral-commissions', /^Hoa hồng giới thiệu$/i, null],
                ['/vip-plans', /^Gói VIP$/i, 'VIP Quý'],
                ['/vip-subscriptions', /^Đơn & Gói VIP$/i, null],
                ['/promo-codes', /^Mã khuyến mãi$/i, 'QABOOST5'],
                ['/flash-campaigns', /^Chiến dịch Flash Boost$/i, null],
                ['/missions', /^Nhiệm vụ thành viên$/i, 'Đơn hàng hoàn tiền đầu tiên'],
                ['/admin-audit-logs', /^Nhật ký kiểm toán$/i, null],
            ];
            for (const [path, heading, expectedText] of adminChecks) {
                await adminPage.goto(adminUrl(path));
                await expect(adminPage.getByRole('heading', { name: heading, level: 1 })).toBeVisible();
                if (expectedText) {
                    await expect(adminPage.locator('main')).toContainText(expectedText);
                }
                await assertNoHorizontalOverflow(adminPage, `${testInfo.project.name} /admin${path}`);
            }
            await expect(adminPage.locator('main a[href$="/admin/admin-audit-logs/create"]')).toHaveCount(0);
            await expect(adminPage.locator('.fi-ta-row').first()).toBeVisible();

            // 3. Guest /moi-ban explainer (no 4-tier MLM ladder, no VIP commission)
            const guestRefResp = await page.goto('/moi-ban');
            expect(guestRefResp.status()).toBe(200);
            await auditCustomerPage(page, `${testInfo.project.name} /moi-ban (guest)`, { check320: isMobile });
            await expect(page.locator('main h1')).toHaveText('Mời bạn bè');
            await expect(page.locator('.growth-ref-guest')).toBeVisible();
            await expect(page.locator('.growth-tier-ladder')).toHaveCount(0);
            await expect(page.locator('main')).toContainText('Cơ chế 1 cấp minh bạch');
            await expect(page.locator('main')).not.toContainText('hoa hồng khi bạn mua VIP');

            // 4. Member signs in -> /moi-ban flat 1-tier view (inline SVG QR, 2 share actions, NO 4-tier ladder)
            await signInCustomer(page, memberEmail);
            const refResp = await page.goto('/moi-ban');
            expect(refResp.status()).toBe(200);
            await auditCustomerPage(page, `${testInfo.project.name} /moi-ban (member)`, { check320: isMobile });
            await expect(page.locator('main h1')).toHaveText('Mời bạn bè');
            await expect(page.locator('.growth-tier-ladder')).toHaveCount(0);
            await expect(page.locator('.growth-share-actions > button')).toHaveCount(2);

            const qrSvg = page.locator('[data-qr-value] svg');
            await expect(qrSvg).toBeVisible();
            const qrPathD = await qrSvg.locator('path').getAttribute('d');
            expect(qrPathD && qrPathD.length).toBeGreaterThan(200);

            const shortLink = await page.locator('#ref-short-link').inputValue();
            const codeMatch = shortLink.match(/\/r\/([A-Z0-9]{4,16})$/i);
            expect(codeMatch, `Unexpected referral short link: ${shortLink}`).not.toBeNull();
            const referralCode = codeMatch[1];

            const copyLinkBtn = page.locator('[data-copy-target="#ref-short-link"]');
            await copyLinkBtn.click();
            await expect(copyLinkBtn.locator('[data-copy-label]')).toHaveText('Đã sao chép');
            expect(await page.evaluate(() => window.navigator.clipboard.readText())).toBe(shortLink);

            await captureShot(page, testInfo, isMobile ? 'mobile-moi-ban.png' : 'desktop-moi-ban.png');

            // 5. Public /r/{code} redirect + HttpOnly ref_attribution & sp_dev_id cookie + /register auto-applied pill vs collapsed <details>
            const directGuestContext = await browser.newContext({ baseURL, viewport, reducedMotion: 'reduce' });
            const directGuestPage = await directGuestContext.newPage();
            try {
                await directGuestPage.goto('/register');
                const disclosure = directGuestPage.locator('details.auth-ref-disclosure');
                await expect(disclosure).toBeVisible();
                expect(await disclosure.getAttribute('open')).toBeNull();
            } finally {
                await directGuestContext.close();
            }

            const guestContext = await browser.newContext({ baseURL, viewport, reducedMotion: 'reduce' });
            const guestPage = await guestContext.newPage();
            try {
                await guestPage.goto(`/r/${referralCode}`);
                await expect(guestPage).toHaveURL(/\/$/);
                const guestCookies = await guestContext.cookies();
                const attrCookie = guestCookies.find((cookie) => cookie.name === 'ref_attribution');
                expect(attrCookie, 'ref_attribution cookie should be captured on /r/{code}').toBeDefined();
                expect(attrCookie.httpOnly).toBe(true);
                const devCookie = guestCookies.find((cookie) => cookie.name === 'sp_dev_id');
                expect(devCookie, 'sp_dev_id HttpOnly device cookie should be issued').toBeDefined();
                expect(devCookie.httpOnly).toBe(true);

                // Open-redirect defense
                await guestPage.goto(`/r/${referralCode}?to=https://evil.example/phish`);
                expect(new URL(guestPage.url()).origin).toBe(new URL(baseURL).origin);
                expect(new URL(guestPage.url()).pathname).toBe('/');

                const regResp = await guestPage.goto('/register');
                expect(regResp.status()).toBe(200);
                await auditCustomerPage(guestPage, `${testInfo.project.name} /register (attributed)`, { check320: isMobile });
                await expect(guestPage.locator('.auth-ref-applied')).toContainText(referralCode);
                await expect(guestPage.locator('input[type="hidden"][name="referral_code"]')).toHaveValue(referralCode);
            } finally {
                await guestContext.close();
            }

            // 6. /vip — Single CTA per card, zero duplicated perks, worked VND table & FAQ, live /vip/quote dialog
            const vipResp = await page.goto('/vip');
            expect(vipResp.status()).toBe(200);
            await auditCustomerPage(page, `${testInfo.project.name} /vip`, { check320: isMobile });
            await expect(page.locator('main h1')).toHaveText('Gói thành viên VIP');
            const planCards = page.locator('.growth-plan-card');
            await expect(planCards).toHaveCount(3);

            // Assert strictly 1 CTA button per plan card and zero duplicated perk lines
            for (let i = 0; i < 3; i++) {
                const card = planCards.nth(i);
                await expect(card.locator('.growth-plan-cta button, .growth-plan-cta a')).toHaveCount(1);
                const perkTexts = await card.locator('.growth-plan-perks > li').evaluateAll((lis) =>
                    lis.map((li) => li.textContent.replace(/\s+/g, ' ').trim()),
                );
                expect(perkTexts.length).toBeGreaterThanOrEqual(2);
                expect(new Set(perkTexts).size, `Plan card #${i + 1} has duplicated perks`).toBe(perkTexts.length);
            }
            await expect(page.locator('main')).toContainText('Minh họa khoản thưởng thêm thực tế mỗi tháng');
            await expect(page.locator('main')).toContainText('~25.000đ/tháng');
            await expect(page.locator('main')).not.toContainText('24.575');
            await expect(page.locator('main details')).not.toHaveCount(0);

            if (!isMobile) {
                await captureShot(page, testInfo, 'desktop-vip.png');
            }

            // Live /vip/quote Wallet <-> VietQR dialog check
            const firstPlanBtn = planCards.first().locator('[data-vip-checkout-open]');
            const walletQuotePromise = page.waitForResponse(
                (resp) => resp.request().method() === 'POST' && new URL(resp.url()).pathname === '/vip/quote',
            );
            await firstPlanBtn.click();
            const vipDialog = page.locator('#vip-checkout-dialog');
            await expect(vipDialog).toBeVisible();
            const walletQuoteResp = await walletQuotePromise;
            expect(walletQuoteResp.status()).toBe(200);
            const walletQuoteJson = await walletQuoteResp.json();
            expect(walletQuoteJson.ok).toBe(true);
            expect(walletQuoteJson.quote.price_vnd).toBe(49000);
            expect(walletQuoteJson.quote.wallet_discount_vnd).toBeGreaterThan(0);

            const vietQrRadio = vipDialog.locator('input[name="vip_payment_method"][value="vietqr"]');
            await expect(vietQrRadio).toBeVisible();
            const vietQrQuotePromise = page.waitForResponse(
                (resp) => resp.request().method() === 'POST' && new URL(resp.url()).pathname === '/vip/quote',
            );
            await vietQrRadio.check();
            const vietQrQuoteJson = await (await vietQrQuotePromise).json();
            expect(vietQrQuoteJson.ok).toBe(true);
            expect(vietQrQuoteJson.quote.wallet_discount_vnd).toBe(0);
            expect(vietQrQuoteJson.quote.paid_amount_vnd).toBe(49000);

            await page.keyboard.press('Escape');
            await expect(vipDialog).toBeHidden();

            // 7. /nhiem-vu — Check-in, clean placeholder (no TANGHOAN5 bait), promo QABOOST5
            const growthResp = await page.goto('/nhiem-vu');
            expect(growthResp.status()).toBe(200);
            await auditCustomerPage(page, `${testInfo.project.name} /nhiem-vu`, { check320: isMobile });
            await expect(page.locator('main h1')).toHaveText('Ưu đãi thành viên');
            await expect(page.locator('.growth-streak-grid > li')).toHaveCount(7);
            const promoInput = page.locator('#growth-promo-code');
            await expect(promoInput).toBeVisible();
            expect(await promoInput.getAttribute('placeholder')).not.toContain('TANGHOAN5');

            const checkinBtn = page.getByRole('button', { name: /Điểm danh hôm nay/ });
            if (await checkinBtn.isVisible().catch(() => false)) {
                await checkinBtn.click();
                await expect(page.getByText('Đã điểm danh hôm nay', { exact: true })).toBeVisible();
            }

            await promoInput.fill('QABOOST5');
            await page.getByRole('button', { name: 'Áp dụng mã', exact: true }).click();
            await expect(page.locator('.growth-tickets-list .growth-ticket-item').first()).toBeVisible();
            await expect(page.locator('.growth-tickets-list')).toContainText('+5%');

            // 8. /wallet remains pure fintech (no growth-wallet-strip) even when monetization is ON
            await page.goto('/wallet');
            await expect(page.locator('.growth-wallet-strip')).toHaveCount(0);
            await expect(page.locator('#viral-share-card-dialog')).toHaveCount(0);

            // 9. Active Flash Campaign renders quiet strip on /san-deal ONLY (never on /)
            await adminPage.goto(adminUrl('/flash-campaigns/create'));
            const slugSuffix = `${testInfo.project.name}-${Date.now().toString().slice(-5)}`;
            const now = new Date();
            const starts = new Date(now.getTime() - 60 * 60 * 1000);
            const ends = new Date(now.getTime() + 4 * 60 * 60 * 1000);

            const flashForm = adminPage.locator('main');
            await flashForm.getByRole('textbox', { name: 'Tiêu đề chiến dịch', exact: true }).fill('Giờ Vàng Flash QA +5%');
            await flashForm.getByRole('textbox', { name: 'Mã định danh (slug)', exact: true }).fill(`flash-qa-${slugSuffix}`);
            await flashForm.getByRole('textbox', { name: 'Mô tả ngắn hiển thị dưới tiêu đề', exact: true }).fill('Áp dụng cho mọi đơn mua sắm đặt trong khung giờ vàng.');
            await flashForm.getByRole('textbox', { name: 'Nhãn nổi bật', exact: true }).fill('GIỜ VÀNG');
            await flashForm.getByRole('textbox', { name: 'Đường dẫn nút hành động (CTA URL)', exact: true }).fill('/san-deal');
            const requestedBoost = flashForm.getByRole('spinbutton', { name: 'Mức cộng thêm yêu cầu', exact: true });
            await requestedBoost.fill('5');
            await expect(requestedBoost).toHaveValue('5');
            await expect(requestedBoost.locator('xpath=ancestor::*[contains(concat(" ", normalize-space(@class), " "), " fi-fo-field ")][1]')).toContainText('có thể thấp hơn');
            await flashForm.getByRole('spinbutton', { name: 'Giới hạn số suất áp dụng', exact: true }).fill('50');
            await flashForm.locator('[id="form.starts_at"]').fill(formatDatetimeLocal(starts));
            await flashForm.locator('[id="form.ends_at"]').fill(formatDatetimeLocal(ends));

            await submitFilamentCreateForm(adminPage, /\/admin\/flash-campaigns\/\d+\/edit$/);
            createdFlashEditUrl = adminPage.url();

            // Home `/` NEVER renders flash banner
            await page.goto('/');
            await expect(page.locator('.growth-flash-banner')).toHaveCount(0);

            // `/san-deal` renders quiet bordered Stone flash strip (no FOMO countdown spam)
            await page.goto('/san-deal');
            const banner = page.locator('.growth-flash-banner');
            await expect(banner).toBeVisible();
            await expect(banner).toContainText('+5% thưởng thêm');
            await expect(banner).toContainText('Giờ Vàng Flash QA +5%');
            await expect(banner).toContainText('Áp dụng đến');
            await expect(banner.locator('[data-countdown-end]')).toHaveCount(0);

            expect(adminPageErrors, `Admin page errors: ${adminPageErrors.join('; ')}`).toEqual([]);
            expect(adminConsoleErrors, `Admin console errors: ${adminConsoleErrors.join('; ')}`).toEqual([]);
            expect(pageErrors, `Customer page errors: ${pageErrors.join('; ')}`).toEqual([]);
            expect(consoleErrors, `Customer console errors: ${consoleErrors.join('; ')}`).toEqual([]);
        } finally {
            if (createdFlashEditUrl) {
                await adminPage.goto(createdFlashEditUrl);
                const deleteBtn = adminPage.locator('header.fi-header').getByRole('button', { name: /Xóa|Xoá|Delete/i }).first();
                if (await deleteBtn.isVisible().catch(() => false)) {
                    await deleteBtn.click();
                    const confirmDelete = adminPage.getByRole('dialog').or(adminPage.getByRole('alertdialog')).last();
                    const deletePw = confirmDelete.getByLabel('Mật khẩu quản trị hiện tại');
                    if (await deletePw.isVisible().catch(() => false)) {
                        await deletePw.fill(FIXTURE_PASSWORD);
                    }
                    const confirmDeleteBtn = confirmDelete.getByRole('button', { name: /Xác nhận|Xóa|Xoá|Delete/i }).last();
                    await expect(confirmDeleteBtn).toBeVisible();
                    await confirmDeleteBtn.click();
                    await expect(adminPage).toHaveURL(/\/admin\/flash-campaigns$/);
                }
            }
            // Restore safe default OFF state so downstream tests & next project start clean!
            await restoreDefaultOffMonetization(adminPage, origin);
            await adminContext.close();
        }
    });
});
