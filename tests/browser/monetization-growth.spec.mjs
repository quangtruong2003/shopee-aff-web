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
        return {
            overflow: document.documentElement.scrollWidth > innerWidth,
            headings: document.querySelectorAll('main h1').length,
            duplicateIds: [...new Set(ids.filter((id, i) => ids.indexOf(id) !== i))],
            unnamed,
        };
    });

    expect(findings.overflow, `${label} overflow`).toBe(false);
    expect(findings.headings, `${label} main h1 count`).toBe(1);
    expect(findings.duplicateIds, `${label} duplicate IDs`).toEqual([]);
    expect(findings.unnamed, `${label} unnamed controls`).toEqual([]);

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
    // Earlier passkey specs may leave a virtual passkey registered on the fixture admin.
    // Disabling WebAuthn on the login page ensures deterministic password sign-in without console noise.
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

async function ensureMonetizationFixturesViaAdmin(page, origin) {
    const adminUrl = (path = '') => new URL('/admin' + path, origin).href;

    // 1. Configure VIP VietQR receiving bank in ManageSettings if not yet configured.
    await page.goto(adminUrl('/manage-settings/vip_membership'));
    await expect(page.getByRole('heading', { name: 'Gói VIP & VietQR', exact: true, level: 1 })).toBeVisible();
    const vipStatusBanner = page.locator('.shopee-admin-settings__status');
    const vipStatusText = (await vipStatusBanner.textContent()) || '';
    if (vipStatusText.includes('chưa đủ thông tin ngân hàng')) {
        const bankWrapper = page.locator('.fi-fo-field').filter({ hasText: 'Ngân hàng nhận thanh toán VIP' }).first();
        await bankWrapper.locator('[role="combobox"], .fi-select-input-btn, button').first().click();
        const bankSearch = bankWrapper.locator('input[type="search"], input[role="combobox"]').first();
        if (await bankSearch.isVisible({ timeout: 2_000 }).catch(() => false)) {
            await bankSearch.fill('Vietcombank');
        }
        await page.getByRole('option', { name: /VCB|Vietcombank/i }).first().click();

        await page.getByLabel('Số tài khoản ngân hàng nhận VIP', { exact: true }).fill('102030405060');
        await page.getByLabel('Tên chủ tài khoản nhận VIP', { exact: true }).fill('CONG TY HOAN TIEN SHOPEE');

        await page.getByRole('button', { name: 'Lưu cài đặt' }).click();
        const confirmDialog = page.getByRole('alertdialog', { name: 'Xác nhận thao tác quản trị' });
        await expect(confirmDialog.getByRole('heading', { name: 'Xác nhận thao tác quản trị' })).toBeVisible();
        const confirmPw = confirmDialog.getByLabel('Mật khẩu quản trị hiện tại');
        if (await confirmPw.isVisible().catch(() => false)) {
            await confirmPw.fill(FIXTURE_PASSWORD);
        }
        await confirmDialog.getByRole('button', { name: 'Xác nhận', exact: true }).click();
        await expect(page.getByText('Đã lưu Gói VIP & VietQR', { exact: true })).toBeVisible();
        await expect(vipStatusBanner).toContainText('đã cấu hình đầy đủ');
        // Secret bank account must never render back as plaintext after save.
        await expect(page.getByLabel('Số tài khoản ngân hàng nhận VIP', { exact: true })).toHaveValue('');
    }

    // 2. Ensure 3 default VIP plans exist via VipPlanResource CRUD.
    await page.goto(adminUrl('/vip-plans'));
    await expect(page.getByRole('heading', { name: 'Gói VIP', exact: true, level: 1 })).toBeVisible();
    const plansToSeed = [
        {
            name: 'VIP Tháng',
            slug: 'vip-thang',
            tagline: 'Khởi đầu linh hoạt cho người mua sắm Shopee thường xuyên',
            badge: 'Trải nghiệm',
            days: '30',
            price: '49000',
            originalPrice: '69000',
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
            tagline: 'Mức thưởng cao nhất cả năm — dành cho tín đồ săn deal & KOC',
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
        await page.getByLabel('Giá gốc gạch ngang (tùy chọn)').fill(plan.originalPrice);
        await page.getByLabel('Tăng tỷ lệ hoàn tiền').fill(plan.boost);
        await page.getByLabel('Trần thưởng thêm / tháng').fill(plan.cap);
        await page.getByLabel('Thứ tự hiển thị').fill(plan.order);
        if (plan.popular) {
            await page.getByRole('switch', { name: 'Đánh dấu gói phổ biến' }).click();
        }
        await submitFilamentCreateForm(page, /\/admin\/vip-plans\/\d+\/edit$/);
    }

    // 3. Ensure test promo code QABOOST5 exists via PromoCodeResource CRUD.
    await page.goto(adminUrl('/promo-codes'));
    await expect(page.getByRole('heading', { name: /^Mã khuyến mãi$/i, level: 1 })).toBeVisible();
    const existingPromosText = (await page.locator('main').textContent()) || '';
    if (!existingPromosText.includes('QABOOST5')) {
        await page.goto(adminUrl('/promo-codes/create'));
        const form = page.locator('main');
        await form.getByRole('textbox', { name: 'Mã khuyến mãi', exact: true }).fill('QABOOST5');
        await form.getByRole('textbox', { name: 'Tên chương trình', exact: true }).fill('Ưu đãi kiểm thử tăng hoàn 5%');
        await form.getByRole('spinbutton', { name: 'Phần trăm tăng hoàn tiền (%)', exact: true }).fill('5');
        await form.getByRole('spinbutton', { name: 'Số lượt tối đa / thành viên', exact: true }).fill('5');
        await submitFilamentCreateForm(page, /\/admin\/promo-codes\/\d+\/edit$/);
    }

    // 4. Ensure missions exist via MissionResource CRUD.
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
            description: 'Hoàn thành đơn hàng Shopee đầu tiên được cộng ví để nhận thưởng 3.000đ.',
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
        await form.getByRole('spinbutton', { name: valueLabel, exact: true }).fill(mission.rewardValue);
        await submitFilamentCreateForm(page, /\/admin\/missions\/\d+\/edit$/);
    }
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

test.describe('monetization & growth E2E (desktop & mobile)', () => {
    test('admin control center: executive profit, settings, resources and audit logs', async ({ page, baseURL }, testInfo) => {
        test.skip(testInfo.project.name === 'tablet', 'Covered by desktop 1440x960 and mobile 390x844/320px');
        test.setTimeout(150_000);

        const isMobile = testInfo.project.name === 'mobile';
        await page.setViewportSize(isMobile ? { width: 390, height: 844 } : { width: 1440, height: 960 });

        const origin = adminOriginFrom(baseURL);
        const adminUrl = (path = '') => new URL('/admin' + path, origin).href;
        const email = `browser-admin-${testInfo.project.name}@example.test`;

        const pageErrors = [];
        const consoleErrors = [];
        page.on('pageerror', (error) => pageErrors.push(error.message));
        page.on('console', (message) => {
            if (message.type() === 'error') {
                consoleErrors.push(message.text());
            }
        });

        await signInAdmin(page, origin, email);
        await assertNoHorizontalOverflow(page, `${testInfo.project.name} /admin`);
        await expect(page.getByText('Tăng trưởng & Lợi nhuận ròng')).toBeVisible();

        // Ensure VIP VietQR config, 3 VIP plans, Promo code, and Missions exist via real Filament UI.
        await ensureMonetizationFixturesViaAdmin(page, origin);

        // Executive Profit Dashboard
        await page.goto(adminUrl('/executive-profit'));
        await expect(page.getByRole('heading', { name: 'Lợi nhuận & Tăng trưởng', exact: true, level: 1 })).toBeVisible();
        await expect(page.locator('.shopee-admin-analytics__metric')).toHaveCount(6);
        await expect(page.getByText('Phễu chuyển đổi 8 bước (Conversion Funnel)')).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Kỳ báo cáo & Xuất dữ liệu', exact: true })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Đối soát thác nước P&L & Rủi ro tăng trưởng', exact: true })).toBeVisible();
        await assertNoHorizontalOverflow(page, `${testInfo.project.name} /admin/executive-profit`);
        const analyticsBounds = await page.locator('.shopee-admin-analytics > *').evaluateAll((nodes) => {
            const vw = window.innerWidth;
            return nodes
                .map((el) => ({ cls: el.className, right: Math.round(el.getBoundingClientRect().right), vw }))
                .filter((item) => item.right > vw + 1);
        });
        expect(analyticsBounds, `${testInfo.project.name} /admin/executive-profit clipped children`).toEqual([]);
        await captureShot(
            page,
            testInfo,
            isMobile ? 'mobile-executive-profit.png' : 'desktop-executive-profit.png',
        );

        // Switch preset and verify URL sync
        await page.getByRole('button', { name: '7 ngày', exact: true }).click();
        await expect(page).toHaveURL(/[?&]preset=7d/);
        await page.getByRole('button', { name: '30 ngày', exact: true }).click();
        await expect(page).not.toHaveURL(/[?&]preset=7d/);

        // All required Admin Monetization routes render cleanly with zero overflow
        const adminChecks = [
            ['/manage-settings/margin_guardrails', /^Biên LN & Ngân sách$/i, 'Quy tắc kế toán:'],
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
            await page.goto(adminUrl(path));
            await expect(page.getByRole('heading', { name: heading, level: 1 })).toBeVisible();
            if (expectedText) {
                await expect(page.locator('main')).toContainText(expectedText);
            }
            await assertNoHorizontalOverflow(page, `${testInfo.project.name} /admin${path}`);
        }

        // Verify AdminAuditLogs is strictly read-only (no create button) and recorded entries exist.
        await expect(page.locator('main a[href$="/admin/admin-audit-logs/create"]')).toHaveCount(0);
        await expect(page.locator('.fi-ta-row').first()).toBeVisible();

        expect(pageErrors, `Admin page errors: ${pageErrors.join('; ')}`).toEqual([]);
        expect(consoleErrors, `Admin console errors: ${consoleErrors.join('; ')}`).toEqual([]);
    });

    test('customer growth journey: /r/{code}, /moi-ban, /vip, /nhiem-vu, /wallet share card, and flash banner', async ({ page, context, browser, baseURL }, testInfo) => {
        test.skip(testInfo.project.name === 'tablet', 'Covered by desktop 1440x960 and mobile 390x844/320px');
        test.setTimeout(150_000);

        const isMobile = testInfo.project.name === 'mobile';
        const viewport = isMobile ? { width: 390, height: 844 } : { width: 1440, height: 960 };
        await page.setViewportSize(viewport);
        await context.grantPermissions(['clipboard-read', 'clipboard-write']);

        const pageErrors = [];
        const consoleErrors = [];
        page.on('pageerror', (error) => pageErrors.push(error.message));
        page.on('console', (message) => {
            if (message.type() === 'error') {
                consoleErrors.push(message.text());
            }
        });

        const memberEmail = `browser-google-${testInfo.project.name}@example.test`;
        await signInCustomer(page, memberEmail);

        // 1. /moi-ban — Affiliate Hub (inline SVG QR, 1-tap copy, 4-tier ladder, zero overflow)
        const refResp = await page.goto('/moi-ban');
        expect(refResp.status()).toBe(200);
        await auditCustomerPage(page, `${testInfo.project.name} /moi-ban`, { check320: isMobile });
        await expect(page.locator('main h1')).toHaveText('Giới thiệu bạn bè');

        const qrHost = page.locator('[data-qr-value]');
        const qrSvg = qrHost.locator('svg');
        await expect(qrSvg).toBeVisible();
        const qrPathD = await qrSvg.locator('path').getAttribute('d');
        expect(qrPathD && qrPathD.length).toBeGreaterThan(200);
        const qrBox = await qrSvg.boundingBox();
        expect(qrBox.width).toBeGreaterThan(100);
        expect(qrBox.height).toBeGreaterThan(100);

        const shortLinkInput = page.locator('#ref-short-link');
        const shortLink = await shortLinkInput.inputValue();
        const codeMatch = shortLink.match(/\/r\/([A-Z0-9]{4,16})$/i);
        expect(codeMatch, `Unexpected referral short link: ${shortLink}`).not.toBeNull();
        const referralCode = codeMatch[1];

        const copyLinkBtn = page.locator('[data-copy-target="#ref-short-link"]');
        await copyLinkBtn.click();
        await expect(copyLinkBtn.locator('[data-copy-label]')).toHaveText('Đã sao chép');
        expect(await page.evaluate(() => window.navigator.clipboard.readText())).toBe(shortLink);

        const tierSteps = page.locator('.growth-tier-ladder > li');
        await expect(tierSteps).toHaveCount(4);
        await expect(page.locator('.growth-tier-ladder')).toContainText('Đồng');
        await expect(page.locator('.growth-tier-ladder')).toContainText('Bạc');
        await expect(page.locator('.growth-tier-ladder')).toContainText('Vàng');
        await expect(page.locator('.growth-tier-ladder')).toContainText('Kim Cương');

        await captureShot(
            page,
            testInfo,
            isMobile ? 'mobile-moi-ban.png' : 'desktop-moi-ban.png',
        );

        // 2. Public /r/{code} redirect + HttpOnly cookie capture + open-redirect defense + /register pre-fill
        const guestContext = await browser.newContext({ baseURL, viewport, reducedMotion: 'reduce' });
        const guestPage = await guestContext.newPage();
        const guestPageErrors = [];
        const guestConsoleErrors = [];
        guestPage.on('pageerror', (error) => guestPageErrors.push(error.message));
        guestPage.on('console', (message) => {
            if (message.type() === 'error') {
                guestConsoleErrors.push(message.text());
            }
        });
        try {
            await guestPage.goto(`/r/${referralCode}`);
            await expect(guestPage).toHaveURL(/\/$/);
            const guestCookies = await guestContext.cookies();
            const attrCookie = guestCookies.find((cookie) => cookie.name === 'ref_attribution');
            expect(attrCookie, 'ref_attribution cookie should be captured on /r/{code}').toBeDefined();
            expect(attrCookie.httpOnly).toBe(true);

            // Open-redirect protection: external ?to= must redirect safely back to /.
            await guestPage.goto(`/r/${referralCode}?to=https://evil.example/phish`);
            expect(new URL(guestPage.url()).origin).toBe(new URL(baseURL).origin);
            expect(new URL(guestPage.url()).pathname).toBe('/');

            const regResp = await guestPage.goto('/register');
            expect(regResp.status()).toBe(200);
            await auditCustomerPage(guestPage, `${testInfo.project.name} /register`, { check320: isMobile });
            await expect(guestPage.locator('#register_referral_code')).toHaveValue(referralCode);

            expect(guestPageErrors).toEqual([]);
            expect(guestConsoleErrors).toEqual([]);
        } finally {
            await guestContext.close();
        }

        // 3. /vip — 3-tier pricing cards, <dialog>, Wallet/VietQR toggle, live server /vip/quote
        const vipResp = await page.goto('/vip');
        expect(vipResp.status()).toBe(200);
        await auditCustomerPage(page, `${testInfo.project.name} /vip`, { check320: isMobile });
        await expect(page.locator('main h1')).toHaveText('Gói thành viên VIP');
        const planCards = page.locator('.growth-plan-card');
        await expect(planCards).toHaveCount(3);
        await expect(page.locator('.growth-pricing-grid')).toContainText('VIP Tháng');
        await expect(page.locator('.growth-pricing-grid')).toContainText('VIP Quý');
        await expect(page.locator('.growth-pricing-grid')).toContainText('VIP Năm');

        await captureShot(
            page,
            testInfo,
            isMobile ? 'mobile-vip-pricing.png' : 'desktop-vip-pricing.png',
        );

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
        expect(walletQuoteJson.quote.paid_amount_vnd).toBeLessThan(49000);
        await expect(vipDialog.locator('[data-vip-quote-wallet-row]')).toBeVisible();
        await expect(vipDialog.locator('[data-vip-quote-total]')).not.toHaveText('0đ');

        await captureShot(
            page,
            testInfo,
            isMobile ? 'mobile-vip-checkout.png' : 'desktop-vip-checkout.png',
        );

        // Toggle Wallet -> VietQR and verify fresh server quote with 0 wallet discount
        const vietQrRadio = vipDialog.locator('input[name="vip_payment_method"][value="vietqr"]');
        await expect(vietQrRadio).toBeVisible();
        const vietQrQuotePromise = page.waitForResponse(
            (resp) => resp.request().method() === 'POST' && new URL(resp.url()).pathname === '/vip/quote',
        );
        await vietQrRadio.check();
        const vietQrQuoteResp = await vietQrQuotePromise;
        expect(vietQrQuoteResp.status()).toBe(200);
        const vietQrQuoteJson = await vietQrQuoteResp.json();
        expect(vietQrQuoteJson.ok).toBe(true);
        expect(vietQrQuoteJson.quote.wallet_discount_vnd).toBe(0);
        expect(vietQrQuoteJson.quote.paid_amount_vnd).toBe(49000);
        await expect(vipDialog.locator('[data-vip-quote-wallet-row]')).toBeHidden();
        await expect(vipDialog.locator('[data-vip-submit-btn]')).toContainText('Tạo mã VietQR');

        // Toggle back to Wallet & close dialog cleanly via Escape
        const walletRadio = vipDialog.locator('input[name="vip_payment_method"][value="wallet"]');
        const backQuotePromise = page.waitForResponse(
            (resp) => resp.request().method() === 'POST' && new URL(resp.url()).pathname === '/vip/quote',
        );
        await walletRadio.check();
        expect((await backQuotePromise).status()).toBe(200);
        await page.keyboard.press('Escape');
        await expect(vipDialog).toBeHidden();

        // 4. /nhiem-vu — 7-day check-in streak, promo code form, missions grid
        const growthResp = await page.goto('/nhiem-vu');
        expect(growthResp.status()).toBe(200);
        await auditCustomerPage(page, `${testInfo.project.name} /nhiem-vu`, { check320: isMobile });
        await expect(page.locator('main h1')).toHaveText('Điểm danh & Nhiệm vụ');
        await expect(page.locator('.growth-streak-grid > li')).toHaveCount(7);
        await expect(page.locator('#growth-promo-code')).toBeVisible();
        await expect(page.locator('.growth-missions-grid .growth-mission-card')).toHaveCount(2);

        const checkinBtn = page.getByRole('button', { name: /Điểm danh hôm nay/ });
        if (await checkinBtn.isVisible().catch(() => false)) {
            await checkinBtn.click();
            await expect(page.getByText('Đã điểm danh hôm nay', { exact: true })).toBeVisible();
            await expect(page.locator('.growth-streak-pill')).toContainText('1/7 ngày');
        }

        // Redeem promo code QABOOST5 and verify boost ticket renders in Active Boost Tickets card
        await page.locator('#growth-promo-code').fill('QABOOST5');
        await page.getByRole('button', { name: 'Áp dụng mã', exact: true }).click();
        await expect(page.locator('.growth-tickets-list .growth-ticket-item').first()).toBeVisible();
        await expect(page.locator('.growth-tickets-list')).toContainText('+5%');

        await captureShot(
            page,
            testInfo,
            isMobile ? 'mobile-nhiem-vu.png' : 'desktop-nhiem-vu.png',
        );

        // 5. /wallet — Growth action strip + Viral Share Card <dialog> Canvas PNG
        const walletResp = await page.goto('/wallet');
        expect(walletResp.status()).toBe(200);
        await auditCustomerPage(page, `${testInfo.project.name} /wallet`, { check320: isMobile });
        const walletStrip = page.locator('.growth-wallet-strip');
        await expect(walletStrip).toBeVisible();
        await expect(walletStrip.getByRole('link', { name: /Đổi số dư nâng cấp VIP/ })).toBeVisible();
        await expect(walletStrip.getByRole('link', { name: /Mời bạn nhận hoa hồng/ })).toBeVisible();
        await expect(walletStrip.getByRole('link', { name: /Nhập mã ưu đãi/ })).toBeVisible();

        const shareTrigger = walletStrip.locator('[data-share-card-trigger]');
        await shareTrigger.click();
        const shareDialog = page.locator('#viral-share-card-dialog');
        await expect(shareDialog).toBeVisible();
        await expect(shareDialog.locator('#viral-share-card-url')).toHaveValue(new RegExp(`/r/${referralCode}$`));

        const canvasAudit = await page.evaluate(() => {
            const canvas = document.getElementById('viral-share-card-canvas');
            if (!canvas) return null;
            const ctx = canvas.getContext('2d');
            const png = canvas.toDataURL('image/png');
            const data = ctx.getImageData(0, 0, canvas.width, canvas.height).data;
            let distinctSamples = new Set();
            for (let i = 0; i < data.length; i += 4 * 97) {
                distinctSamples.add(`${data[i]},${data[i + 1]},${data[i + 2]}`);
                if (distinctSamples.size >= 8) break;
            }
            return {
                width: canvas.width,
                height: canvas.height,
                isPng: png.startsWith('data:image/png;base64,'),
                pngLength: png.length,
                distinctColorSamples: distinctSamples.size,
            };
        });
        expect(canvasAudit).not.toBeNull();
        expect(canvasAudit.width).toBe(960);
        expect(canvasAudit.height).toBe(540);
        expect(canvasAudit.isPng).toBe(true);
        expect(canvasAudit.pngLength).toBeGreaterThan(5_000);
        expect(canvasAudit.distinctColorSamples).toBeGreaterThanOrEqual(4);

        await captureShot(
            page,
            testInfo,
            isMobile ? 'mobile-wallet-share-card.png' : 'desktop-wallet-share-card.png',
        );

        await shareDialog.locator('[data-share-card-close]').click();
        await expect(shareDialog).toBeHidden();

        // 6. / & /san-deal-shopee — Active Flash Campaign banner renders cleanly & is cleaned up afterwards
        const adminOrigin = adminOriginFrom(baseURL);
        const adminUrl = (path = '') => new URL('/admin' + path, adminOrigin).href;
        const adminContext = await browser.newContext({ viewport: { width: 1440, height: 960 }, reducedMotion: 'reduce' });
        const adminPage = await adminContext.newPage();
        let createdFlashEditUrl = null;
        try {
            await signInAdmin(adminPage, adminOrigin, `browser-admin-${testInfo.project.name}@example.test`);
            await adminPage.goto(adminUrl('/flash-campaigns/create'));
            const slugSuffix = `${testInfo.project.name}-${Date.now().toString().slice(-5)}`;
            const now = new Date();
            const starts = new Date(now.getTime() - 60 * 60 * 1000);
            const ends = new Date(now.getTime() + 4 * 60 * 60 * 1000);

            const flashForm = adminPage.locator('main');
            await flashForm.getByRole('textbox', { name: 'Tiêu đề chiến dịch', exact: true }).fill('Giờ Vàng Flash QA +5%');
            await flashForm.getByRole('textbox', { name: 'Mã định danh (slug)', exact: true }).fill(`flash-qa-${slugSuffix}`);
            await flashForm.getByRole('textbox', { name: 'Mô tả ngắn hiển thị dưới tiêu đề', exact: true }).fill('Áp dụng cho mọi đơn Shopee đặt trong khung giờ vàng.');
            await flashForm.getByRole('textbox', { name: 'Nhãn nổi bật', exact: true }).fill('GIỜ VÀNG');
            await flashForm.getByRole('textbox', { name: 'Đường dẫn nút hành động (CTA URL)', exact: true }).fill('/san-deal-shopee');
            await flashForm.getByRole('spinbutton', { name: 'Tăng tỷ lệ hoàn tiền', exact: true }).fill('5');
            await flashForm.getByRole('spinbutton', { name: 'Giới hạn số suất áp dụng', exact: true }).fill('50');
            await flashForm.locator('[id="form.starts_at"]').fill(formatDatetimeLocal(starts));
            await flashForm.locator('[id="form.ends_at"]').fill(formatDatetimeLocal(ends));

            await submitFilamentCreateForm(adminPage, /\/admin\/flash-campaigns\/\d+\/edit$/);
            createdFlashEditUrl = adminPage.url();

            for (const path of ['/', '/san-deal-shopee']) {
                const resp = await page.goto(path);
                expect(resp.status(), path).toBe(200);
                await auditCustomerPage(page, `${testInfo.project.name} ${path} (flash active)`, { check320: isMobile });
                const banner = page.locator('.growth-flash-banner');
                await expect(banner).toBeVisible();
                await expect(banner).toContainText('+5% thưởng Flash');
                await expect(banner).toContainText('Giờ Vàng Flash QA +5%');
                const timerText = await banner.locator('[data-countdown-end]').textContent();
                expect(timerText?.trim()).toMatch(/\d{2}:\d{2}:\d{2}/);
            }
        } finally {
            if (createdFlashEditUrl) {
                await adminPage.goto(createdFlashEditUrl);
                const deleteBtn = adminPage.locator('header.fi-header').getByRole('button', { name: /Xóa|Xoá|Delete/i }).first();
                await expect(deleteBtn).toBeVisible();
                await deleteBtn.click();
                const confirmDelete = adminPage.getByRole('dialog').or(adminPage.getByRole('alertdialog')).last();
                const confirmDeleteBtn = confirmDelete.getByRole('button', { name: /Xác nhận|Xóa|Xoá|Delete/i }).last();
                await expect(confirmDeleteBtn).toBeVisible();
                await confirmDeleteBtn.click();
                await expect(adminPage).toHaveURL(/\/admin\/flash-campaigns$/);
            }
            await adminContext.close();
        }

        // Verify flash banner is absent again on / (zero regression for downstream tests).
        await page.goto('/');
        await expect(page.locator('.growth-flash-banner')).toHaveCount(0);

        expect(pageErrors, `Customer page errors: ${pageErrors.join('; ')}`).toEqual([]);
        expect(consoleErrors, `Customer console errors: ${consoleErrors.join('; ')}`).toEqual([]);
    });
});
